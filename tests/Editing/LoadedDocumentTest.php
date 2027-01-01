<?php

declare(strict_types=1);

namespace PdfLib\Tests\Editing;

use PdfLib\Content\Image\Image;
use PdfLib\Document\PdfDocument;
use PdfLib\Exception\FormException;
use PdfLib\Exception\WriteException;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Font\Type1Font;
use PdfLib\Page\Page;
use PdfLib\Page\PageBox;
use PdfLib\Page\PageSize;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\InvalidPasswordException;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;

final class LoadedDocumentTest extends EditingTestCase
{
    use QpdfAssertions;

    public function testKeepsContentAndInheritedAttributes(): void
    {
        $pdf = self::document(['BT /F1 12 Tf (one) Tj ET', 'BT /F1 12 Tf (two) Tj ET'], [
            2 => '<< /Type /Pages /Kids [11 0 R 12 0 R] /Count 2 /MediaBox [0 0 300 400] /CropBox [10 10 200 200]'
                . ' /Rotate 90 /Resources << /Font << /F1 3 0 R >> >> >>',
        ]);

        $document = PdfDocument::loadFromString($pdf);
        $page = $document->getPage(1);
        self::assertSame(90, $page?->getRotation());
        self::assertSame([10.0, 10.0, 200.0, 200.0], $page->getCropBox()->toArray());
        self::assertSame(400.0, $page->getHeight());
        self::assertTrue($page->hasContent());

        $output = $document->render();
        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertSame(2, $parser->getPageCount());
        self::assertSame('BT /F1 12 Tf (two) Tj ET', $parser->getPageContent(1));
        self::assertSame([0, 0, 300, 400], self::page($parser, 1, 'MediaBox'));
        self::assertSame([10, 10, 200, 200], self::page($parser, 1, 'CropBox'));
        self::assertSame(90, self::page($parser, 1, 'Rotate'));
        self::assertSame('Helvetica', self::page($parser, 1, 'Resources/Font/F1/BaseFont'));
    }

    public function testKeepsDocumentLevelEntries(): void
    {
        $pdf = self::document(['(one) Tj', '(two) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /StructParents 0 /Annots [20 0 R 21 0 R] >>',
            20 => '<< /Type /Annot /Subtype /Link /Rect [0 0 9 9] /Dest (second) >>',
            21 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /V (Ann) /Rect [0 0 50 20] /P 11 0 R >>',
            22 => '<< /FT /Tx /T (hidden total) /V (7) >>',
            30 => '<< /Names << /Names [(second) [12 0 R /Fit]] >> >>',
            31 => '<< /First 32 0 R /Last 32 0 R /Count 1 >>',
            32 => '<< /Title (Second page) /Parent 31 0 R /A << /S /GoTo /D [12 0 R /Fit] >> >>',
            33 => '<< /Type /StructTreeRoot /K 34 0 R /ParentTree << /Nums [0 [34 0 R]] >> >>',
            34 => '<< /Type /StructElem /S /P /P 33 0 R /Pg 11 0 R /K 0 >>',
            35 => PdfBuilder::stream('<x:xmpmeta/>', '/Type /Metadata /Subtype /XML'),
        ], '/AcroForm << /Fields [21 0 R 22 0 R] /DA (/Helv 0 Tf) /NeedAppearances true >> /Outlines 31 0 R'
            . ' /Names << /Dests << /Names [(second) [12 0 R /Fit]] >> >> /Lang (en) /StructTreeRoot 33 0 R'
            . ' /MarkInfo << /Marked true >> /PageLabels << /Nums [0 << /S /r >>] >> /Metadata 35 0 R'
            . ' /ViewerPreferences << /DisplayDocTitle true >>');

        $document = PdfDocument::loadFromString($pdf);
        self::assertTrue($document->hasForm());

        $output = $document->render();
        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);

