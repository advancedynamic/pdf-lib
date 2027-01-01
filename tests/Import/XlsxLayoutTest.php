<?php

declare(strict_types=1);

namespace PdfLib\Tests\Import;

use PdfLib\Document\PdfDocument;
use PdfLib\Html\ConversionException;
use PdfLib\Import\Xlsx\XlsxToPdfConverter;
use PdfLib\Tests\Html\DrawnText;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\TestCase;

final class XlsxLayoutTest extends TestCase
{
    use QpdfAssertions;

    public function testCellsWithoutReferences(): void
    {
        $pdf = self::convert('<row>' . self::cell('', 'AA') . self::cell('', 'BB') . '</row><row>' . self::cell('', 'CC') . '</row>');

        self::assertGreaterThan(DrawnText::find($pdf, 'AA')->x, DrawnText::find($pdf, 'BB')->x);
        self::assertSame(DrawnText::find($pdf, 'AA')->x, DrawnText::find($pdf, 'CC')->x);
        self::assertLessThan(DrawnText::find($pdf, 'AA')->y, DrawnText::find($pdf, 'CC')->y);
    }

    public function testLongCellsAreNotCut(): void
    {
        $text = 'This cell has more than thirty characters, and it has to be shown completely ' . str_repeat('word ', 60) . 'END';
        $pdf = self::convert('<row r="1">' . self::cell('A1', $text) . self::cell('B1', '1234567890123456789012') . '</row>');
        $strings = DrawnText::readStrings($pdf)[0];

        self::assertSame(60, substr_count($strings, 'word'));
        self::assertStringContainsString('END', $strings);
        self::assertStringContainsString('1234567890123456789012', $strings);
    }

    public function testManyColumnsContinueOnOtherPages(): void
    {
        $cells = '';
        for ($i = 0; $i < 40; $i++) {
            $cells .= self::cell('', "value-$i.");
        }
        $pdf = self::convert("<row>$cells</row>");

        self::assertGreaterThan(1, $pdf->getPageCount());
        self::assertSame(40, substr_count(implode('|', DrawnText::readStrings($pdf)), 'value-'));
        foreach (DrawnText::read($pdf) as $page) {
            foreach ($page as $text) {
                self::assertLessThan(545, $text->x);
            }
        }
    }

    public function testSheetsComeFromTheRelationshipsInWorkbookOrder(): void
    {
        $file = OfficeFile::xlsx('', [
            'xl/workbook.xml' => OfficeFile::workbook('<sheet name="Second" sheetId="3" r:id="rId3"/><sheet name="First" sheetId="1" r:id="rId1"/>'),
            'xl/_rels/workbook.xml.rels' => OfficeFile::relationships([
                'rId1' => 'worksheet|worksheets/sheet1.xml',
                'rId3' => 'worksheet|/xl/worksheets/sheet3.xml',
            ]),
            'xl/worksheets/sheet1.xml' => OfficeFile::sheet('<row>' . self::cell('A1', 'ONE') . '</row>'),
            'xl/worksheets/sheet3.xml' => OfficeFile::sheet('<row>' . self::cell('A1', 'THREE') . '</row>'),
        ]);
        $strings = implode('|', DrawnText::readStrings(XlsxToPdfConverter::create()->toPdfDocument($file)));
        self::assertMatchesRegularExpression('/Second.*THREE.*First.*ONE/', $strings);

        $pdf = XlsxToPdfConverter::create()->setSheets([2])->toPdfDocument($file);
        self::assertStringNotContainsString('THREE', implode('|', DrawnText::readStrings($pdf)));

        $this->expectException(\InvalidArgumentException::class);
        XlsxToPdfConverter::create()->setSheets([3])->toPdfDocument($file);
    }

    public function testFarCellNeedsNoMemoryForTheGap(): void
    {
        $memory = memory_get_peak_usage();
        $pdf = self::convert(
            '<row r="1">' . self::cell('A1', 'first') . '</row><row r="1048576">' . self::cell('XFD1048576', 'last') . '</row>',
        );

        self::assertLessThanOrEqual(2, $pdf->getPageCount());
        self::assertMatchesRegularExpression('/first.*last/', implode('|', DrawnText::readStrings($pdf)));
        self::assertLessThan(20_000_000, memory_get_peak_usage() - $memory);
    }

