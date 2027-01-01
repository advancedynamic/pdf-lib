<?php

declare(strict_types=1);

namespace PdfLib\Tests\Extraction;

use PdfLib\Document\PdfDocument;
use PdfLib\Exception\ParseException;
use PdfLib\Export\Docx\PdfToDocxConverter;
use PdfLib\Export\Xlsx\PdfToXlsxConverter;
use PdfLib\Extraction\PositionedText;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Extraction\TextLine;
use PdfLib\Extraction\TextTable;
use PdfLib\Page\Page;
use PdfLib\Page\PageSize;
use PdfLib\Security\Encryption\Encryptor;
use PdfLib\Tests\Support\PdfBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextExtractorTest extends TestCase
{
    private const HELVETICA = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

    public function testExtractsTextWrittenByTheLibrary(): void
    {
        $page = new Page(PageSize::a4());
        $page->addText('Price (USD) \\ total', 50, 700, ['fontSize' => 14]);
        $page->addText('Second line', 50, 680);
        $pdf = PdfDocument::create()->addPageObject($page)->render();

        $extractor = TextExtractor::fromString($pdf);

        self::assertSame("Price (USD) \\ total\nSecond line", $extractor->extractText(0));
        $text = $extractor->extractPositionedText(0)[0];
        self::assertEqualsWithDelta(50, $text->x, 0.01);
        self::assertEqualsWithDelta(700, $text->y, 0.01);
        self::assertEqualsWithDelta(14, $text->fontSize, 0.01);
        self::assertSame('Helvetica', $text->fontName);
        // "Price (USD) \ total" in Helvetica is 8057 units wide.
        self::assertEqualsWithDelta(8057 * 0.014, $text->width, 0.05);
    }

    public function testPagesAreZeroBased(): void
    {
        $document = PdfDocument::create();
        foreach (['first', 'second'] as $text) {
            $page = new Page(PageSize::a4());
            $page->addText($text, 50, 700);
            $document->addPageObject($page);
        }
        $extractor = TextExtractor::fromString($document->render());

        self::assertSame(2, $extractor->getPageCount());
        self::assertSame('first', $extractor->extractText(0));
        self::assertSame('second', $extractor->extractText(1));
        self::assertFalse($extractor->hasPage(2));
        $this->expectException(\OutOfRangeException::class);
        $extractor->extractText(2);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function operators(): array
    {
        return [
            'several operators on one line' => ['BT /F1 12 Tf 72 700 Td (A1) Tj 100 0 Td (B1) Tj ET BT /F1 12 Tf 72 680 Td (A2) Tj ET', "A1 B1\nA2"],
            'BT resets the position' => ['/F1 12 Tf BT 72 100 Td (FIRST) Tj ET BT 72 80 Td (SECOND) Tj ET', "FIRST\nSECOND"],
            'hexadecimal string' => ['BT /F1 12 Tf 72 700 Td <486578 61> Tj ET', 'Hexa'],
            'word spaces made with TJ' => ['BT /F1 12 Tf 72 700 Td [(Hel) 20 (lo) -300 (Wor) -20 (ld)] TJ ET', 'Hello World'],
            'line operators' => ["BT /F1 12 Tf 14 TL 72 700 Td (a) Tj T* (b) Tj (c) ' 1 2 (d) \" 0 -20 TD (e) Tj T* (f) Tj ET", "a\nb\nc\nd\ne\nf"],
            'kerned letters' => ['BT /F1 12 Tf 2 Tc 72 700 Td (spaced) Tj ET', 'spaced'],
            'restored font size' => ['q /F1 12 Tf q /F1 1 Tf Q BT 72 700 Td (word) Tj ( two) Tj ET Q', 'word two'],
            'invisible text' => ['BT 3 Tr /F1 12 Tf 72 700 Td (scan) Tj ET', 'scan'],
            'fake bold is drawn twice' => ['BT /F1 12 Tf 72 700 Td (Bold) Tj 0.3 0 Td (Bold) Tj ET', 'Bold'],
            'superscript stays on its line' => ['BT /F1 12 Tf 72 700 Td (x) Tj /F1 7 Tf 5 Ts (2) Tj /F1 12 Tf 0 Ts ( + y) Tj ET', 'x2 + y'],
            'lines are sorted from top to bottom' => ['BT /F1 12 Tf 72 600 Td (low) Tj 0 100 Td (high) Tj ET', "high\nlow"],
            'overlapping texts are not mixed' => ['BT /F1 12 Tf 72 700 Td (ACME Corporation) Tj ET BT /F1 12 Tf 72 700 Td (123 Business Street) Tj ET', 'ACME Corporation 123 Business Street'],
            'inline image' => ["BI /W 2 /H 2 /BPC 8 /CS /G ID (\\() EI BT /F1 12 Tf 72 700 Td (after) Tj ET", 'after'],
            'actual text' => ['BT /F1 12 Tf 72 700 Td (a) Tj /Span << /ActualText <FEFF00660066> >> BDC (x) Tj EMC (b) Tj ET', 'affb'],
            'font from a graphics state' => ['/G1 gs BT 72 700 Td (gs) Tj ET', 'gs'],
            'unbalanced Q' => ['Q Q BT /F1 12 Tf 72 700 Td (ok) Tj ET EMC', 'ok'],
            'huge numbers' => ['BT /F1 12 Tf 1e9999 99999999999999999999999999999999 Td (x) Tj ET BT /F1 12 Tf 9 9 Td (ok) Tj ET', 'ok'],
        ];
    }

    #[DataProvider('operators')]
    public function testInterpretsOperators(string $content, string $expected): void
    {
        self::assertSame($expected, $this->extractor($content)->extractText(0));
    }

    public function testAppliesAllTransformations(): void
    {
        $content = 'q 2 0 0 2 10 20 cm BT /F1 1 Tf 50 Tz 6 0 0 6 20 30 Tm (ab) Tj ET Q';
        $text = $this->extractor($content)->extractPositionedText(0)[0];

        self::assertEqualsWithDelta(50, $text->x, 0.001);
        self::assertEqualsWithDelta(80, $text->y, 0.001);
        self::assertEqualsWithDelta(12, $text->fontSize, 0.001);
        // Both letters are 556 units wide, at half the horizontal scale.
        self::assertEqualsWithDelta(2 * 0.556 * 12 / 2, $text->width, 0.01);
    }

    public function testRotatedTextAndPages(): void
    {
        $content = 'BT /F1 12 Tf 0 1 -1 0 100 50 Tm (one two) Tj ET BT /F1 12 Tf 0 1 -1 0 115 50 Tm (three) Tj ET';
        $upright = $this->extractor($content)->extractLines(0);

        self::assertSame(['one two', 'three'], array_map(static fn(TextLine $line): string => $line->getText(), $upright));
        self::assertSame(90.0, $upright[0]->angle);
        self::assertEqualsWithDelta(100, $upright[0]->x, 0.001);

        // The same text on a page that is turned clockwise reads horizontally.
        $turned = $this->extractor($content, '', '/Rotate 90')->extractLines(0);
        self::assertSame(['one two', 'three'], array_map(static fn(TextLine $line): string => $line->getText(), $turned));
        self::assertSame(0.0, $turned[0]->angle);
        self::assertEqualsWithDelta(50, $turned[0]->x, 0.001);
        self::assertEqualsWithDelta(500, $turned[0]->y, 0.001);
    }

    public function testFontStylesSplitALine(): void
    {
        $fonts = '/F2 << /Type /Font /Subtype /Type1 /BaseFont /ABCDEF+Times-BoldItalic >>';
        $runs = $this->extractor('BT /F1 12 Tf 72 700 Td (plain ) Tj /F2 12 Tf (styled) Tj ET', $fonts)
            ->extractPositionedText(0);

        self::assertSame(['plain', 'styled'], array_map(static fn(PositionedText $run): string => $run->text, $runs));
        self::assertFalse($runs[0]->bold);
        self::assertTrue($runs[1]->bold);
        self::assertTrue($runs[1]->italic);
        self::assertTrue($runs[1]->spaceBefore);
        self::assertSame('Times-BoldItalic', $runs[1]->fontName);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function encodings(): array
    {
        $type1 = '/Type /Font /Subtype /Type1 /BaseFont /Helvetica';

        return [
            'WinAnsi' => ["<< $type1 /Encoding /WinAnsiEncoding >>", '43 61 66 E9 80 93', 'Café€“'],
            'MacRoman' => ["<< $type1 /Encoding /MacRomanEncoding >>", '43 61 66 8E DB D2', 'Café¤“'],
            'Standard' => ["<< $type1 >>", '27 60 AE AF C1', '’‘fifl`'],
            'Differences' => [
                "<< $type1 /Encoding << /BaseEncoding /WinAnsiEncoding /Differences [1 /Euro /f_f_i /uni0416 /u1F600 65 /Agrave /a.sc] >> >>",
                '01 02 03 04 41 42 43',
                "€ffiЖ\u{1F600}ÀaC",
            ],
            'unknown glyph name' => ["<< $type1 /Encoding << /Differences [65 /g123] >> >>", '41 42', "\u{FFFD}B"],
            'Symbol' => ['<< /Type /Font /Subtype /Type1 /BaseFont /Symbol >>', '61 62 A5', 'αβ∞'],
            'ZapfDingbats' => ['<< /Type /Font /Subtype /Type1 /BaseFont /ZapfDingbats >>', '34', '✔'],
            'Type 3' => [
                '<< /Type /Font /Subtype /Type3 /FontBBox [0 0 1 1] /FontMatrix [1 0 0 1 0 0] /FirstChar 97 /LastChar 97 /Widths [1] /CharProcs << >> /Encoding << /Differences [97 /B] >> >>',
                '61 61',
                'BB',
            ],
        ];
    }

    #[DataProvider('encodings')]
    public function testDecodesSimpleFonts(string $font, string $codes, string $expected): void
    {
        $extractor = $this->extractor("BT /F2 12 Tf 72 700 Td <$codes> Tj ET", "/F2 $font");

        self::assertSame($expected, $extractor->extractText(0));
    }

    public function testToUnicodeComesBeforeTheEncoding(): void
    {
        $extractor = $this->extractor('BT /F2 12 Tf 72 700 Td (ABC) Tj ET', '/F2 << /Type /Font /Subtype /TrueType '
            . '/BaseFont /X /Encoding /WinAnsiEncoding /ToUnicode 10 0 R >>', '', [
                10 => PdfBuilder::stream('1 begincodespacerange <00> <FF> endcodespacerange '
                    . '2 beginbfchar <41> <0416> <42> <FB01> endbfchar'),
            ]);

        self::assertSame('ЖfiC', $extractor->extractText(0));
    }

    public function testDamagedToUnicodeMapFallsBackToTheEncoding(): void
    {
        $extractor = $this->extractor('BT /F2 12 Tf 72 700 Td (ABC) Tj ET', '/F2 << /Type /Font /Subtype /Type1 '
            . '/BaseFont /Helvetica /ToUnicode 10 0 R >>', '', [
                10 => PdfBuilder::stream('not compressed', '/Filter /FlateDecode'),
            ]);

        self::assertSame('ABC', $extractor->extractText(0));
    }

    public function testCompositeFontWithIdentityEncoding(): void
    {
        $font = '/F2 << /Type /Font /Subtype /Type0 /BaseFont /ABCDEF+Noto /Encoding /Identity-H '
            . '/DescendantFonts [<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Noto /DW 500 '
            . '/W [1 [250 750] 5 6 1000] >>] /ToUnicode 10 0 R >>';
        $map = PdfBuilder::stream('1 begincodespacerange <0000> <FFFF> endcodespacerange '
            . '1 beginbfrange <0001> <0006> <3042> endbfrange');
        $text = $this->extractor('BT /F2 10 Tf 72 700 Td <00010002000500090003> Tj ET', $font, '', [10 => $map])
            ->extractPositionedText(0)[0];

        // Code 9 has no text, but its width counts.
        self::assertSame("\u{3042}\u{3043}\u{3046}\u{FFFD}\u{3044}", $text->text);
        self::assertEqualsWithDelta(2.5 + 7.5 + 10 + 5 + 5, $text->width, 0.001);
        self::assertSame('Noto', $text->fontName);
    }

    public function testVerticalWriting(): void
    {
        $font = '/F2 << /Type /Font /Subtype /Type0 /BaseFont /K /Encoding /UniJIS-UTF16-V /DescendantFonts [<< '
            . '/Type /Font /Subtype /CIDFontType0 /BaseFont /K >>] >>';
        $content = 'BT /F2 10 Tf 200 700 Td <304230443046> Tj -20 0 Td <30483 04A> Tj ET';

        self::assertSame("あいう\nえお", $this->extractor($content, $font)->extractText(0));
    }

    public function testUnsupportedCharacterMapIsReported(): void
    {
        $font = '/F2 << /Type /Font /Subtype /Type0 /BaseFont /K /Encoding /GBK-EUC-H /DescendantFonts [<< '
            . '/Type /Font /Subtype /CIDFontType0 /BaseFont /K >>] >>';

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('GBK-EUC-H');
        $this->extractor('BT /F2 10 Tf (abcd) Tj ET', $font)->extractText(0);
    }

    public function testCharacterCollectionWithoutUnicodeMapIsReported(): void
    {
        $font = static fn(string $ordering, string $more = ''): string => '/F2 << /Type /Font /Subtype /Type0 '
            . "/BaseFont /K /Encoding /Identity-H $more /DescendantFonts [<< /Type /Font /Subtype /CIDFontType0 "
            . "/BaseFont /K /CIDSystemInfo << /Registry (Adobe) /Ordering ($ordering) /Supplement 2 >> >>] >>";
        $content = 'BT /F2 10 Tf 72 700 Td <0342> Tj ET';
        $map = [10 => PdfBuilder::stream('1 begincodespacerange <0000> <FFFF> endcodespacerange '
            . '1 beginbfchar <0342> <3042> endbfchar')];

        self::assertSame(
            'あ',
            $this->extractor($content, $font('Japan1', '/ToUnicode 10 0 R'), '', $map)->extractText(0),
        );
        // Nothing is known about these codes, so that they are marked as unknown.
        self::assertSame("\u{FFFD}", $this->extractor($content, $font('Identity'))->extractText(0));

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Adobe-Japan1');
        $this->extractor($content, $font('Japan1'))->extractText(0);
    }

    public function testFormXObjects(): void
    {
        $extractor = $this->extractor(
            'BT /F1 12 Tf 72 700 Td (page) Tj /X1 Do ( goes on) Tj ET',
            '',
            '',
            [
                // Without resources the form uses those of the page.
                20 => PdfBuilder::stream(
                    'BT /F1 10 Tf 0 0 Td (outer) Tj ET /X2 Do',
                    '/Type /XObject /Subtype /Form /BBox [0 0 99 99] /Matrix [2 0 0 2 72 600]',
                ),
                21 => PdfBuilder::stream(
                    'BT /F9 10 Tf 0 -20 Td (A) Tj ET',
                    '/Type /XObject /Subtype /Form /BBox [0 0 99 99] /Resources << /Font << /F9 '
                    . '<< /Type /Font /Subtype /Type1 /BaseFont /Symbol >> >> >>',
                ),
            ],
            '/XObject << /X1 20 0 R /X2 21 0 R >>',
        );

        self::assertSame("page goes on\nouter\nΑ", $extractor->extractText(0));
        $runs = $extractor->extractPositionedText(0);
        self::assertEqualsWithDelta(20, $runs[1]->fontSize, 0.001);
        self::assertEqualsWithDelta(560, $runs[2]->y, 0.001);
    }

    public function testFormThatDrawsItself(): void
    {
        $form = '/Type /XObject /Subtype /Form /BBox [0 0 9 9]';
        $extractor = $this->extractor('/X1 Do', '', '', [
            20 => PdfBuilder::stream('BT /F1 9 Tf 9 90 Td (a) Tj ET /X2 Do', $form),
            21 => PdfBuilder::stream('BT /F1 9 Tf 9 50 Td (b) Tj ET /X1 Do /X2 Do', $form),
        ], '/XObject << /X1 20 0 R /X2 21 0 R >>');

        self::assertSame("a\nb", $extractor->extractText(0));
    }

    public function testFormsThatMultiplyAreStopped(): void
    {
        $objects = [];
        $names = '';
        for ($i = 0; $i < 15; $i++) {
            $number = 20 + $i;
            $names .= "/X$i $number 0 R ";
            $objects[$number] = PdfBuilder::stream(
                str_repeat('/X' . ($i + 1) . ' Do ', 200),
                '/Type /XObject /Subtype /Form /BBox [0 0 9 9]',
            );
        }

        $this->expectException(ParseException::class);
        $this->extractor('/X0 Do', '', '', $objects, "/XObject << $names >>")->extractText(0);
    }

    public function testInheritedResourcesAndContentArray(): void
    {
        $pdf = PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 600 800] /Resources 6 0 R >>',
            3 => '<< /Type /Page /Parent 2 0 R /Contents [4 0 R 5 0 R] >>',
            4 => PdfBuilder::stream('BT /F1 12 Tf 72 700'),
            5 => PdfBuilder::stream('Td (split content) Tj ET'),
            6 => '<< /Font 7 0 R >>',
            7 => '<< /F1 8 0 R >>',
            8 => '<< /Type /Font /Subtype /Type1 /BaseFont /Symbol >>',
        ]);

        self::assertSame('σπλιτ χοντεντ', TextExtractor::fromString($pdf)->extractText(0));
    }

    public function testArticleColumnsAreReadOneAfterTheOther(): void
    {
        $content = 'BT /F1 16 Tf 50 750 Td (A title that reaches over both of the columns on this page) Tj ET ';
        $expected = ['A title that reaches over both of the columns on this page'];
        foreach ([50 => 'left', 320 => 'right'] as $x => $side) {
            for ($i = 0; $i < 8; $i++) {
                $text = "Line $i of the $side column of the article";
                $expected[] = $text;
            }
        }
        for ($i = 0; $i < 8; $i++) {
            $y = 700 - 14 * $i;
            $content .= "BT /F1 11 Tf 50 $y Td (Line $i of the left column of the article) Tj ET ";
            $content .= "BT /F1 11 Tf 320 $y Td (Line $i of the right column of the article) Tj ET ";
        }

        self::assertSame(implode("\n", $expected), $this->extractor($content)->extractText(0));
    }

    public function testFindsTables(): void
    {
        // Left, right and center aligned columns. "Qty" does not overlap "2".
        $rows = [
            [[50, 'Item'], [200, 'Qty'], [300, 'Price'], [400, 'Note']],
            [[50, 'Widget with a long name'], [222, '2'], [305, '10.50']],
            [[50, 'Gadget'], [208, '100'], [290, '1,250.00'], [405, 'ok']],
            [[50, 'Total of all items above'], [284, '12,500.00']],
        ];
        $content = 'BT /F1 11 Tf 50 750 Td (A paragraph before the table that is quite long and has no gaps) Tj ET ';
        foreach ($rows as $i => $row) {
            foreach ($row as [$x, $text]) {
                $content .= "BT /F1 11 Tf $x " . (700 - 20 * $i) . " Td ($text) Tj ET ";
            }
        }
        $content .= 'BT /F1 11 Tf 50 600 Td (After) Tj ET';

        $blocks = $this->extractor($content)->extractBlocks(0);

        self::assertCount(3, $blocks);
        self::assertInstanceOf(TextLine::class, $blocks[0]);
        self::assertInstanceOf(TextTable::class, $blocks[1]);
        self::assertSame([
            ['Item', 'Qty', 'Price', 'Note'],
            ['Widget with a long name', '2', '10.50', ''],
            ['Gadget', '100', '1,250.00', 'ok'],
            ['Total of all items above', '', '12,500.00', ''],
        ], $blocks[1]->toArray());
        self::assertSame('ok', $blocks[1]->getCellText(2, 3));
        self::assertInstanceOf(TextLine::class, $blocks[2]);
        self::assertSame('After', $blocks[2]->getText());
    }

    public function testTablesWithDifferentColumnsAreSeparated(): void
    {
        $content = '';
        $y = 700;
        foreach ([[50, 200], [50, 200], [50, 90, 200, 240], [50, 90, 200, 240]] as $columns) {
            foreach ($columns as $x) {
                $content .= "BT /F1 11 Tf $x $y Td (Cell " . (count($columns) === 2 ? 'wide' : 'x') . ') Tj ET ';
            }
            $y -= 15;
        }

        $blocks = $this->extractor($content)->extractBlocks(0);

        self::assertSame([2, 4], array_map(
            static fn(TextLine|TextTable $block): int => $block instanceof TextTable ? $block->getColumnCount() : 0,
            $blocks,
        ));
    }

    public function testVeryLongTablesAreDivided(): void
    {
        // Comparing every row with all rows before it would take minutes.
        $content = 'BT /F1 12 Tf 50 700 Td ' . str_repeat('(a) Tj 200 0 Td (b) Tj -200 -15 Td ', 2500) . 'ET';

        self::assertSame([2000, 500], array_map(
            static fn(TextLine|TextTable $block): int => $block instanceof TextTable ? $block->getRowCount() : 0,
            $this->extractor($content)->extractBlocks(0),
        ));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function oversizedPages(): array
    {
        return [
            'text' => ['(' . str_repeat('a', 1_000_001) . ') Tj', 'too large'],
            'words' => ['(' . str_repeat('a ', 100_002) . ') Tj', 'too many words'],
        ];
    }

    #[DataProvider('oversizedPages')]
    public function testOversizedPagesAreRefused(string $operators, string $message): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);
        $this->extractor("BT /F1 12 Tf $operators ET")->extractText(0);
    }

    public function testEncryptedDocumentNeedsItsPassword(): void
    {
        $page = new Page(PageSize::a4());
        $page->addText('Secret text', 50, 700);
        $pdf = (new Encryptor())
            ->loadContent(PdfDocument::create()->addPageObject($page)->render())
            ->setUserPassword('open')
            ->setEncryptionMode(Encryptor::AES_128)
            ->encryptToString();

        self::assertSame('Secret text', TextExtractor::fromString($pdf, 'open')->extractText(0));
        $docx = PdfToDocxConverter::create()->setPassword('open')->convertContent($pdf);
        self::assertStringStartsWith('PK', $docx);
        $xlsx = PdfToXlsxConverter::create()->setPassword('open')->convertContent($pdf);
        self::assertStringStartsWith('PK', $xlsx);

        $this->expectException(ParseException::class);
        TextExtractor::fromString($pdf);
    }

    public function testEmptyPage(): void
    {
        $extractor = TextExtractor::fromString(PdfBuilder::withTable(PdfBuilder::onePage()));

        self::assertSame('', $extractor->extractText(0));
        self::assertSame([], $extractor->extractPositionedText(0));
        self::assertSame([], $extractor->extractBlocks(0));
    }

    /**
     * @param array<int, string> $objects
     */
    private function extractor(
        string $content,
        string $fonts = '',
        string $page = '',
        array $objects = [],
        string $resources = '',
    ): TextExtractor {
        return TextExtractor::fromString(PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] $page /Contents 4 0 R /Resources << "
                . '/Font << /F1 5 0 R ' . $fonts . ' >> /ExtGState << /G1 << /Font [5 0 R 12] >> >> '
                . "$resources >> >>",
            4 => PdfBuilder::stream($content),
            5 => self::HELVETICA,
        ] + $objects));
    }
}
