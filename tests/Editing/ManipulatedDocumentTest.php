<?php

declare(strict_types=1);

namespace PdfLib\Tests\Editing;

use PdfLib\Document\PdfDocument;
use PdfLib\Exception\WriteException;
use PdfLib\Font\Type1Font;
use PdfLib\Manipulation\Cropper;
use PdfLib\Manipulation\Merger;
use PdfLib\Manipulation\Optimizer;
use PdfLib\Manipulation\Rotator;
use PdfLib\Manipulation\Splitter;
use PdfLib\Manipulation\Stamper;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Tests\Support\TestOutput;
use PHPUnit\Framework\Attributes\DataProvider;

final class ManipulatedDocumentTest extends EditingTestCase
{
    use QpdfAssertions;

    /**
     * @return array<string, array{\Closure(string): string}>
     */
    public static function provideManipulations(): array
    {
        return [
            'merge' => [static fn(string $pdf): string => (new Merger())->addContent($pdf)->merge()],
            'split' => [static fn(string $pdf): string => self::splitter($pdf)->extractPages('all')->getContent()],
            'rotate' => [static fn(string $pdf): string => (new Rotator())->loadContent($pdf)
                ->rotatePage(1, 90)->apply()->getContent()],
            'crop' => [static fn(string $pdf): string => (new Cropper())->loadContent($pdf)
                ->setCropBox(1, 1, 100, 100)->apply()->getContent()],
            'stamp' => [static fn(string $pdf): string => (new Stamper())->loadContent($pdf)
                ->addFooter('stamp')->apply()->render()],
            'optimize' => [static fn(string $pdf): string => (new Optimizer())->loadContent($pdf)
                ->setLevel(Optimizer::LEVEL_MAXIMUM)->optimize()],
        ];
    }

    public function testOptimizerKeepsStreamsInExternalFiles(): void
    {
        $data = str_repeat('ignored ', 100);
        $pdf = self::document(['q Q'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /PieceInfo 50 0 R >>',
            50 => PdfBuilder::stream($data, '/F (data.bin) /FFilter /ASCIIHexDecode'),
        ]);

        $optimized = (new Optimizer())->loadContent($pdf)->setLevel(Optimizer::LEVEL_MAXIMUM)->optimize();

        $parser = PdfParser::parseString($optimized);
        $stream = self::find($parser, $parser->getPage(0), 'PieceInfo');
        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertFalse($stream->getDictionary()->has('Filter'));
        self::assertSame($data, $stream->getData());
    }

    /**
     * @param \Closure(string): string $manipulate
     */
    #[DataProvider('provideManipulations')]
    public function testKeepsPagesFormAndBookmarks(\Closure $manipulate): void
    {
        $pdf = self::document(['BT /F1 12 Tf (one) Tj ET', str_repeat('% padding', 100)], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots [21 0 R] >>',
            21 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /V (Ann) /Rect [0 0 50 20] /P 11 0 R >>',
            31 => '<< /First 32 0 R /Last 32 0 R /Count 1 >>',
            32 => '<< /Title (Second page) /Parent 31 0 R /Dest [12 0 R /Fit] >>',
        ], '/AcroForm << /Fields [21 0 R] /DR << /Font << /Helv 3 0 R >> >> /DA (/Helv 0 Tf) >> /Outlines 31 0 R');