    public function testInvalidReferencesAreRefused(): void
    {
        foreach ([str_repeat('Z', 20) . '1', 'XFE1', 'A1048577', 'A99999999999999999999'] as $reference) {
            try {
                self::convert('<row>' . self::cell($reference, 'x') . '</row>');
                self::fail("Accepted: $reference");
            } catch (ConversionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRichTextAndValueTypes(): void
    {
        $file = OfficeFile::xlsx(
            '<row><c t="inlineStr"><is><r><t>RI</t></r><r><t>CH</t></r></is></c><c t="s"><v>1</v></c>'
            . '<c t="b"><v>1</v></c><c><v>0</v></c><c><f>A1</f><v>0.30000000000000004</v></c><c t="str"><v>formula</v></c></row>',
            ['xl/sharedStrings.xml' => OfficeFile::sharedStrings('<si><t>no</t></si><si><r><t>sha</t></r><r><t>red</t></r><rPh><t>hint</t></rPh></si>')],
        );
        $strings = DrawnText::readStrings(XlsxToPdfConverter::create()->showHeaders(false)->toPdfDocument($file))[0];

        self::assertSame('Sheet|RICH|shared|TRUE|0|0.3|formula', $strings);
    }

    public function testDatesAndPercentages(): void
    {
        $file = OfficeFile::xlsx(
            '<row><c s="1"><v>45292</v></c><c s="2"><v>0.125</v></c><c s="3"><v>45292.5</v></c><c s="0"><v>45292</v></c></row>',
            ['xl/styles.xml' => OfficeFile::xlsxStyles(
                '<numFmts><numFmt numFmtId="164" formatCode="dd/mm/yyyy hh:mm"/></numFmts>'
                . '<cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="10"/><xf numFmtId="164"/></cellXfs>',
            )],
        );
        $strings = DrawnText::readStrings(XlsxToPdfConverter::create()->showHeaders(false)->toPdfDocument($file))[0];

        self::assertSame('Sheet|2024-01-01|12.50%|2024-01-01 12:00|45292', $strings);
    }

    public function testVeryLargeNumbers(): void
    {
        $file = OfficeFile::xlsx(
            '<row><c><v>1e20</v></c><c><v>1.5E+20</v></c><c><v>1E999</v></c><c s="1"><v>1E999</v></c><c s="2"><v>2957500</v></c></row>',
            [
                'xl/styles.xml' => OfficeFile::xlsxStyles('<cellXfs><xf numFmtId="0"/><xf numFmtId="10"/><xf numFmtId="14"/></cellXfs>'),
                'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                    . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr date1904="1"/>'
                    . '<sheets><sheet name="Sheet" sheetId="1" r:id="rId1"/></sheets></workbook>',
            ],
        );
        $strings = DrawnText::readStrings(XlsxToPdfConverter::create()->showHeaders(false)->toPdfDocument($file))[0];

        // With dates from 1904, the last number is after the year 9999.
        self::assertSame('Sheet|1E+20|1.5E+20|1E999|1E999|2957500', $strings);
    }

    public function testHeadersAndGridAreGray(): void
    {
        $pdf = self::convert('<row>' . self::cell('A1', 'v') . '</row>');

        self::assertStringStartsWith('0.5000 0.5000 0.5', DrawnText::find($pdf, 'A')->color);
        self::assertStringStartsWith('0.0000 0.0000 0.0', DrawnText::find($pdf, 'v')->color);
        self::assertStringContainsString('0.7800 0.7800 0.7800 RG', $pdf->getPages()[0]?->getRenderedContent() ?? '');
        self::assertQpdfAccepts($pdf->render());
    }

    private static function cell(string $reference, string $text): string
    {
        $attribute = $reference === '' ? '' : " r=\"$reference\"";

        return "<c$attribute t=\"inlineStr\"><is><t>$text</t></is></c>";
    }

    private static function convert(string $rows): PdfDocument
    {
        return XlsxToPdfConverter::create()->toPdfDocument(OfficeFile::xlsx($rows));
    }
}
