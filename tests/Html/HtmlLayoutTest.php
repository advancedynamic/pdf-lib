<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Extraction\TextExtractor;
use PdfLib\Html\ConversionException;
use PdfLib\Html\HtmlConverter;
use PdfLib\Html\HtmlElement;
use PdfLib\Html\HtmlParser;
use PdfLib\Html\LayoutElement;
use PdfLib\Html\LayoutEngine;
use PdfLib\Page\PageSize;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlLayoutTest extends TestCase
{
    use QpdfAssertions;

    public function testAdjacentDivsAreBelowEachOther(): void
    {
        $pdf = self::convert('<div>AAA</div><div>BBB</div>');

        self::assertGreaterThan(10, DrawnText::find($pdf, 'AAA')->y - DrawnText::find($pdf, 'BBB')->y);
    }

    public function testLongParagraphIsDrawnOnceAndWrapped(): void
    {
        $text = trim(str_repeat('lorem ipsum dolor ', 40));
        $lines = DrawnText::read(self::convert("<p>$text</p>"))[0];

        self::assertGreaterThan(3, count($lines));
        self::assertSame($text, implode(' ', array_map(static fn(DrawnText $line): string => $line->text, $lines)));
        self::assertCount(count($lines), array_unique(array_map(static fn(DrawnText $line): float => $line->y, $lines)));
    }

    public function testSpacesBetweenInlineElementsAreKept(): void
    {
        $pdf = self::convert("<p>Hello <b>bold</b> <i>italic</i>\n  world<b>!</b></p>");

        self::assertSame('Hello |bold|italic| world|!', str_replace('| |', '|', DrawnText::readStrings($pdf)[0]));
        self::assertGreaterThan(DrawnText::find($pdf, 'bold')->x + 26, DrawnText::find($pdf, 'italic')->x);
    }

    public function testStylesOfInlineElementsAndHeadings(): void
    {
        $pdf = self::convert('<h1>Title</h1><p>plain <strong>strong</strong> <em>em <b>both</b></em> <code>code</code></p>');

        $title = DrawnText::find($pdf, 'Title');
        self::assertSame(['Helvetica-Bold', 24.0], [$title->font, $title->size]);
        self::assertSame('Helvetica', DrawnText::find($pdf, 'plain')->font);
        self::assertSame('Helvetica-Bold', DrawnText::find($pdf, 'strong')->font);
        self::assertSame('Helvetica-Oblique', DrawnText::find($pdf, 'em')->font);
        self::assertSame('Helvetica-BoldOblique', DrawnText::find($pdf, 'both')->font);
        self::assertSame('Courier', DrawnText::find($pdf, 'code')->font);
    }

    public function testLinksHaveTheirOwnStyleUnlessDisabled(): void
    {
        $html = '<p><a href="https://example.com">link</a></p>';

        self::assertStringStartsWith('0.0000 0.0000 1.0', DrawnText::find(self::convert($html), 'link')->color);
        self::assertStringStartsWith(
            '0.0000 0.0000 0.0',
            DrawnText::find(HtmlConverter::create()->enableLinks(false)->convert($html), 'link')->color,
        );
    }

    public function testLinksCanBeClicked(): void
    {
        $html = '<p><a href="https://example.com/a b?c=é">one</a> <a href="page.html">two</a>'
            . ' <a href="javascript:alert(1)">three</a> <a href="#top">four</a> <a href="file:///etc/passwd">five</a></p>';
        $uris = static function (HtmlConverter $converter) use ($html): array {
            $pdf = $converter->convert($html)->render();
            self::assertQpdfAccepts($pdf);
            $parser = PdfParser::parseString($pdf);
            $annotations = $parser->getPage(0)?->get('Annots');
            $uris = [];
            foreach ($annotations instanceof PdfArray ? $annotations->getValue() : [] as $reference) {
                $link = $reference instanceof PdfReference ? $parser->resolveReference($reference) : null;
                $action = $link instanceof PdfDictionary ? $link->get('A') : null;
                $uris[] = $action instanceof PdfDictionary ? $action->get('URI')?->getValue() : null;
            }

            return $uris;
        };

        self::assertSame(['https://example.com/a%20b?c=%C3%A9'], $uris(HtmlConverter::create()));
        self::assertSame(
            ['https://example.com/a%20b?c=%C3%A9', 'https://example.org/x/page.html'],
            $uris(HtmlConverter::create()->setBaseUrl('https://example.org/x/')),
        );
        self::assertSame([], $uris(HtmlConverter::create()->enableLinks(false)));
    }

    public function testStylesAreInheritedAndCascade(): void
    {
        $pdf = self::convert(
            '<style>body{font-size:20pt} .a b{color:#f00} #x{color:lime !important} p{color:blue}'
            . ' @media screen{p{color:black}}</style>'
            . '<body><div class="a"><p>blue <b>red</b></p><p id="x" style="color:black">lime</p></div></body>',
        );

        self::assertSame(20.0, DrawnText::find($pdf, 'blue')->size);
        self::assertStringStartsWith('0.0000 0.0000 1.0', DrawnText::find($pdf, 'blue')->color);
        self::assertStringStartsWith('1.0000 0.0000 0.0', DrawnText::find($pdf, 'red')->color);
        self::assertStringStartsWith('0.0000 1.0000 0.0', DrawnText::find($pdf, 'lime')->color);
    }

    public function testBackgroundsAndBordersUseTheirColors(): void
    {
        $content = self::convert('<table border="1"><tr><th bgcolor="#eeeeee">H</th></tr></table><pre>code</pre>')->getPages()[0]?->getRenderedContent() ?? '';

        self::assertMatchesRegularExpression('/0\.9333 0\.9333 0\.9333 rg\n[\d. ]+ re\nf/', $content);
        self::assertMatchesRegularExpression('/0\.9608 0\.9608 0\.9608 rg\n[\d. ]+ re\nf/', $content);
        self::assertMatchesRegularExpression('/0\.0000 0\.0000 0\.0000 RG\n[\d. ]+ re\nS/', $content);
    }

    /**
     * @param list<string> $expected Colors of the lines
     */
    #[DataProvider('provideTableBorders')]
    public function testTablesHaveOnlyTheBordersTheyAskFor(string $html, int $lines, array $expected = []): void
    {
        $content = self::convert($html)->getPages()[0]?->getRenderedContent() ?? '';

        self::assertSame($lines, preg_match_all('/^(?:[\d.]+ ){4}re\nS$|^[\d. ]+ l\nS$/m', $content), $content);
        self::assertDoesNotMatchRegularExpression('/ re\nf/', $content);
        foreach ($expected as $color) {
            self::assertStringContainsString("$color RG", $content);
        }
    }

    /**
     * @return array<string, array{0: string, 1: int, 2?: list<string>}>
     */
    public static function provideTableBorders(): array
    {
        $rows = '<tr><th>A</th><td>B</td></tr>';

        return [
            'none' => ["<table>$rows</table>", 0],
            'attribute 0' => ["<table border=\"0\">$rows</table>", 0],
            'attribute' => ["<table border=\"2\">$rows</table>", 3, ['0.0000 0.0000 0.0000']],
            'attribute without value' => ["<table border>$rows</table>", 3],
            'style of the cells' => ["<style>td { border: 1px solid #f00 }</style><table>$rows</table>", 1, ['1.0000 0.0000 0.0000']],
            'style turns the attribute off' => ["<style>th, td { border: none }</style><table border=\"1\">$rows</table>", 1],
            'table without borders in one with borders' => ["<table border=\"1\"><tr><td><table>$rows</table></td></tr></table>", 2],
        ];
    }

    public function testTableIsAsWideAsItsContent(): void
    {
        $x = static fn(string $table): float => DrawnText::find(self::convert($table), 'B')->x;
        $start = DrawnText::find(self::convert('<p>A</p>'), 'A')->x;
        $row = '<tr><td>A</td><td>B</td></tr>';

        self::assertLessThan($start + 20, $x("<table>$row</table>"));
        self::assertEqualsWithDelta($start + 495 / 2, $x("<table width=\"100%\">$row</table>"), 3);
        self::assertEqualsWithDelta($start + 100, $x("<table style=\"width: 200pt\">$row</table>"), 3);
        self::assertEqualsWithDelta($start + 100, $x('<table><tr><td width="100pt">A</td><td>B</td></tr></table>'), 4);
        // One half has to be as wide as the other.
        $long = str_repeat('m', 20);
        self::assertGreaterThan(150, $x("<table><tr><td style=\"width: 50%\">A</td><td>B</td></tr><tr><td>A</td><td>$long</td></tr></table>") - $start);
        // Inside another table as well
        self::assertLessThan($start + 30, $x("<table><tr><td><table><tr><td>A</td></tr></table></td><td>B</td></tr></table>"));
        self::assertGreaterThan($start + 100, $x('<table><tr><td><div style="width: 100pt">A</div></td><td>B</td></tr></table>'));
    }

    /**
     * @param array{float, float, float, float} $expected Left and upper edge of the first cell, and the distances to the next ones
     */
    #[DataProvider('provideTableSpacing')]
    public function testSpaceBetweenCells(string $attributes, array $expected): void
    {
        $row = '<tr><td bgcolor="#ff0000" width="100pt">A</td><td bgcolor="#ff0000" width="100pt">B</td></tr>';
        $content = self::convert("<table $attributes>$row$row</table>")->getPages()[0]?->getRenderedContent() ?? '';

        self::assertSame(4, preg_match_all('/^1\.0000 0\.0000 0\.0000 rg\n([\d.]+) ([\d.]+) ([\d.]+) ([\d.]+) re\nf/m', $content, $match));
        [$x, $y, $width, $height] = [1, 2, 3, 4];
        self::assertEqualsWithDelta($expected[0], (float) $match[$x][0] - 50, 0.01);
        self::assertEqualsWithDelta($expected[1], 792 - (float) $match[$y][0] - (float) $match[$height][0], 0.01);
        self::assertEqualsWithDelta($expected[2], (float) $match[$x][1] - (float) $match[$x][0] - (float) $match[$width][0], 0.01);
        self::assertEqualsWithDelta($expected[3], (float) $match[$y][0] - (float) $match[$y][2] - (float) $match[$height][2], 0.01);
    }

    /**
     * @return array<string, array{string, array{float, float, float, float}}>
     */
    public static function provideTableSpacing(): array
    {
        return [
            'default' => ['', [1.5, 1.5, 1.5, 1.5]],
            'cellspacing 0' => ['cellspacing="0"', [0.0, 0.0, 0.0, 0.0]],
            'cellspacing' => ['cellspacing="8"', [6.0, 6.0, 6.0, 6.0]],
            'style wins over the attribute' => ['cellspacing="8" style="border-spacing: 4pt"', [4.0, 4.0, 4.0, 4.0]],
            'two values' => ['style="border-spacing: 4pt 10pt"', [4.0, 10.0, 4.0, 10.0]],
            'collapsed' => ['cellspacing="8" style="border-collapse: collapse"', [0.0, 0.0, 0.0, 0.0]],
            'frame and padding' => ['cellspacing="0" style="border: 2pt solid #00f; padding: 3pt"', [5.0, 5.0, 0.0, 0.0]],
            'unusable value' => ['style="border-spacing: wide"', [0.0, 0.0, 0.0, 0.0]],
        ];
    }

    public function testSeparateBordersAreInsideOfTheirBoxes(): void
    {
        $content = self::convert(
            '<table width="200pt" cellspacing="0" style="border: 4pt solid #00f"><tr><td style="border: 2pt solid #f00">A</td></tr></table>',
        )->getPages()[0]?->getRenderedContent() ?? '';

        preg_match('/0\.0000 0\.0000 1\.0000 RG\n([\d.]+) [\d.]+ ([\d.]+) [\d.]+ re/', $content, $frame);
        preg_match('/1\.0000 0\.0000 0\.0000 RG\n([\d.]+) [\d.]+ ([\d.]+) [\d.]+ re/', $content, $cell);
        self::assertSame(['52.0000', '196.0000'], array_slice($frame, 1), $content);
        self::assertSame(['55.0000', '190.0000'], array_slice($cell, 1), $content);
    }

    public function testNeighboringCellsAreReadAsSeparateWords(): void
    {
        $pdf = self::convert('<table><tr><td>Name</td><td>Test</td></tr></table>')->render();

        self::assertMatchesRegularExpression('/^Name\s+Test$/', trim(TextExtractor::fromString($pdf)->extractText(0)));
    }

    public function testCellOverSeveralColumnsIncludesTheSpaceBetweenThem(): void
    {
        $x = static fn(string $cell): float => DrawnText::find(
            self::convert("<table cellspacing=\"40\"><tr><td>a</td><td>B</td></tr><tr>$cell</tr></table>"),
            'B',
        )->x;

        // The text fits into the space, so no column becomes wider.
        self::assertSame($x('<td>a</td><td>a</td>'), $x('<td colspan="2">wide</td>'));
    }

    public function testTooMuchSpaceDoesNotPushCellsOffThePage(): void
    {
        $cells = '';
        for ($i = 0; $i < 30; $i++) {
            $cells .= "<td>c$i</td>";
        }
        foreach (DrawnText::read(self::convert("<table cellspacing=\"100\"><tr>$cells</tr></table>"))[0] as $text) {
            self::assertLessThan(545, $text->x);
        }
    }

    public function testSpaceAfterATableDoesNotAddAPage(): void
    {
        // The page has room for 742 points.
        foreach (['', 'style="border: 1px solid #000"'] as $attributes) {
            for ($height = 735; $height <= 743; $height += 0.5) {
                $pages = self::convert("<p style=\"margin: 0\"></p><table $attributes><tr style=\"height: {$height}pt\"><td>x</td></tr></table>")->getPages();
                self::assertCount(1, $pages, "$height $attributes");
            }
        }
    }

    public function testDisplayTablePlacesCellsNextToEachOther(): void
    {
        $cell = static fn(string $text): string => "<div style=\"display: table-cell; width: 25%\">$text</div>";
        $pdf = self::convert('<div style="display: table; width: 100%"> ' . $cell('A') . "\n" . $cell('B') . $cell('C') . $cell('D') . '</div><p>after</p>');
        $a = DrawnText::find($pdf, 'A');

        foreach (['B', 'C', 'D'] as $index => $text) {
            self::assertEqualsWithDelta($a->x + ($index + 1) * 495 / 4, DrawnText::find($pdf, $text)->x, 0.01);
            self::assertSame($a->y, DrawnText::find($pdf, $text)->y);
        }
        self::assertLessThan($a->y - 10, DrawnText::find($pdf, 'after')->y);
    }

    /**
     * @param string $expected Texts by line, for "a b|c d"
     */
    #[DataProvider('provideStyledTables')]
    public function testMissingPartsOfAStyledTableAreAdded(string $html, string $expected): void
    {
        $lines = [];
        foreach (DrawnText::read(self::convert("<style>.t { display: table } .r { display: table-row } .c { display: table-cell }</style>$html"))[0] as $text) {
            $lines[(string) round($text->y, 1)][] = $text->text;
        }

        self::assertSame($expected, implode('|', array_map(static fn(array $texts): string => implode(' ', $texts), $lines)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideStyledTables(): array
    {
        $row = '<div class="r"><div class="c">a</div><div class="c">b</div></div>';

        return [
            'rows' => ["<div class=\"t\">$row$row</div>", 'a b|a b'],
            'cells without row' => ['<div class="t"><div class="c">a</div><div class="c">b</div></div>', 'a b'],
            'cells without table' => ['<div><div class="c">a</div> <div class="c">b</div></div><p>c</p>', 'a b|c'],
            'rows without table' => ["$row$row", 'a b|a b'],
            'content without cell' => ['<div class="t"><div class="c">a</div><p>x</p></div>', 'a x'],
            'text without cell' => ['<div class="t">a</div>', 'a'],
            'header comes first' => ["<div class=\"t\">$row<div style=\"display: table-header-group\"><div class=\"r\"><div class=\"c\">h</div></div></div></div>", 'h|a b'],
            'hidden parts' => ['<table><tr style="display: none"><td>x</td></tr><tr><td style="display: none">x</td><td>a</td></tr></table>', 'a'],
        ];
    }

    public function testInlineBlocksHaveTheirWidth(): void
    {
        $label = static fn(string $text): string => "<span style=\"display: inline-block; width: 100pt\">$text</span>";
        $pdf = self::convert('<div>' . $label('Date') . 'today</div><div>' . $label('Received from') . 'nobody</div>');
        $date = DrawnText::find($pdf, 'Date');

        foreach (['today', 'nobody'] as $text) {
            self::assertEqualsWithDelta($date->x + 100, DrawnText::find($pdf, $text)->x, 0.01);
        }
        self::assertSame($date->y, DrawnText::find($pdf, 'today')->y);
    }

    public function testPaddingOfAnInlineBlockIsOutsideOfItsWidth(): void
    {
        $x = static fn(string $style): float => DrawnText::find(
            self::convert("<p><span style=\"display: inline-block; width: 100pt; $style\">a</span>B</p>"),
            'B',
        )->x - 50;

        self::assertEqualsWithDelta(124, $x('padding: 10pt; border: 2pt solid #000'), 0.01);
        self::assertEqualsWithDelta(100, $x('padding: 10pt; border: 2pt solid #000; box-sizing: border-box'), 0.01);
        self::assertEqualsWithDelta(108, $x('margin: 0 4pt'), 0.01);
    }

    public function testInlineBlocksGoToTheNextLineIfTheyDoNotFit(): void
    {
        $block = static fn(string $text, int $width): string => "<div style=\"display: inline-block; width: $width%\">$text</div>";
        $wide = self::convert($block('A', 60) . $block('B', 60));
        $narrow = self::convert($block('A', 50) . $block('B', 50));

        self::assertSame(DrawnText::find($wide, 'A')->x, DrawnText::find($wide, 'B')->x);
        self::assertLessThan(DrawnText::find($wide, 'A')->y, DrawnText::find($wide, 'B')->y);
        self::assertSame(DrawnText::find($narrow, 'A')->y, DrawnText::find($narrow, 'B')->y);
    }

    public function testVerticalAlignmentOfInlineBlocks(): void
    {
        $y = static function (string $align): array {
            $pdf = self::convert("<div><span style=\"display: inline-block; vertical-align: $align\">1<br>2<br>3</span>text</div>");

            return [DrawnText::find($pdf, 'text')->y, DrawnText::find($pdf, '1')->y, DrawnText::find($pdf, '2')->y, DrawnText::find($pdf, '3')->y];
        };

        [$text, , , $third] = $y('baseline');
        self::assertEqualsWithDelta($third, $text, 0.01);
        [$text, $first] = $y('top');
        self::assertEqualsWithDelta($first, $text, 0.01);
        [$text, , $second] = $y('middle');
        self::assertEqualsWithDelta($second, $text, 2);
        [$text, , , $third] = $y('bottom');
        self::assertGreaterThanOrEqual($third - 0.01, $text);
    }

    public function testInlineBlockHigherThanAPageContinuesOnTheNext(): void
    {
        $pdf = self::convert('<p>before</p><div style="display: inline-block; border: 1px solid #000">' . str_repeat('<p>line</p>', 120) . '</div><p>after</p>');
        $texts = array_merge(...DrawnText::read($pdf));

        self::assertGreaterThan(2, count($pdf->getPages()));
        self::assertCount(120, array_filter($texts, static fn(DrawnText $text): bool => $text->text === 'line'));
        self::assertSame('after', end($texts)->text ?? null);
        self::assertAllOnPage($pdf);
    }

    public function testInlineBlockStaysOnOnePageIfItFits(): void
    {
        $box = '<div style="display: inline-block">' . str_repeat('<p>x</p>', 5) . '</div>';
        $pages = DrawnText::read(self::convert(str_repeat("<div>$box</div>", 30)));

        foreach ($pages as $page) {
            self::assertSame(0, count($page) % 5);
        }
    }

    public function testNestedInlineBlocksAreFast(): void
    {
        $html = 'text';
        for ($i = 0; $i < 60; $i++) {
            $html = "<div style=\"display: inline-block; padding: 1px\">$html</div>";
        }

        self::assertSame(['text'], DrawnText::readStrings(self::convert($html)));
    }

    public function testHeightOfATableCell(): void
    {
        $y = static fn(string $attribute): float => DrawnText::find(self::convert("<table><tr><td $attribute>x</td></tr></table><p>after</p>"), 'after')->y;

        self::assertEqualsWithDelta($y('style="height: 50pt"') - 50, $y('style="height: 100pt"'), 0.01);
        self::assertEqualsWithDelta($y('style="height: 75pt"'), $y('height="100"'), 0.01);
    }

    public function testLinesOfANarrowTableAreNotBroken(): void
    {
        foreach (['Jumlah yang harus dibayar', 'Rp 1.000.000,00', 'W. A. V. To'] as $text) {
            $pdf = self::convert("<table><tr><td>$text</td><td>$text</td></tr></table>");
            self::assertCount(1, array_unique(array_column(DrawnText::read($pdf)[0], 'y')), $text);
        }
        $long = trim(str_repeat('lorem ipsum ', 30));
        self::assertGreaterThan(1, count(DrawnText::read(self::convert("<table><tr><td>$long</td></tr></table>"))[0]));
    }

    public function testTableIsPlacedInTheMiddle(): void
    {
        $row = '<tr><td>A</td></tr>';
        $left = DrawnText::find(self::convert("<table>$row</table>"), 'A')->x;
        foreach (['align="center"', 'style="margin: 0 auto"'] as $attribute) {
            self::assertEqualsWithDelta($left + 243, DrawnText::find(self::convert("<table $attribute>$row</table>"), 'A')->x, 4);
        }
        self::assertEqualsWithDelta($left + 486, DrawnText::find(self::convert("<table align=\"right\">$row</table>"), 'A')->x, 4);
    }

    public function testCellsAreCenteredVerticallyUnlessTheRowSaysOtherwise(): void
    {
        $y = static fn(string $row, string $cell = ''): float => DrawnText::find(
            self::convert("<table><tr $row><td>1<br>2<br>3</td><td $cell>B</td></tr></table>"),
            'B',
        )->y;
        $middle = $y('');

        self::assertGreaterThan($middle + 10, $y('valign="top"'));
        self::assertLessThan($middle - 10, $y('style="vertical-align: bottom"'));
        self::assertSame($middle, $y('valign="top"', 'valign="middle"'));
    }

    public function testListNumbersContinueAfterNestedList(): void
    {
        $pdf = self::convert('<ol><li>one</li><li>two<ol><li>n1</li></ol></li><li>three</li></ol>');

        self::assertSame('1.|one|2.|two|1.|n1|3.|three', DrawnText::readStrings($pdf)[0]);
        self::assertLessThan(DrawnText::find($pdf, 'two')->y, DrawnText::find($pdf, 'n1')->y);
    }

    public function testListNumberingAttributes(): void
    {
        $pdf = self::convert('<ol start="3" type="a"><li>x</li><li value="27">y</li><li>z</li></ol>');

        self::assertSame('c.|x|aa.|y|ab.|z', DrawnText::readStrings($pdf)[0]);
    }

    public function testCellTextWrapsInsideItsColumn(): void
    {
        $pdf = self::convert('<table><tr><td>' . str_repeat('word ', 60) . '</td><td>next</td></tr></table>');
        $next = DrawnText::find($pdf, 'next');

        foreach (DrawnText::read($pdf)[0] as $text) {
            if (str_contains($text->text, 'word')) {
                self::assertLessThan($next->x, $text->x + strlen($text->text) * 5);
            }
        }
        self::assertSame(60, substr_count(DrawnText::readStrings($pdf)[0], 'word'));
    }

    public function testRowspanMovesTheNextRow(): void
    {
        $pdf = self::convert('<table><tr><td rowspan="2">a</td><td>b</td></tr><tr><td>c</td></tr></table>');

        self::assertSame(DrawnText::find($pdf, 'b')->x, DrawnText::find($pdf, 'c')->x);
        self::assertLessThan(DrawnText::find($pdf, 'b')->x, DrawnText::find($pdf, 'a')->x);
    }

    #[DataProvider('provideColspans')]
    public function testUnusualColspans(string $colspan): void
    {
        $pdf = self::convert("<table><tr><td colspan=\"$colspan\">a</td><td>b</td></tr></table>");

        self::assertSame('a|b', DrawnText::readStrings($pdf)[0]);
        self::assertGreaterThan(DrawnText::find($pdf, 'a')->x, DrawnText::find($pdf, 'b')->x);
        self::assertLessThan(545, DrawnText::find($pdf, 'b')->x);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideColspans(): iterable
    {
        yield 'huge' => ['9223372036854775807'];
        yield 'negative' => ['-5'];
        yield 'zero' => ['0'];
        yield 'not a number' => ['x'];
    }

    public function testTallTableRowContinuesOnTheNextPage(): void
    {
        $pdf = self::convert('<table><tr><td>' . str_repeat('line<br>', 100) . 'end</td><td>x</td></tr></table>');

        self::assertSame(3, $pdf->getPageCount());
        self::assertSame(100, substr_count(implode('|', DrawnText::readStrings($pdf)), 'line'));
        self::assertAllOnPage($pdf);
    }

    public function testPreformattedTextIsSplitOverPages(): void
    {
        $pdf = self::convert('<pre>' . implode("\n", range(1, 120)) . '</pre>');

        self::assertSame(implode('|', range(1, 120)), implode('|', DrawnText::readStrings($pdf)));
        self::assertGreaterThan(1, $pdf->getPageCount());
        self::assertAllOnPage($pdf);
    }

    public function testPreformattedTextKeepsSpaces(): void
    {
        self::assertSame('a|  b   c', DrawnText::readStrings(self::convert("<pre>\na\n  b   c</pre>"))[0]);
    }

    public function testPageBreakStyle(): void
    {
        $pdf = self::convert('<p>one</p><p style="page-break-before: always">two</p>');

        self::assertSame(['one', 'two'], DrawnText::readStrings($pdf));
    }

    public function testUnbreakableWordIsSplit(): void
    {
        $pdf = self::convert('<p>' . str_repeat('x', 500) . '</p>');

        self::assertSame(500, substr_count(DrawnText::readStrings($pdf)[0], 'x'));
        self::assertGreaterThan(1, count(DrawnText::read($pdf)[0]));
    }

    public function testHugeFontSizeEnds(): void
    {
        $pdf = self::convert('<p style="font-size:5000pt">abc</p>');

        self::assertSame(['a', 'b', 'c'], str_split(implode('', str_replace('|', '', DrawnText::readStrings($pdf)))));
        self::assertAllOnPage($pdf);
    }

    public function testPageLimit(): void
    {
        $this->expectException(ConversionException::class);
        HtmlConverter::create()->setMaxPages(5)->convert(str_repeat('<p>x</p>', 1000));
    }

    public function testTooDeepNestingIsRefusedInsteadOfLosingText(): void
    {
        $this->expectException(ConversionException::class);
        self::convert('<p>A</p>' . str_repeat('<div>', 300) . 'x' . str_repeat('</div>', 300) . '<p>B</p>');
    }

    public function testEngineAcceptsElementsWithContentOnly(): void
    {
        $pages = (new LayoutEngine(PageSize::a4()))->layout([new HtmlElement('p', 'One'), new HtmlElement('p', 'Two')]);

        $texts = array_map(static fn(LayoutElement $element): string => $element->getContent(), $pages[0]->getElements());
        self::assertSame(['One', 'Two'], $texts);
    }

    /**
     * @param string $html HTML with the character U+00E9 in the given encoding
     */
    #[DataProvider('provideEncodings')]
    public function testEncodings(string $html, string $encoding = 'UTF-8'): void
    {
        $pdf = HtmlConverter::create()->setEncoding($encoding)->convert($html);

        self::assertSame("caf\u{E9}", DrawnText::readStrings($pdf)[0]);
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function provideEncodings(): iterable
    {
        yield 'fragment' => ["<p>caf\u{E9}</p>"];
        yield 'document' => ["<html><body><p>caf\u{E9}</p></body></html>"];
        yield 'viewport meta' => ["<html><head><meta name=\"viewport\" content=\"w\"></head><body><p>caf\u{E9}</p></body></html>"];
        yield 'charset meta' => ["<html><head><meta charset=\"iso-8859-1\"></head><body><p>caf\xE9</p></body></html>"];
        yield 'http-equiv meta' => ["<meta http-equiv=\"Content-Type\" content=\"text/html; charset=windows-1252\"><p>caf\xE9</p>"];
        yield 'configured' => ["<p>caf\xE9</p>", 'ISO-8859-1'];
        yield 'UTF-16' => ["\xFF\xFE" . mb_convert_encoding("<p>caf\u{E9}</p>", 'UTF-16LE', 'UTF-8')];
        yield 'entity' => ['<p>caf&eacute;</p>'];
    }

    public function testMissingCharactersAreReported(): void
    {
        $converter = HtmlConverter::create();
        $converter->convert("<p>\u{4E2D}</p>");
        self::assertStringContainsString("\u{4E2D}", implode($converter->getWarnings()));

        $converter->convert('<p>a</p>');
        self::assertSame([], $converter->getWarnings());
    }

    public function testParserKeepsSpacesOnlyBetweenInlineElements(): void
    {
        $elements = (new HtmlParser("<div>\n <p>a</p> <p><b>b</b> <i>c</i></p>\n</div>"))->parse();
        $paragraphs = $elements[0]->getChildren();

        self::assertCount(2, $paragraphs);
        self::assertSame('b c', $paragraphs[1]->getTextContent());
    }

    public function testMarkupErrorsNeedLittleMemory(): void
    {
        $memory = memory_get_peak_usage();
        (new HtmlParser('<p>' . str_repeat('&', 1_000_000)))->parse();

        self::assertLessThan(60_000_000, memory_get_peak_usage() - $memory);
    }

    #[DataProvider('provideExpensiveMarkup')]
    public function testExpensiveMarkupIsRefusedBeforeParsing(string $html): void
    {
        $start = microtime(true);
        try {
            (new HtmlParser($html))->parse();
            self::fail('The HTML was accepted');
        } catch (ConversionException) {
            self::assertLessThan(3, microtime(true) - $start);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideExpensiveMarkup(): iterable
    {
        yield 'attributes' => ['<p ' . implode(' ', array_map(static fn(int $i): string => "a$i=1", range(1, 100_000))) . '>x'];
        yield 'elements' => [str_repeat('<p>', 200_000)];
        yield 'end tags' => [str_repeat('</p>', 200_000)];
    }

    public function testCommentsScriptsAndQuotedMarkup(): void
    {
        $pdf = self::convert(
            '<!DOCTYPE html><!-- <body> <p>no</p> --><!--><p title="a > b <script>">one</p>'
            . '<SCRIPT>if (a <b) document.write("<p>no</p>")</SCRIPT ><script src=x></script><p>two</p><script src="y"/>'
            . '<style>p:before{content:"<p>"} p{color:red}</style><p>3 < 4 & 5 > 1</p><!-- open <p>no</p>',
        );

        self::assertSame('<p>|one|<p>|two|<p>|3 < 4 & 5 > 1', DrawnText::readStrings($pdf)[0]);
        self::assertStringStartsWith('1.0000 0.0000 0.0', DrawnText::find($pdf, 'one')->color);
    }

    public function testParserRestoresLibxmlErrorHandling(): void
    {
        $previous = libxml_use_internal_errors(false);
        (new HtmlParser('<p>a</b>'))->parse();

        self::assertFalse(libxml_use_internal_errors($previous));
    }

    public function testComplexDocumentIsValid(): void
    {
        $pdf = self::convert(
            '<style>.b{background:#def;border:1px solid navy;padding:8pt}</style><h1>T</h1><div class="b">' . str_repeat('<p>text</p>', 60)
            . '<ul><li>a<table><tr><td>n</td></tr></table></li></ul></div><hr><blockquote>q</blockquote>',
        );

        self::assertGreaterThan(1, $pdf->getPageCount());
        self::assertAllOnPage($pdf);
        self::assertQpdfAccepts($pdf->render());
    }

    private static function convert(string $html): \PdfLib\Document\PdfDocument
    {
        return HtmlConverter::create()->convert($html);
    }

    private static function assertAllOnPage(\PdfLib\Document\PdfDocument $pdf): void
    {
        foreach (DrawnText::read($pdf) as $page) {
            foreach ($page as $text) {
                self::assertGreaterThanOrEqual(50, $text->y);
                self::assertLessThanOrEqual(792, $text->y);
            }
        }
    }
}