        $output = $manipulate($pdf);

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertSame(2, $parser->getPageCount());
        self::assertStringContainsString('/F1 12 Tf (one) Tj', $parser->getPageContent(0));
        self::assertSame('Helvetica', self::page($parser, 0, 'Resources/Font/F1/BaseFont')
            ?? self::page($parser, 0, 'Parent/Resources/Font/F1/BaseFont'));
        self::assertSame('name', self::catalog($parser, 'AcroForm/Fields/0/T'));
        self::assertSame('Ann', self::page($parser, 0, 'Annots/0/V'));
        self::assertSame('Helvetica', self::catalog($parser, 'AcroForm/DR/Font/Helv/BaseFont'));
        self::assertSame('Second page', self::catalog($parser, 'Outlines/First/Title'));
    }

    /**
     * @param \Closure(string): string $manipulate
     */
    #[DataProvider('provideManipulations')]
    public function testRefusesEncryptedDocuments(\Closure $manipulate): void
    {
        $this->expectException(WriteException::class);
        $manipulate(self::encryptedDocument());
    }

    /**
     * @param \Closure(string): string $manipulate
     */
    #[DataProvider('provideManipulations')]
    public function testKeepsNamesIntact(\Closure $manipulate): void
    {
        $name = '/X#3E#3E#0Aendobj#0A99#200#20obj#0A#3C#3C#2FJavaScript#2F';
        $pdf = self::document(['(a) Tj' . str_repeat(' ', 2000)], [
            11 => "<< /Type /Page /Parent 2 0 R /Contents 101 0 R /MediaBox [0 0 200 300] /Foo $name /Num 0.00001 >>",
        ]);

        $parser = PdfParser::parseString($manipulate($pdf));

        self::assertSame("X>>\nendobj\n99 0 obj\n<</JavaScript/", self::page($parser, 0, 'Foo'));
        self::assertEqualsWithDelta(0.00001, self::page($parser, 0, 'Num'), 1e-9);
    }

    public function testMergesFormsWithoutMixingFields(): void
    {
        $form = static fn(string $value, string $font): string => self::document(['(a) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots [21 0 R] >>',
            21 => "<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /V ($value) /DA (/F 9 Tf) /Rect [0 0 50 20] >>",
            22 => "<< /Type /Font /Subtype /Type1 /BaseFont /$font >>",
        ], '/AcroForm << /Fields [21 0 R] /DR << /Font << /F 22 0 R >> >> >>');

        $output = (new Merger())
            ->addContent($form('first', 'Helvetica'))
            ->addContent($form('second', 'Courier'))
            ->merge();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertSame('name', self::catalog($parser, 'AcroForm/Fields/0/T'));
        self::assertSame('first', self::catalog($parser, 'AcroForm/Fields/0/V'));
        self::assertSame('name_2', self::catalog($parser, 'AcroForm/Fields/1/T'));
        self::assertSame('second', self::page($parser, 1, 'Annots/0/V'));

        // The appearance of the second field still uses its own font.
        $appearance = self::catalog($parser, 'AcroForm/Fields/1/DA');
        self::assertIsString($appearance);
        $name = self::match('~^/(\S+) 9 Tf$~', $appearance);
        self::assertSame('Courier', self::catalog($parser, "AcroForm/DR/Font/$name/BaseFont"));
        self::assertSame('Helvetica', self::catalog($parser, 'AcroForm/DR/Font/F/BaseFont'));
    }

    public function testKeepsDestinationsOfMergedDocumentsApart(): void
    {
        $linked = static fn(string $content): string => self::document([$content], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots [20 0 R] >>',
            20 => '<< /Type /Annot /Subtype /Link /Rect [0 0 9 9] /Dest (top) >>',
        ], '/Names << /Dests << /Names [(top) [11 0 R /Fit]] >> >>');

        $parser = PdfParser::parseString(
            (new Merger())->addContent($linked('(one) Tj'))->addContent($linked('(two) Tj'))->merge(),
        );

        $target = self::find($parser, $parser->getPage(1), 'Annots/0/Dest');
        self::assertInstanceOf(PdfArray::class, $target);
        $page = $parser->getPage(1);
        self::assertNotNull($page);
        self::assertEquals($page->get('Contents'), self::pageEntry($parser, $target->get(0), 'Contents'));
    }

    public function testKeepsLayersOfMergedDocumentsHidden(): void
    {
        $layered = static fn(string $name): string => self::document(['/OC /L BDC (a) Tj EMC'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Resources << /Properties << /L 20 0 R >> >> >>',
            20 => "<< /Type /OCG /Name ($name) >>",
        ], '/OCProperties << /OCGs [20 0 R] /D << /OFF [20 0 R] /Order [20 0 R] >> >>');

        $parser = PdfParser::parseString(
            (new Merger())->addContent($layered('A'))->addContent($layered('B'))->merge(),
        );

        self::assertSame('A', self::catalog($parser, 'OCProperties/OCGs/0/Name'));
        self::assertSame('B', self::catalog($parser, 'OCProperties/OCGs/1/Name'));
        self::assertSame('B', self::catalog($parser, 'OCProperties/D/OFF/1/Name'));
    }

    public function testDoesNotRepeatSharedObjects(): void
    {
        $contents = array_fill(0, 20, '/Big Do');
        $pdf = self::document($contents, [
            2 => '<< /Type /Pages /Kids [' . implode(' ', array_map(
                static fn(int $number): string => "$number 0 R",
                range(11, 30),
            )) . '] /Count 20 /MediaBox [0 0 9 9] /Resources << /XObject << /Big 5 0 R >> >> >>',
            5 => PdfBuilder::stream(str_repeat('% shared ', 20000), '/Type /XObject /Subtype /Form /BBox [0 0 1 1]'),
        ]);

        self::assertLessThan(strlen($pdf) + 5000, strlen((new Merger())->addContent($pdf)->merge()));
        self::assertLessThan(
            strlen($pdf) + 5000,
            strlen((new Rotator())->loadContent($pdf)->rotatePages(90)->apply()->getContent()),
        );
    }

    public function testExtractedPageDoesNotCarryOtherPages(): void
    {
        $pdf = self::document(['(one) Tj', '(SECRET) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots [20 0 R] >>',
            20 => '<< /Type /Annot /Subtype /Link /Rect [0 0 9 9] /Dest [12 0 R /Fit] >>',
        ]);

        $result = self::splitter($pdf)->extractPage(1);

        self::assertSame(1, $result->getPageCount());
        self::assertStringNotContainsString('SECRET', $result->getContent());
    }

    public function testCountsPagesAndNotTheirContent(): void
    {
        $content = '(<< /Type /Page >> endobj /Type /Pages /Count 9) Tj';

        $result = self::splitter(self::document([$content, $content]))->extractPage(2);

        self::assertSame(1, $result->getPageCount());
        self::assertSame($content, PdfParser::parseString($result->getContent())->getPageContent(0));
    }

    public function testMergesScriptsThatFormsNeed(): void
    {
        $scripted = static fn(string $field, string $script): string => self::document(['(a) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Annots [21 0 R] >>',
            21 => "<< /Type /Annot /Subtype /Widget /FT /Tx /T ($field) /Rect [0 0 50 20] >>",
        ], "/AcroForm << /Fields [21 0 R] >> /Names << /JavaScript << /Names [(init) << /S /JavaScript /JS ($script) >>] >> >>");

        $parser = PdfParser::parseString(
            (new Merger())->addContent($scripted('a', 'first'))->addContent($scripted('b', 'second'))->merge(),
        );

        $names = self::find($parser, $parser->getCatalog(), 'Names/JavaScript/Names');
        self::assertInstanceOf(PdfArray::class, $names);
        $scripts = [];
        for ($i = 0; $i < count($names); $i += 2) {
            $scripts[self::look($parser, $names->get($i))] = self::look($parser, $names->get($i + 1), 'JS');
        }
        sort($scripts);
        self::assertSame(['first', 'second'], $scripts, 'Scripts of the same name must both stay');
    }

    public function testSplitterRejectsSelectionsWithoutPages(): void
    {
        $splitter = self::splitter(self::document(['(one) Tj', '(two) Tj']));

        foreach ([
            static fn() => $splitter->extractFirst(0),
            static fn() => $splitter->extractLast(0),
            static fn() => $splitter->extractPage(99),
            static fn() => $splitter->extractPages('2-1'),
            static fn() => $splitter->extractPages('a'),
            static fn() => $splitter->extractPages([]),
            static fn() => $splitter->splitByPageCount(0),
        ] as $i => $extract) {
            try {
                $extract();
                self::fail("Selection $i must be refused");
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertSame(1, $splitter->extractPages('2-')->getPageCount());
        self::assertSame(2, $splitter->extractLast(5)->getPageCount());
    }

    public function testSplitterUsesThePrefix(): void
    {
        $directory = TestOutput::directory('editing-' . bin2hex(random_bytes(4)));

        $files = self::splitter(self::document(['(one) Tj', '(two) Tj']))->splitToFiles($directory, 'invoice_');

        self::assertSame([1 => 'invoice_1.pdf', 2 => 'invoice_2.pdf'], array_map(basename(...), $files));
        self::assertFileExists($files[2]);
    }

    public function testStamperDrawsOverOrBehindThePage(): void
    {
        $stamper = (new Stamper())->loadContent(self::document(['(old) Tj', '(other) Tj']))
            ->addTextStamp('behind', ['pages' => [1]], Stamper::LAYER_BACKGROUND)
            ->addTextStamp('over', ['pages' => 'first', 'opacity' => 0.5]);

        $output = $stamper->apply()->render();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertMatchesRegularExpression('/behind.*\(old\) Tj.*GS500 gs.*over/s', $parser->getPageContent(0));
        self::assertSame('(other) Tj', $parser->getPageContent(1));
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function provideRotations(): array
    {
        // The displayed page is 200 x 300, or 300 x 200 if turned sideways.
        return [
            'upright' => [0, '1.0000 0.0000 -0.0000 1.0000 110.0000 120.0000'],
            'clockwise' => [90, '0.0000 1.0000 -1.0000 0.0000 280.0000 110.0000'],
            'upside down' => [180, '-1.0000 0.0000 -0.0000 -1.0000 290.0000 380.0000'],
            'counter-clockwise' => [270, '-0.0000 -1.0000 1.0000 -0.0000 120.0000 390.0000'],
        ];
    }

    #[DataProvider('provideRotations')]
    public function testStampsAreUprightOnTheDisplayedPage(int $rotation, string $matrix): void
    {
        $pdf = self::document(['(a) Tj'], [
            11 => "<< /Type /Page /Parent 2 0 R /Contents 101 0 R /CropBox [100 100 300 400] /Rotate $rotation >>",
        ]);
        $output = (new Stamper())->loadContent($pdf)->addTextStamp('mark', ['x' => 10, 'y' => 20])->apply()->render();

        $content = PdfParser::parseString($output)->getPageContent(0);

        $expected = array_map(floatval(...), explode(' ', $matrix));
        $actual = array_map(floatval(...), explode(' ', self::match('/((?:-?[\d.]+ ){6})Tm/', $content)));
        self::assertEqualsWithDelta($expected, array_slice($actual, 0, 6), 0.001);
    }

    public function testStampsAreCenteredWithTheWidthOfTheText(): void
    {
        $font = Type1Font::helvetica();
        $output = (new Stamper())->loadContent(self::document(['(a) Tj']))
            ->addTextStamp('iiiiWWWW', ['position' => Stamper::POSITION_BOTTOM_CENTER, 'fontSize' => 20])
            ->apply()->render();

        $content = PdfParser::parseString($output)->getPageContent(0);

        $x = self::match('/([\d.]+) [\d.]+ (?:Td|Tm)/', $content);
        self::assertEqualsWithDelta((300 - $font->getTextWidth('iiiiWWWW', 20)) / 2, (float) $x, 0.001);
    }

    public function testRotatorAddsToTheRotationAndResetsIt(): void
    {
        $pdf = self::document(['(a) Tj', '(b) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Rotate 90 >>',
        ]);

        $rotator = (new Rotator())->loadContent($pdf)->rotatePage(1, 90)->rotatePage(2, -90);
        self::assertSame(180, $rotator->getPageRotation(1));
        $parser = PdfParser::parseString($rotator->apply()->getContent());
        self::assertSame(180, self::page($parser, 0, 'Rotate'));
        self::assertSame(270, self::page($parser, 1, 'Rotate'));

        $rotator->resetPageRotation(1);
        self::assertSame(0, $rotator->getPageRotation(1));
        $parser = PdfParser::parseString($rotator->apply()->getContent());
        self::assertSame(0, self::page($parser, 0, 'Rotate') ?? 0);
    }

    public function testCropperMeasuresFromTheCornerOfThePage(): void
    {
        $pdf = self::document(['(a) Tj'], [
            11 => '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /MediaBox [100 100 300 300] >>',
        ]);

        $parser = PdfParser::parseString(
            (new Cropper())->loadContent($pdf)->cropTo(100, 100)->apply()->getContent(),
        );

        self::assertSame([150, 150, 250, 250], self::page($parser, 0, 'CropBox'));
        self::assertSame([100, 100, 300, 300], self::page($parser, 0, 'MediaBox'));
    }

    public function testCropperRejectsEmptyBoxes(): void
    {
        $cropper = (new Cropper())->loadContent(self::document(['(a) Tj']));

        $this->expectException(\InvalidArgumentException::class);
        $cropper->setCropBox(100, 100, 100, 200)->apply();
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function provideInformation(): array
    {
        return ['indirect' => ['/Info 6 0 R', 1], 'direct' => ['/Info << /Title (T) >>', 2]];
    }

    #[DataProvider('provideInformation')]
    public function testOptimizerCompressesAndDropsUnusedObjects(string $info, int $removed): void
    {
        $pdf = self::document([str_repeat('0 0 m 9 9 l S ', 500)], [
            40 => PdfBuilder::stream(str_repeat('unused', 500)),
            5 => PdfBuilder::stream(str_repeat('<x/>', 20), '/Type /Metadata /Subtype /XML'),
            6 => '<< /Title (T) >>',
        ], '/Metadata 5 0 R', $info . ' /ID [<AABB> <CCDD>]');

        $optimizer = (new Optimizer())->loadContent($pdf);
        $output = $optimizer->optimize();

        self::assertQpdfAccepts($output);
        self::assertLessThan(3000, strlen($output));
        self::assertStringContainsString('<x/><x/>', $output);
        self::assertStringContainsString('AABB', strtoupper($output));
        $parser = PdfParser::parseString($output);
        self::assertSame(str_repeat('0 0 m 9 9 l S ', 500), $parser->getPageContent(0));
        self::assertSame('T', PdfDocument::loadFromString($output)->getTitle());
        self::assertSame($removed, $optimizer->getStatistics()['objectsRemoved']);
    }

    public function testOptimizerHandlesLargeStreamsAndStreamKeywords(): void
    {
        // More than the backtracking limit of regular expressions.
        $content = '(endstream endobj 1 0 obj) Tj ' . str_repeat('0 0 m ', 400000);

        $output = (new Optimizer())->loadContent(self::document([$content]))->optimize();

        self::assertLessThan(20000, strlen($output));
        self::assertSame($content, PdfParser::parseString($output)->getPageContent(0));
    }

    public function testOptimizerReadsObjectStreams(): void
    {
        $pdf = PdfBuilder::withStream([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            4 => PdfBuilder::stream(str_repeat('0 0 m ', 500)),
        ], '', [
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 9 9] /Resources << >> /Contents 4 0 R >>',
        ]);

        $output = (new Optimizer())->loadContent($pdf)->optimize();

        self::assertQpdfAccepts($output);
        self::assertLessThan(strlen($pdf), strlen($output));
        self::assertSame(str_repeat('0 0 m ', 500), PdfParser::parseString($output)->getPageContent(0));
    }

    public function testOptimizerMergesDuplicatesButNotPages(): void
    {
        $image = PdfBuilder::stream(random_bytes(3000), '/Type /XObject /Subtype /Image /Width 1000 /Height 1'
            . ' /BitsPerComponent 8 /ColorSpace /DeviceRGB');
        $page = '<< /Type /Page /Parent 2 0 R /Contents 101 0 R /Resources << /XObject << /A 5 0 R /B 6 0 R >>'
            . ' /Font << /F 7 0 R /G 8 0 R >> >> >>';
        $pdf = self::document(['/A Do /B Do', ''], [
            5 => $image,
            6 => $image,
            7 => self::HELVETICA,
            8 => self::HELVETICA,
            11 => $page,
            12 => $page,
        ]);

        $optimizer = (new Optimizer())->loadContent($pdf)->setLevel(Optimizer::LEVEL_MAXIMUM);
        $output = $optimizer->optimize();

        self::assertQpdfAccepts($output);
        self::assertLessThan(strlen($pdf) - 3000, strlen($output));
        $parser = PdfParser::parseString($output);
        self::assertSame(2, $parser->getPageCount());
        $objects = self::find($parser, $parser->getPage(0), 'Resources/XObject');
        self::assertInstanceOf(PdfDictionary::class, $objects);
        self::assertSame(self::number($objects->get('A')), self::number($objects->get('B')));
        self::assertSame(2, self::catalog($parser, 'Pages/Count'));
        self::assertGreaterThanOrEqual(2, $optimizer->getStatistics()['duplicatesRemoved']);
    }

    public function testOptimizerDoesNotFollowLongChainsOfDuplicates(): void
    {
        // Every pass makes one more pair identical, which would take a pass per object.
        $objects = [];
        for ($i = 0; $i < 500; $i++) {
            foreach ([1000, 2000] as $base) {
                $next = $i < 499 ? '/Next ' . ($base + $i + 1) . ' 0 R' : '';
                $objects[$base + $i] = "<< /Type /Encoding /Index $i $next >>";
            }
        }
        $pdf = self::document(['(a) Tj'], $objects, '/A 1000 0 R /B 2000 0 R');

        $optimizer = (new Optimizer())->loadContent($pdf)->setLevel(Optimizer::LEVEL_MAXIMUM);
        $output = $optimizer->optimize();

        self::assertQpdfAccepts($output);
        self::assertSame(10, $optimizer->getStatistics()['duplicatesRemoved']);
    }

    public function testOptimizerReturnsTheOriginalIfItCannotHelp(): void
    {
        $pdf = self::document(['']);
        $once = (new Optimizer())->loadContent($pdf)->optimize();

        self::assertSame($once, (new Optimizer())->loadContent($once)->optimize());
        self::assertLessThanOrEqual(strlen($pdf), strlen($once));
    }

    public function testOptimizerRefusesSignedDocuments(): void
    {
        $pdf = self::document(['(a) Tj'], [
            21 => '<< /FT /Sig /T (s) /V 22 0 R >>',
            22 => '<< /Type /Sig /ByteRange [0 1 2 3] /Contents <ABCD> >>',
        ], '/AcroForm << /Fields [21 0 R] /SigFlags 3 >>');

        $this->expectException(WriteException::class);
        (new Optimizer())->loadContent($pdf)->optimize();
    }

    private static function splitter(string $pdf): Splitter
    {
        return (new Splitter())->loadContent($pdf);
    }

    private static function pageEntry(PdfParser $parser, ?PdfObject $page, string $key): mixed
    {
        $page = self::find($parser, $page, '');
        self::assertInstanceOf(PdfDictionary::class, $page);

        return $page->get($key);
    }
}
