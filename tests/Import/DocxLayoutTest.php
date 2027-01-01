<?php

declare(strict_types=1);

namespace PdfLib\Tests\Import;

use PdfLib\Document\PdfDocument;
use PdfLib\Html\ConversionException;
use PdfLib\Import\Docx\DocxToPdfConverter;
use PdfLib\Import\OfficeLimits;
use PdfLib\Tests\Html\DrawnText;
use PdfLib\Tests\Html\HtmlImageTest;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocxLayoutTest extends TestCase
{
    use QpdfAssertions;

    public function testTextZeroIsKept(): void
    {
        self::assertSame(['before|0|after'], self::read(self::p('before') . self::p('0') . self::p('after')));
    }

    public function testParagraphWithPageBreakKeepsItsText(): void
    {
        $paragraph = '<w:p><w:r><w:t>two</w:t></w:r><w:r><w:br w:type="page"/></w:r><w:r><w:t>three</w:t></w:r></w:p>';

        self::assertSame(['one|two', 'three|four'], self::read(self::p('one') . $paragraph . self::p('four')));
    }

    public function testPageBreakBefore(): void
    {
        $paragraph = '<w:p><w:pPr><w:pageBreakBefore/></w:pPr><w:r><w:t>two</w:t></w:r></w:p>';

        self::assertSame(['one', 'two'], self::read(self::p('one') . $paragraph));
    }

    public function testHyperlinksTabsAndLineBreaks(): void
    {
        $pdf = self::convert(
            '<w:p><w:r><w:t xml:space="preserve">See </w:t></w:r><w:hyperlink><w:r><w:t>LINK</w:t></w:r></w:hyperlink>'
            . '<w:r><w:t>a</w:t><w:tab/><w:t>b</w:t><w:br/><w:t>c</w:t></w:r></w:p>',
        );

        self::assertSame('See |LINK|a|b|c', DrawnText::readStrings($pdf)[0]);
        self::assertGreaterThan(DrawnText::find($pdf, 'a')->x + 8, DrawnText::find($pdf, 'b')->x);
        self::assertLessThan(DrawnText::find($pdf, 'b')->y, DrawnText::find($pdf, 'c')->y);
        self::assertSame(DrawnText::find($pdf, 'See')->x, DrawnText::find($pdf, 'c')->x);
    }

    public function testInsertedTextIsKeptAndDeletedTextIsNot(): void
    {
        $body = '<w:p><w:ins><w:r><w:t>new</w:t></w:r></w:ins><w:del><w:r><w:delText>old</w:delText></w:r></w:del></w:p>';

        self::assertSame(['new'], self::read($body));
    }

    public function testSetPagesSelectsResultPages(): void
    {
        $body = '';
        for ($i = 1; $i <= 120; $i++) {
            $body .= self::p("para $i.");
        }
        $file = OfficeFile::docx($body);
        $all = DrawnText::readStrings(DocxToPdfConverter::create()->toPdfDocument($file));

        self::assertSame(120, substr_count(implode('|', $all), 'para'));
        self::assertSame([$all[1]], DrawnText::readStrings(DocxToPdfConverter::create()->setPages([2])->toPdfDocument($file)));

        $this->expectException(\InvalidArgumentException::class);
        DocxToPdfConverter::create()->setPages([99])->toPdfDocument($file);
    }

    #[DataProvider('provideSizes')]
    public function testUnusualFontSizes(string $size): void
    {
        $text = self::read('<w:p><w:r><w:rPr><w:sz w:val="' . $size . '"/></w:rPr><w:t>hi</w:t></w:r></w:p>');

        self::assertSame('hi', str_replace('|', '', implode('', $text)));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideSizes(): iterable
    {
        yield ['0'];
        yield ['-4'];
        yield ['x'];
        yield ['1e300'];
        yield ['999999999999'];
    }

    public function testFormatsFromRunsAndStyles(): void
    {
        $styles = '<w:style w:type="paragraph" w:styleId="Base"><w:rPr><w:b/><w:color w:val="FF0000"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Derived"><w:basedOn w:val="Base"/><w:rPr><w:sz w:val="40"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="LoopA"><w:basedOn w:val="LoopB"/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="LoopB"><w:basedOn w:val="LoopA"/><w:rPr><w:i/></w:rPr></w:style>';
        $pdf = self::convert(
            '<w:p><w:pPr><w:pStyle w:val="Derived"/></w:pPr><w:r><w:t>styled</w:t></w:r>'
            . '<w:r><w:rPr><w:b w:val="0"/></w:rPr><w:t>normal</w:t></w:r></w:p>'
            . '<w:p><w:pPr><w:pStyle w:val="LoopA"/></w:pPr><w:r><w:t>loop</w:t></w:r></w:p>',
            $styles,
        );

        $styled = DrawnText::find($pdf, 'styled');
        self::assertSame(['Helvetica-Bold', 20.0], [$styled->font, $styled->size]);
        self::assertStringStartsWith('1.0000 0.0000 0.0', $styled->color);
        self::assertSame('Helvetica', DrawnText::find($pdf, 'normal')->font);
        self::assertSame('Helvetica-Oblique', DrawnText::find($pdf, 'loop')->font);
    }

    public function testRaisedText(): void
    {
        $pdf = self::convert('<w:p><w:r><w:t>x</w:t></w:r><w:r><w:rPr><w:position w:val="8"/></w:rPr><w:t>2</w:t></w:r></w:p>');

        self::assertEqualsWithDelta(4, DrawnText::find($pdf, '2')->y - DrawnText::find($pdf, 'x')->y, 0.01);
    }

    public function testAccentsAreNotConvertedTwice(): void
    {
        self::assertSame(["caf\u{E9}"], self::read(self::p("caf\u{E9}")));
    }

    public function testNumberedList(): void
    {
        $item = static fn(string $text, int $level = 0): string => "<w:p><w:pPr><w:numPr><w:ilvl w:val=\"$level\"/><w:numId w:val=\"1\"/></w:numPr></w:pPr>"
            . "<w:r><w:t>$text</w:t></w:r></w:p>";
        $level = static fn(int $number, string $format): string => "<w:lvl w:ilvl=\"$number\"><w:start w:val=\"1\"/><w:numFmt w:val=\"$format\"/>"
            . '<w:lvlText w:val="%' . ($number + 1) . '."/></w:lvl>';
        $numbering = OfficeFile::numbering(
            '<w:abstractNum w:abstractNumId="0">' . $level(0, 'decimal') . $level(1, 'lowerLetter') . '</w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>',
        );
        $file = OfficeFile::docx($item('one') . $item('sub', 1) . $item('two'), [
            'word/numbering.xml' => $numbering,
            'word/_rels/document.xml.rels' => OfficeFile::relationships(['rId1' => 'numbering|numbering.xml']),
        ]);

        self::assertSame(['1.|one|a.|sub|2.|two'], DrawnText::readStrings(DocxToPdfConverter::create()->toPdfDocument($file)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideLongMarkers(): array
    {
        return ['text' => [str_repeat('x', 1000)], 'numbers' => [str_repeat('%1', 500)]];
    }

    #[DataProvider('provideLongMarkers')]
    public function testListMarkersCountAsText(string $pattern): void
    {
        $item = '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr></w:p>';
        $file = OfficeFile::docx(str_repeat($item, 20), [
            'word/numbering.xml' => OfficeFile::numbering(
                "<w:abstractNum w:abstractNumId=\"0\"><w:lvl w:ilvl=\"0\"><w:lvlText w:val=\"$pattern\"/></w:lvl></w:abstractNum>"
                . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>',
            ),
            'word/_rels/document.xml.rels' => OfficeFile::relationships(['rId1' => 'numbering|numbering.xml']),
        ]);

        $this->expectException(ConversionException::class);
        $this->expectExceptionMessage('too much text');
        DocxToPdfConverter::create()->setLimits(new OfficeLimits(maxTextBytes: 15_000))->toPdfDocument($file);
    }

    public function testListWithAVeryLargeStart(): void
    {
        $item = '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>x</w:t></w:r></w:p>';
        $file = OfficeFile::docx(str_repeat($item, 2), [
            'word/numbering.xml' => OfficeFile::numbering(
                '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:start w:val="99999999999999999999"/><w:lvlText w:val="%1"/></w:lvl></w:abstractNum>'
                . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>',
            ),
            'word/_rels/document.xml.rels' => OfficeFile::relationships(['rId1' => 'numbering|numbering.xml']),
        ]);

        self::assertSame(['2147483647|x|2147483648|x'], DrawnText::readStrings(DocxToPdfConverter::create()->toPdfDocument($file)));
    }

    public function testTableWithMergedCells(): void
    {
        $cell = static fn(string $text, string $properties = ''): string => "<w:tc><w:tcPr>$properties</w:tcPr>" . self::p($text) . '</w:tc>';
        $pdf = self::convert(
            '<w:tbl><w:tr>' . $cell('tall', '<w:vMerge w:val="restart"/>') . $cell('wide', '<w:gridSpan w:val="2"/>') . '</w:tr>'
            . '<w:tr>' . $cell('', '<w:vMerge/>') . $cell('b') . $cell('c') . '</w:tr></w:tbl>',
        );

        self::assertSame(DrawnText::find($pdf, 'wide')->x, DrawnText::find($pdf, 'b')->x);
        self::assertSame(DrawnText::find($pdf, 'b')->y, DrawnText::find($pdf, 'c')->y);
        self::assertGreaterThan(DrawnText::find($pdf, 'b')->x, DrawnText::find($pdf, 'c')->x);
    }

    public function testImageComesFromTheRelationship(): void
    {
        $drawing = '<w:p><w:r><w:drawing><wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
            . '<wp:extent cx="1270000" cy="635000"/><a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<a:graphicData><a:blip r:embed="rId5"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
        $file = OfficeFile::docx($drawing, [
            'word/media/x.png' => HtmlImageTest::createPng(),
            'word/_rels/document.xml.rels' => OfficeFile::relationships(['rId5' => 'image|media/x.png']),
        ]);
        $pdf = DocxToPdfConverter::create()->toPdfDocument($file);

        self::assertStringContainsString('100.0000 0.0000 0.0000 50.0000 ', $pdf->getPages()[0]?->getRenderedContent() ?? '');
        self::assertQpdfAccepts($pdf->render());
    }

    private static function p(string $text): string
    {
        return "<w:p><w:r><w:t>$text</w:t></w:r></w:p>";
    }

    private static function convert(string $body, string $styles = ''): PdfDocument
    {
        return DocxToPdfConverter::create()->toPdfDocument(OfficeFile::docx($body, [], $styles));
    }

    /**
     * @return list<string>
     */
    private static function read(string $body): array
    {
        return DrawnText::readStrings(self::convert($body));
    }
}