        self::assertSame('name', self::catalog($parser, 'AcroForm/Fields/0/T'));
        self::assertSame('Ann', self::page($parser, 0, 'Annots/1/V'));
        self::assertSame('hidden total', self::catalog($parser, 'AcroForm/Fields/1/T'));
        self::assertSame('/Helv 0 Tf', self::catalog($parser, 'AcroForm/DA'));
        self::assertTrue(self::catalog($parser, 'AcroForm/NeedAppearances'));
        self::assertSame('Second page', self::catalog($parser, 'Outlines/First/Title'));
        self::assertSame('(two) Tj', self::decode($parser, self::find(
            $parser,
            $parser->getCatalog(),
            'Outlines/First/Dest/0/Contents',
        )));
        self::assertSame('second', self::catalog($parser, 'Names/Dests/Names/0'));
        self::assertSame('second', self::page($parser, 0, 'Annots/0/Dest'));
        self::assertSame('en', self::catalog($parser, 'Lang'));
        self::assertSame('r', self::catalog($parser, 'PageLabels/Nums/1/S'));
        self::assertTrue(self::catalog($parser, 'ViewerPreferences/DisplayDocTitle'));
        self::assertSame(0, self::page($parser, 0, 'StructParents'));
        self::assertSame('P', self::catalog($parser, 'StructTreeRoot/ParentTree/Nums/1/0/S'));
        self::assertSame('(one) Tj', self::decode($parser, self::find(
            $parser,
            $parser->getCatalog(),
            'StructTreeRoot/K/Pg/Contents',
        )));
        self::assertNotNull(self::catalog($parser, 'Metadata'));
    }

    public function testDropsWhatNoLongerFitsAfterRemovingAPage(): void
    {
        $pdf = self::document(['(one) Tj', '(TOP SECRET) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /StructParents 0 /Annots [20 0 R] >>',
            20 => '<< /Type /Annot /Subtype /Link /Rect [0 0 9 9] /StructParent 1 /Dest [12 0 R /Fit] >>',
            31 => '<< /First 32 0 R /Last 33 0 R /Count 2 >>',
            32 => '<< /Title (Kept) /Parent 31 0 R /Next 33 0 R /Dest [11 0 R /Fit] >>',
            33 => '<< /Title (Gone) /Parent 31 0 R /Prev 32 0 R /Dest [12 0 R /Fit] >>',
            34 => '<< /Type /StructTreeRoot /K [] >>',
        ], '/Outlines 31 0 R /StructTreeRoot 34 0 R');

        $output = PdfDocument::loadFromString($pdf)->removePage(1)->render();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertSame(1, $parser->getPageCount());
        self::assertStringNotContainsString('SECRET', $output);
        self::assertStringNotContainsString('Gone', $output);
        self::assertSame('Kept', self::catalog($parser, 'Outlines/Last/Title'));
        self::assertSame(1, self::catalog($parser, 'Outlines/Count'));
        self::assertNull(self::catalog($parser, 'StructTreeRoot'));
        self::assertNull(self::page($parser, 0, 'StructParents'));
        self::assertNull(self::page($parser, 0, 'Annots/0/StructParent'));
    }

    public function testKeepsPageLabelsOnlyWhileTheyFit(): void
    {
        $pdf = self::document(['(a) Tj', '(b) Tj'], [], '/PageLabels << /Nums [0 << /S /r >>] >>');

        $shortened = PdfDocument::loadFromString($pdf)->removePage(1)->render();
        $shifted = PdfDocument::loadFromString($pdf)->removePage(0)->render();

        self::assertNotNull(self::catalog(PdfParser::parseString($shortened), 'PageLabels'));
        self::assertNull(self::catalog(PdfParser::parseString($shifted), 'PageLabels'));
    }

    public function testDrawsOverLoadedContentWithoutNameClashes(): void
    {
        // F1 and Im1 are also the first names used for new content.
        $pdf = self::document(['2 0 0 2 0 0 cm /Im1 Do BT /F1 9 Tf (old) Tj ET', '(other) Tj'], [
            2 => '<< /Type /Pages /Kids [11 0 R 12 0 R] /Count 2 /MediaBox [0 0 300 400] /Resources 4 0 R >>',
            4 => '<< /Font << /F1 3 0 R >> /XObject 5 0 R >>',
            5 => '<< /Im1 6 0 R >>',
            6 => PdfBuilder::stream('', '/Type /XObject /Subtype /Form /BBox [0 0 1 1]'),
        ]);

        $document = PdfDocument::loadFromString($pdf);
        $page = $document->getPage(0);
        self::assertNotNull($page);
        $page->setFont(Type1Font::timesRoman(), 10)->addText('new', 20, 30);
        $page->drawImage(self::image(), 5, 5, 10, 10);
        $output = $document->render();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertMatchesRegularExpression(
            '/^q\s+2 0 0 2 0 0 cm \/Im1 Do BT \/F1 9 Tf \(old\) Tj ET\s+Q\s+q\s.*\/F1x2 10.*new.*\/Im1x2 Do/s',
            $parser->getPageContent(0),
        );
        self::assertSame('Helvetica', self::page($parser, 0, 'Resources/Font/F1/BaseFont'));
        self::assertSame('Times-Roman', self::page($parser, 0, 'Resources/Font/F1x2/BaseFont'));
        self::assertSame('Form', self::subtype($parser, 'Resources/XObject/Im1'));
        self::assertSame('Image', self::subtype($parser, 'Resources/XObject/Im1x2'));

        // The other page shares the resources in the source and must not change.
        self::assertSame(['F1'], self::page($parser, 1, 'Resources/Font'));
        self::assertSame(['Im1'], self::page($parser, 1, 'Resources/XObject'));
        self::assertSame('(other) Tj', $parser->getPageContent(1));
    }

    public function testIsolatesContentThatDoesNotRestoreItsState(): void
    {
        $document = PdfDocument::loadFromString(self::document(['q q 9 0 0 9 0 0 cm BT (old) Tj']));
        $document->getPage(0)?->addText('new', 20, 30);

        $content = PdfParser::parseString($document->render())->getPageContent(0);

        self::assertMatchesRegularExpression('/^q\s+q q 9 0 0 9 0 0 cm BT \(old\) Tj\s+ET\s+Q\s+Q\s+Q\s+q\s/', $content);
    }

    public function testIsolatesContentInSeveralStreams(): void
    {
        $document = PdfDocument::loadFromString(self::document(['q 2 0 0 2 0 0 cm'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents [101 0 R 102 0 R] >>',
            102 => PdfBuilder::stream('q (old) Tj Q'),
        ]));
        $document->getPage(0)?->addText('new', 20, 30);

        $output = $document->render();

        self::assertQpdfAccepts($output);
        self::assertMatchesRegularExpression(
            '/^q\s+q 2 0 0 2 0 0 cm\s+q \(old\) Tj Q\s+Q\s+Q\s+q\s/',
            PdfParser::parseString($output)->getPageContent(0),
        );
    }

    public function testRenamesGraphicsStatesThatClash(): void
    {
        $document = PdfDocument::loadFromString(self::document(['/GS250 gs (old) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R'
                . ' /Resources << /ExtGState << /GS250 << /ca 0.9 >> >> >> >>',
        ]));
        $document->getPage(0)?->addText('new', 20, 30, ['opacity' => 0.25]);

        $parser = PdfParser::parseString($document->render());

        self::assertSame(0.9, self::page($parser, 0, 'Resources/ExtGState/GS250/ca'));
        self::assertSame(0.25, self::page($parser, 0, 'Resources/ExtGState/GS250x2/ca'));
        self::assertMatchesRegularExpression('~/GS250 gs.*old.*/GS250x2 gs.*new~s', $parser->getPageContent(0));
    }

    public function testDrawsBehindLoadedContent(): void
    {
        $document = PdfDocument::loadFromString(self::document(['(old) Tj']));
        $document->getPage(0)?->drawBehind(static function (Page $page): void {
            $page->addText('behind', 20, 30, ['opacity' => 0.25]);
        })->addText('over', 20, 50);

        $output = $document->render();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertMatchesRegularExpression(
            '/^q\s.*\/GS250 gs.*behind.*\(old\) Tj.*over/s',
            $parser->getPageContent(0),
        );
        self::assertSame(0.25, self::page($parser, 0, 'Resources/ExtGState/GS250/ca'));
    }

    public function testAddsContentStreamsAfterLoadedContent(): void
    {
        $document = PdfDocument::loadFromString(self::document(['(old) Tj']));
        $document->getPage(0)?->addContentStream(PdfStream::fromData('(added) Tj'));

        // Rendering must not use anything up.
        foreach ([$document->render(), $document->render()] as $output) {
            self::assertMatchesRegularExpression(
                '/^q\s+\(old\) Tj\s+Q\s+\(added\) Tj\s*$/',
                PdfParser::parseString($output)->getPageContent(0),
            );
        }
    }

    public function testWritesChangedBoxesAndRotation(): void
    {
        $document = PdfDocument::loadFromString(self::document(['(a) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /MediaBox [0 0 50] /TrimBox [1 1 9 9]'
                . ' /ArtBox [300 0 0 300] /Rotate -90 >>',
        ]));
        $page = $document->getPage(0);
        self::assertNotNull($page);
        self::assertSame(270, $page->getRotation());
        self::assertSame([0.0, 0.0, 300.0, 300.0], $page->getArtBox()->toArray());

        $page->setRotation(180)->setTrimBox(null)->setCropBox(PageBox::create(100, 100));
        $parser = PdfParser::parseString($document->render());

        // A MediaBox that no reader could use is replaced.
        self::assertSame([0, 0, 612, 792], self::page($parser, 0, 'MediaBox'));
        self::assertSame([0, 0, 100, 100], self::page($parser, 0, 'CropBox'));
        self::assertNull(self::page($parser, 0, 'TrimBox'));
        self::assertSame(180, self::page($parser, 0, 'Rotate'));
    }

    public function testAddsFormFieldsToALoadedForm(): void
    {
        $pdf = self::document(['(a) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots 19 0 R >>',
            19 => '[21 0 R]',
            21 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (old) /Rect [0 0 50 20] /P 11 0 R >>',
        ], '/AcroForm << /Fields [21 0 R] >>');
        $document = PdfDocument::loadFromString($pdf);
        $document->addTextField('new')->setPosition(10, 10)->setSize(100, 20);

        $output = $document->render();
        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertSame('old', self::catalog($parser, 'AcroForm/Fields/0/T'));
        self::assertSame('new', self::catalog($parser, 'AcroForm/Fields/1/T'));
        self::assertSame('old', self::page($parser, 0, 'Annots/0/T'));
        self::assertSame('new', self::page($parser, 0, 'Annots/1/T'));

        $document->addTextField('old');
        $this->expectException(FormException::class);
        $document->render();
    }

    public function testRemovesSignatureValuesButKeepsTheField(): void
    {
        $output = PdfDocument::loadFromString(self::document(['(a) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots [21 0 R] >>',
            21 => '<< /Type /Annot /Subtype /Widget /FT /Sig /T (s) /Rect [0 0 0 0] /V 22 0 R >>',
            22 => '<< /Type /Sig /ByteRange [0 1 2 3] /Contents <ABCD> >>',
        ], '/AcroForm << /Fields [21 0 R] /SigFlags 3 >> /Perms << /DocMDP 22 0 R >>'))->render();

        $parser = PdfParser::parseString($output);
        self::assertSame('s', self::catalog($parser, 'AcroForm/Fields/0/T'));
        self::assertNull(self::catalog($parser, 'AcroForm/Fields/0/V'));
        self::assertNull(self::catalog($parser, 'AcroForm/SigFlags'));
        self::assertNull(self::catalog($parser, 'Perms'));
        self::assertStringNotContainsString('ByteRange', $output);
    }

    public function testMergesLoadedAndNewDocuments(): void
    {
        $first = PdfDocument::loadFromString(self::document(['(one) Tj']));
        $second = PdfDocument::loadFromString(self::document(['(two) Tj', '(three) Tj']));
        $third = PdfDocument::create()->addPage(PageSize::letter())->addPage(PageSize::letter());
        $third->getPage(1)?->addText('new', 10, 10);
        $third->addCheckbox('agree', 2)->setPosition(10, 10)->setSize(20, 20);

        $output = $first->merge($second)->merge($third)->render();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertSame(5, $parser->getPageCount());
        self::assertSame('(one) Tj', $parser->getPageContent(0));
        self::assertSame('(three) Tj', $parser->getPageContent(2));
        self::assertStringContainsString('new', $parser->getPageContent(4));
        self::assertNull(self::page($parser, 1, 'Annots'));
        self::assertSame('agree', self::page($parser, 4, 'Annots/0/T'));
        self::assertSame('agree', self::catalog($parser, 'AcroForm/Fields/0/T'));
    }

    public function testExtractsAndSplitsLoadedPages(): void
    {
        $document = PdfDocument::loadFromString(self::document(['(one) Tj', '(two) Tj', '(three) Tj']));

        $extracted = PdfParser::parseString($document->extractPages([2, 0, 2])->render());
        self::assertSame(
            ['(three) Tj', '(one) Tj', '(three) Tj'],
            array_map($extracted->getPageContent(...), [0, 1, 2]),
        );

        $chunks = $document->split(2);
        self::assertCount(2, $chunks);
        $last = $chunks[1]->render();
        self::assertSame('(three) Tj', PdfParser::parseString($last)->getPageContent(0));
        self::assertStringNotContainsString('(one)', $last);

        $this->expectException(\InvalidArgumentException::class);
        $document->split(0);
    }

    public function testRefusesToChangeEncryptedDocuments(): void
    {
        $pdf = self::encryptedDocument();
        $document = PdfDocument::loadFromString($pdf);
        self::assertTrue($document->isEncrypted());
        self::assertSame($pdf, $document->render());

        $document->getPage(0)?->addText('new', 1, 1);
        $this->expectException(WriteException::class);
        $document->render();
    }

    public function testEncryptionCanBeRemoved(): void
    {
        $document = PdfDocument::loadFromString(self::encryptedDocument('user'), 'user')->removeEncryption();
        self::assertFalse($document->isEncrypted());
        $document->getPage(0)?->addText('added', 50, 50);
        $other = PdfDocument::loadFromString(self::encryptedDocument())->removeEncryption();
        $pdf = $document->merge($other)->render();

        self::assertStringNotContainsString('/Encrypt', $pdf);
        $extractor = TextExtractor::fromString($pdf);
        self::assertSame(2, PdfParser::parseString($pdf)->getPageCount());
        self::assertStringContainsString('added', $extractor->extractText(0));
        self::assertSame(
            TextExtractor::fromString(self::encryptedDocument())->extractText(0),
            $extractor->extractText(1),
        );
        self::assertQpdfAccepts($pdf);
    }

    public function testLinksAreAdded(): void
    {
        $original = self::document(['q Q'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots [21 0 R] >>',
            21 => '<< /Type /Annot /Subtype /Link /Rect [0 0 9 9] >>',
        ]);
        $document = PdfDocument::loadFromString($original);
        $document->getPage(0)?->addLink(10, 20, 30, 40, 'https://example.com/?a=(1)');
        $document->addPage()->getPage(1)?->addLink(1, 2, 3, 4, 'mailto:a@example.com');
        $pdf = $document->render();

        $parser = PdfParser::parseString($pdf);
        self::assertSame([0, 0, 9, 9], self::page($parser, 0, 'Annots/0/Rect'));
        self::assertEquals([10, 20, 40, 60], self::page($parser, 0, 'Annots/1/Rect'));
        self::assertSame('https://example.com/?a=(1)', self::page($parser, 0, 'Annots/1/A/URI'));
        self::assertSame('mailto:a@example.com', self::page($parser, 1, 'Annots/0/A/URI'));
        self::assertQpdfAccepts($pdf);

        $this->expectException(\InvalidArgumentException::class);
        $document->getPage(0)?->addLink(1, 1, 1, 1, 'relative.html');
    }

    public function testLoadsEncryptedDocumentsWithAPassword(): void
    {
        $pdf = self::encryptedDocument('user');

        self::assertSame(1, PdfDocument::loadFromString($pdf, 'user')->getPageCount());
        self::assertSame($pdf, PdfDocument::loadFromString($pdf, 'owner')->render());

        $this->expectException(InvalidPasswordException::class);
        PdfDocument::loadFromString($pdf);
    }

    public function testRefusesPagesOfEncryptedDocuments(): void
    {
        $document = PdfDocument::create()->merge(PdfDocument::loadFromString(self::encryptedDocument()));

        $this->expectException(WriteException::class);
        $document->render();
    }

    public function testEndsOnCyclicPageTreesAndIgnoresCounts(): void
    {
        $cyclic = PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [2 0 R 3 0 R] /Count 2000000000 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 9 9] >>',
        ]);

        $document = PdfDocument::loadFromString($cyclic);

        self::assertSame(1, $document->getPageCount());
        self::assertSame(1, PdfParser::parseString($document->render())->getPageCount());
    }

    public function testFindsPagesBelowIndirectKids(): void
    {
        $document = PdfDocument::loadFromString(self::document(['(a) Tj'], [
            2 => '<< /Type /Pages /Kids 9 0 R /Count 1 /MediaBox [0 0 9 9] >>',
            9 => '[11 0 R]',
        ]));

        self::assertSame('(a) Tj', PdfParser::parseString($document->render())->getPageContent(0));
    }

    private static function image(): Image
    {
        return Image::fromRawData("\xFF\x00\x00", 1, 1);
    }

    private static function subtype(PdfParser $parser, string $path): mixed
    {
        $stream = self::find($parser, $parser->getPage(0), $path);
        self::assertInstanceOf(PdfStream::class, $stream);

        return self::look($parser, $stream->getDictionary()->get('Subtype'));
    }

    private static function decode(PdfParser $parser, mixed $stream): string
    {
        self::assertInstanceOf(PdfStream::class, $stream);

        return $parser->decodeStream($stream);
    }
}
