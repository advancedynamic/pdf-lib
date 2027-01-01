<?php

declare(strict_types=1);

namespace PdfLib\Tests\Editing;

use PdfLib\Document\ContentDisposition;
use PdfLib\Document\Metadata;
use PdfLib\Document\PdfDocument;
use PdfLib\Font\TrueTypeFont;
use PdfLib\Font\Type1Font;
use PdfLib\Page\PageBox;
use PdfLib\Page\PageSize;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Font\FontBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;

final class DocumentOutputTest extends EditingTestCase
{
    use QpdfAssertions;

    public function testEmbedsFontsWithTheGlyphsOfAllPages(): void
    {
        $font = TrueTypeFont::fromString((new FontBuilder())->build());
        $document = PdfDocument::create()->addPage(PageSize::a4())->addPage(PageSize::a4());
        $document->getPage(0)?->setFont($font, 12)->addText('A', 50, 50);
        $document->getPage(1)?->addText("\u{0416}", 50, 50, ['font' => $font]);

        $output = $document->render();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertStringContainsString('<0002> Tj', $parser->getPageContent(0));
        self::assertStringContainsString('<0006> Tj', $parser->getPageContent(1));

        $references = [];
        foreach ([0, 1] as $index) {
            $fonts = self::find($parser, $parser->getPage($index), 'Resources/Font');
            self::assertInstanceOf(PdfDictionary::class, $fonts);
            self::assertCount(1, $fonts);
            $references[] = self::number(array_values($fonts->getValue())[0]);
        }
        self::assertSame($references[0], $references[1], 'The font must be written once');
        self::assertSame('Type0', self::look($parser, $parser->getObject($references[0]), 'Subtype'));
        self::assertSame(1, substr_count($output, '/FontFile2'));

        $widths = self::look($parser, $parser->getObject($references[0]), 'DescendantFonts/0/W');
        self::assertIsArray($widths);
        self::assertStringContainsString('600', (string) json_encode($widths));
        self::assertStringContainsString('700', (string) json_encode($widths));

        // Rendering again must give a complete font as well.
        self::assertStringContainsString('/FontFile2', $document->render());
    }

    public function testEmbedsFontsOnLoadedPages(): void
    {
        $font = TrueTypeFont::fromString((new FontBuilder())->build());
        $document = PdfDocument::loadFromString(self::document(['BT /F1 9 Tf (old) Tj ET']));
        $document->getPage(0)?->setFont($font, 12)->addText('A', 50, 50);

        $output = $document->render();

        self::assertQpdfAccepts($output);
        $parser = PdfParser::parseString($output);
        self::assertSame('Helvetica', self::page($parser, 0, 'Resources/Font/F1/BaseFont'));
        self::assertSame('Type0', self::page($parser, 0, 'Resources/Font/F1x2/Subtype'));
    }

    public function testKeepsFontsOfCanvasesAndPagesApart(): void
    {
        $document = PdfDocument::create()->addPage();
        $page = $document->getPage(0);
        self::assertNotNull($page);
        $page->addText('page', 10, 10);
        $canvas = $page->getCanvas();
        $stream = $canvas->getContentStream();
        $name = $stream->registerFont(Type1Font::courier());
        $stream->beginText()->setFont($name, 10)->showText('canvas')->endText();
        $page->applyCanvas($canvas);

        $parser = PdfParser::parseString($document->render());

        self::assertSame('Helvetica', self::page($parser, 0, 'Resources/Font/F1/BaseFont'));
        $name = self::match('~/(\S+) 10\.0000 Tf\s+\(canvas\)~', $parser->getPageContent(0));
        self::assertSame('Courier', self::page($parser, 0, "Resources/Font/$name/BaseFont"));
    }

    public function testKeepsUnicodeMetadataAndUnknownEntries(): void
    {
        $document = PdfDocument::loadFromString(self::document(
            [''],
            [6 => '<< /Title <FEFF00430061006600E9> /Author (J\366rg) /Company (ACME) /Trapped /True'
                . " /CreationDate (D:2020) >>"],
            '',
            '/Info 6 0 R',
        ));
        self::assertSame('Café', $document->getTitle());
        self::assertSame('Jörg', $document->getAuthor());
        self::assertNull($document->getMetadata()->getProducer());
        self::assertSame('2020-01-01', $document->getMetadata()->getCreationDate()?->format('Y-m-d'));

        $document->setTitle('Привет');
        $output = $document->render();
        $parser = PdfParser::parseString($output);
        $info = self::find($parser, $parser->getTrailer(), 'Info');
        self::assertSame('ACME', self::look($parser, $info, 'Company'));
        self::assertSame('True', self::look($parser, $info, 'Trapped'));
        self::assertSame("\xFE\xFF" . mb_convert_encoding('Привет', 'UTF-16BE', 'UTF-8'), self::look($parser, $info, 'Title'));
        self::assertSame('Привет', PdfDocument::loadFromString($output)->getTitle());
    }

    public function testRejectsMetadataThatIsNotUtf8(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Metadata())->setTitle("Caf\xE9")->toDictionary();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideFilenames(): array
    {
        return [
            'plain' => ['report.pdf', 'attachment; filename="report.pdf"'],
            'header' => ["a\r\nX-Injected: 1", ''],
            'quote' => ["a\"; filename*=UTF-8''evil.html; x=\"", ''],
            'backslash' => ['a\\', ''],
            'unicode' => ['Café.pdf', ''],
            'not UTF-8' => ["Caf\xE9.pdf", ''],
            'path' => ['../../etc/passwd', ''],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('provideFilenames')]
    public function testFilenamesCannotAddHeadersOrParameters(string $filename, string $expected): void
    {
        $header = ContentDisposition::create($filename, true);

        self::assertMatchesRegularExpression(
            '~^attachment; filename="[^"\\\\\x00-\x1F/\x7F-\xFF]+"(; filename\*=UTF-8\'\'(?:[\w!#$&+.^`|\~-]|%[0-9A-F]{2})+)?$~D',
            $header,
        );
        if ($expected !== '') {
            self::assertSame($expected, $header);
        }
    }

    public function testUnicodeFilenamesAreKept(): void
    {
        self::assertStringEndsWith("; filename*=UTF-8''Caf%C3%A9.pdf", ContentDisposition::create('Café.pdf', false));
        self::assertStringStartsWith('inline; ', ContentDisposition::create('Café.pdf', false));
    }

    public function testReadsBoxesDefensively(): void
    {
        $box = static fn(float ...$values): PdfArray => new PdfArray(array_map(PdfNumber::real(...), array_values($values)));

        self::assertSame([1.0, 2.0, 3.0, 4.0], PageBox::tryFromPdfArray($box(3, 4, 1, 2))?->toArray());
        self::assertNull(PageBox::tryFromPdfArray($box(1, 2, 3)));
        $this->expectException(\InvalidArgumentException::class);
        PageBox::fromPdfArray($box(1, 2, 3));
    }
}
