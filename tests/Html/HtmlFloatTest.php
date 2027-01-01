<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Document\PdfDocument;
use PdfLib\Html\HtmlConverter;
use PHPUnit\Framework\TestCase;

/**
 * Boxes outside of the normal flow, text that is not broken, and the space at the ends of pages.
 *
 * The content area is 495 x 742 points, with its upper left corner at 50 and 792.
 */
final class HtmlFloatTest extends TestCase
{
    private const LOREM = 'Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore et dolore magna aliqua. ';

    public function testFloatAfterTextIsOnTheSameLineAtTheRightEdge(): void
    {
        $pdf = self::convert('<div style="padding:10pt">left <span style="float:right">right</span></div><div>next</div>');
        [$left, $right, $next] = [DrawnText::find($pdf, 'left'), DrawnText::find($pdf, 'right'), DrawnText::find($pdf, 'next')];

        self::assertEqualsWithDelta($left->y, $right->y, 0.01);
        // "right" is 23.34 points wide
        self::assertEqualsWithDelta(535 - 23.34, $right->x, 0.1);
        self::assertEqualsWithDelta(50.0, $next->x, 0.01);
        self::assertEqualsWithDelta(
            DrawnText::find(self::convert('<div style="padding:10pt">left</div><div>next</div>'), 'next')->y,
            $next->y,
            0.01,
        );
    }

    public function testFloatMovesBelowALineWithoutRoom(): void
    {
        $pdf = self::convert('<div style="width:100pt">aaaa bbbb cccc<span style="float:right;width:60pt">F</span> dddd</div>');

        self::assertLessThan(DrawnText::find($pdf, 'aaaa')->y - 10, DrawnText::find($pdf, 'F')->y);
    }

    public function testTextFlowsAroundAFloat(): void
    {
        $pdf = self::convert('<div style="float:left;width:100pt;height:50pt">box</div>' . str_repeat(self::LOREM, 8));
        $lines = array_values(array_filter(DrawnText::read($pdf)[0], static fn(DrawnText $text): bool => $text->text !== 'box'));

        self::assertEqualsWithDelta(150.0, $lines[0]->x, 0.01);
        self::assertEqualsWithDelta(50.0, $lines[count($lines) - 1]->x, 0.01);
        foreach ($lines as $line) {
            self::assertSame($line->y + $line->size > 742.0 ? 150.0 : 50.0, round($line->x, 2));
        }
    }

    public function testColumnsOfFloatsAndClear(): void
    {
        $column = static fn(string $text): string => "<div style=\"float:left;width:50%\">$text</div>";
        $pdf = self::convert($column('one') . $column('two') . $column('three') . '<div style="clear:both;margin-top:5pt">after</div>');
        $texts = array_map(static fn(string $text): DrawnText => DrawnText::find($pdf, $text), ['one', 'two', 'three', 'after']);

        self::assertEqualsWithDelta([50.0, 297.5, 50.0, 50.0], array_map(static fn(DrawnText $text): float => $text->x, $texts), 0.01);
        self::assertEqualsWithDelta($texts[0]->y, $texts[1]->y, 0.01);
        self::assertLessThan($texts[1]->y, $texts[2]->y);
        self::assertLessThan($texts[2]->y, $texts[3]->y);
    }

    /**
     * @dataProvider provideContainers
     */
    public function testBoxesThatContainTheirFloats(string $open, string $close, bool $contains): void
    {
        $pdf = self::convert($open . '<div style="float:left;height:100pt;width:10pt">f</div>' . $close . '<p style="margin:0">after</p>');

        self::assertSame($contains, DrawnText::find($pdf, 'after')->y < 692.0);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function provideContainers(): array
    {
        return [
            'normal block' => ['<div>', '</div>', false],
            'overflow' => ['<div style="overflow:hidden">', '</div>', true],
            'clearfix' => ['<style>.c::after{content:"";display:table;clear:both}</style><div class="c">', '</div>', true],
            'line break' => ['<div>', '<br style="clear:both"></div>', true],
            'table cell' => ['<table><tr><td>', '</table>', true],
            'inline block' => ['<div><span style="display:inline-block">', '</span></div>', true],
            'float' => ['<div style="float:left">', '</div><br style="clear:left">', true],
            'other side' => ['<div>', '<div style="clear:right"></div></div>', false],
        ];
    }

    public function testTableNextToAFloat(): void
    {
        $float = '<div style="float:left;width:200pt;height:50pt">f</div>';
        $narrow = DrawnText::find(self::convert($float . '<table style="border-spacing:0"><tr><td style="padding:0">cell</table>'), 'cell');
        $wide = DrawnText::find(self::convert($float . '<table style="border-spacing:0;width:100%"><tr><td style="padding:0">cell</table>'), 'cell');

        self::assertEqualsWithDelta(250.0, $narrow->x, 0.01);
        self::assertGreaterThan(742.0, $narrow->y);
        self::assertEqualsWithDelta(50.0, $wide->x, 0.01);
        self::assertLessThan(742.0, $wide->y);
    }

    public function testFloatsMakeCellsWider(): void
    {
        $pdf = self::convert('<table style="border-spacing:0"><tr><td style="padding:0">text<span style="float:right">float</span></td><td>next</td></tr></table>');

        self::assertEqualsWithDelta(DrawnText::find($pdf, 'text')->y, DrawnText::find($pdf, 'float')->y, 0.01);
        self::assertGreaterThan(DrawnText::find($pdf, 'float')->x + 20, DrawnText::find($pdf, 'next')->x);
    }

    public function testFloatsOfSeveralPages(): void
    {
        $pdf = self::convert(str_repeat('<div style="float:left;width:100pt;height:50pt">f</div>', 200));
        $pages = DrawnText::read($pdf);

        self::assertCount(4, $pages);
        self::assertSame(200, array_sum(array_map(count(...), $pages)));
    }

    public function testAbsoluteBoxTakesNoSpace(): void
    {
        $html = '<div style="position:relative;height:100pt;width:200pt;border:2pt solid #000">in'
            . '<div style="position:absolute;%s">box</div></div><p>after</p>';
        $after = DrawnText::find(self::convert('<div style="height:100pt;width:200pt;border:2pt solid #000">in</div><p>after</p>'), 'after');
        foreach ([
            'top:0;left:0' => [52.0, 790.0],
            'right:0;top:10pt;width:50pt' => [198.0, 780.0],
            'bottom:0;left:50%;height:20pt' => [150.0, 714.0],
            'top:0;left:0;height:100%;padding-top:30pt' => [52.0, 760.0],
        ] as $style => [$x, $top]) {
            $pdf = self::convert(sprintf($html, $style));
            $box = DrawnText::find($pdf, 'box');

            self::assertEqualsWithDelta($x, $box->x, 0.1, $style);
            self::assertEqualsWithDelta($top, $box->y + self::getAscent(), 0.1, $style);
            self::assertEqualsWithDelta($after->y, DrawnText::find($pdf, 'after')->y, 0.01, $style);
        }
    }

    public function testAbsoluteBoxRefersToTheContentBelowACollapsedMargin(): void
    {
        $pdf = self::convert('<div style="position:relative"><p style="margin:40pt 0 0">text</p><i style="position:absolute;top:0;right:0">box</i></div>');

        self::assertEqualsWithDelta(DrawnText::find($pdf, 'text')->y, DrawnText::find($pdf, 'box')->y, 0.01);
    }

    public function testAbsoluteBoxInACell(): void
    {
        $pdf = self::convert('<table style="border-spacing:0"><tr><td style="height:200pt;padding:0">a</td>'
            . '<td style="position:relative;width:100pt;padding:0">b<div style="position:absolute;bottom:0;right:0;width:30pt;height:20pt">box</div></td></tr></table>');
        $box = DrawnText::find($pdf, 'box');

        self::assertEqualsWithDelta(592.0 + 20, $box->y + self::getAscent(), 0.1);
        self::assertGreaterThan(DrawnText::find($pdf, 'b')->x + 60, $box->x);
    }

    public function testAbsoluteBoxWithoutPositionedBlockIsOnItsPage(): void
    {
        $pdf = self::convert('<p>one</p><p style="page-break-before:always">two</p><div style="position:absolute;right:0;bottom:0;width:40pt;height:20pt">box</div>'
            . '<div style="position:absolute">static</div><p>three</p>');
        $pages = DrawnText::readStrings($pdf);

        self::assertCount(2, $pages);
        self::assertStringNotContainsString('box', $pages[0]);
        self::assertEqualsWithDelta([505.0, 70.0], [DrawnText::find($pdf, 'box')->x, DrawnText::find($pdf, 'box')->y + self::getAscent()], 0.1);
        self::assertLessThan(DrawnText::find($pdf, 'two')->y, DrawnText::find($pdf, 'static')->y);
    }

    public function testOffsetsOfAbsoluteBoxesAddNoPages(): void
    {
        foreach (['top:99999pt', 'top:-99999pt', 'bottom:-99999pt;left:99999pt', 'height:99999pt'] as $style) {
            self::assertCount(1, self::convert("<div style=\"position:relative\">a<div style=\"position:absolute;$style\">b</div></div>")->getPages());
        }
    }

    public function testOrderOfAbsoluteBoxes(): void
    {
        $pdf = self::convert('<div style="position:absolute;z-index:2">top</div><div style="position:absolute;z-index:-1">back</div>'
            . '<div style="position:absolute">middle</div>text');

        self::assertSame(['back|text|middle|top'], DrawnText::readStrings($pdf));
    }

    public function testTransformationAppliesToAbsoluteBoxes(): void
    {
        $content = self::convert('<div style="transform:translate(7pt,0)">a<b style="position:absolute;top:0;left:0">b</b></div>')->getPages()[0]?->getRenderedContent() ?? '';

        self::assertSame(2, preg_match_all('/^1[.0]* 0[.0]* 0[.0]* 1[.0]* 7[.0]* 0[.0]* cm$/m', $content));
    }

    public function testNoWrap(): void
    {
        $text = 'these words stay on one line';
        $pdf = self::convert("<p style=\"text-indent:200pt\">before text that fills most of the line <span style=\"white-space:nowrap\">$text</span> after</p>");
        self::assertSame($text, trim(DrawnText::find($pdf, 'these')->text));
        self::assertLessThan(DrawnText::find($pdf, 'before')->y, DrawnText::find($pdf, 'these')->y);

        $pdf = self::convert("<table><tr><td style=\"white-space:nowrap\">$text</td><td>" . str_repeat(self::LOREM, 5) . '</td></tr></table>');
        self::assertSame($text, DrawnText::find($pdf, 'these')->text);
    }

    public function testNoWrapTextThatIsTooLongIsNotCutOff(): void
    {
        $pdf = self::convert('<p style="white-space:nowrap">' . str_repeat(self::LOREM, 5) . '</p>');
        $texts = DrawnText::read($pdf)[0];

        self::assertGreaterThan(5, count($texts));
        self::assertSame(
            str_replace(' ', '', str_repeat(self::LOREM, 5)),
            str_replace(' ', '', implode('', array_map(static fn(DrawnText $text): string => $text->text, $texts))),
        );
    }

    public function testRotatedWatermarkStaysOnOneLine(): void
    {
        $pdf = self::convert('<div style="position:fixed;top:50%;left:50%;transform:translate(-50%,-50%) rotate(-45deg);font-size:80px;white-space:nowrap">NOT VALIDATED</div>');

        self::assertSame(['NOT VALIDATED'], DrawnText::readStrings($pdf));
    }

    /**
     * @dataProvider provideBodySpace
     */
    public function testSpaceOfTheBodyIsOnEachPage(string $style, float $top, float $bottom): void
    {
        $pages = DrawnText::read(self::convert("<body style=\"$style\">" . str_repeat('<p style="margin:0">x</p>', 120)));
        self::assertGreaterThan(2, count($pages));

        foreach ($pages as $index => $texts) {
            self::assertEqualsWithDelta(792.0 - $top, $texts[0]->y + self::getAscent(), 0.1);
            if ($index < count($pages) - 1) {
                $last = $texts[count($texts) - 1]->y;
                self::assertGreaterThan(50.0 + $bottom, $last);
                self::assertLessThan(50.0 + $bottom + 30, $last);
            }
        }
    }

    /**
     * @return array<string, array{string, float, float}>
     */
    public static function provideBodySpace(): array
    {
        return [
            'none' => ['margin:0', 0.0, 0.0],
            'padding' => ['padding:30pt 0 60pt', 30.0, 60.0],
            'margin' => ['margin:30pt 0 60pt', 30.0, 60.0],
            'both' => ['margin:10pt 0;padding:30pt 0 60pt', 40.0, 70.0],
        ];
    }

    public function testBottomPaddingOfAnOpenBlockIsFreeOnEachPage(): void
    {
        $rows = str_repeat('<tr><td>x</td></tr>', 120);
        $pages = DrawnText::read(self::convert("<div style=\"padding:40pt 0 100pt\"><div style=\"padding-bottom:20pt\"><table>$rows</table></div></div>"));

        foreach (array_slice($pages, 0, -1) as $index => $texts) {
            self::assertGreaterThan(170.0, $texts[count($texts) - 1]->y);
            self::assertLessThan(210.0, $texts[count($texts) - 1]->y);
            self::assertSame($index > 0, $texts[0]->y > 770.0);
        }
    }

    public function testEmptySpaceAtTheEndOfABoxMakesNoPage(): void
    {
        $counts = [];
        for ($height = 810; $height < 870; $height += 3) {
            $pdf = self::convert("<body style=\"margin:0;padding:30px 40px;font-size:12px\"><div style=\"height:{$height}px\">a</div>"
                . '<div style="margin-top:40px;padding-top:12px;border-top:1px solid #ccc">x<p>y</p></div>');
            $counts[] = count($pdf->getPages());
            foreach (DrawnText::read($pdf) as $texts) {
                self::assertNotSame([], $texts, "height $height");
            }
        }

        self::assertSame([1, 2], array_values(array_unique($counts)));
    }

    public function testBoxIsClosedOnThePageOfItsLastLine(): void
    {
        $closed = 0;
        for ($height = 660; $height < 720; $height += 2) {
            $pdf = self::convert("<body style=\"margin:0\"><div style=\"height:{$height}pt\">a</div>"
                . '<div style="border:1pt solid red;border-radius:4pt;padding:5pt"><p style="margin:0 0 12pt">box</p></div><p>after</p>');
            $pages = $pdf->getPages();
            $onFirst = str_contains(DrawnText::readStrings($pdf)[0], 'box');
            self::assertSame($onFirst ? 1 : 0, substr_count($pages[0]?->getRenderedContent() ?? '', '1 0 0 RG') + substr_count($pages[0]?->getRenderedContent() ?? '', '1.0000 0.0000 0.0000 RG'), "height $height");
            $closed += $onFirst && count($pages) === 2 ? 1 : 0;
        }

        self::assertGreaterThan(5, $closed);
    }

    public function testLargeSpaceInABoxIsNotLeftOut(): void
    {
        $pages = self::convert('<body style="margin:0"><div style="height:700pt">a</div><div style="background:#eee"><p style="margin:0 0 80pt">sign</p><div style="border-top:1pt solid red"></div></div>')->getPages();

        self::assertCount(2, $pages);
    }

    public function testDashedAndDottedBorders(): void
    {
        $content = static fn(string $style): string => self::convert("<div style=\"width:100pt;$style\">a</div>")->getPages()[0]?->getRenderedContent() ?? '';

        self::assertStringNotContainsString(' d' . "\n", $content('border:1pt solid red'));
        self::assertSame(4, preg_match_all('/^\[3[.0]* [\d.]+\] 0[.0]* d$/m', $content('border:1pt dashed red')));
        self::assertSame(1, preg_match_all('/^\[0[.0]* [\d.]+\] 0[.0]* d$/m', $content('border-top:2pt dotted red')));
        self::assertSame(1, preg_match_all('/^\[3[.0]* [\d.]+\] 0[.0]* d$/m', $content('border:1pt dashed red;border-radius:5pt')));
        self::assertMatchesRegularExpression('/^1 J$/m', $content('border:1pt dotted rgba(0,0,0,.5)'));
        $pdf = self::convert('<table style="border-collapse:collapse"><tr><td style="border:1px dashed red">a</td><td style="border:3px dotted red">b</td></tr></table>');
        self::assertSame(['a|b'], DrawnText::readStrings($pdf));
    }

    public function testOtherBorderStylesAreReported(): void
    {
        $converter = new HtmlConverter();
        $converter->convert('<p style="border:3px double red">a</p><p style="border:1px dashed red">b</p>');

        self::assertSame(['CSS without effect: border-style: double'], $converter->getWarnings());
    }

    /**
     * @dataProvider provideTableDisplays
     */
    public function testImageWithTableDisplay(string $display): void
    {
        $pdf = self::convert("<p>a<img src=\"data:image/gif;base64,AAAA\" alt=\"picture\" style=\"display:$display\">b</p>");

        self::assertSame('apictureb', str_replace('|', '', DrawnText::readStrings($pdf)[0]));
    }

    /**
     * @dataProvider provideTableDisplays
     */
    public function testLineBreakWithTableDisplayEnds(string $display): void
    {
        $pdf = self::convert("<span>a<br style=\"display:$display\">b</span>");

        self::assertSame(['a|b'], DrawnText::readStrings($pdf));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTableDisplays(): iterable
    {
        foreach (['table', 'inline-table', 'table-cell', 'table-row', 'table-caption', 'table-row-group', 'table-column'] as $display) {
            yield $display => [$display];
        }
    }

    public function testFixedElementWithTableDisplayIsOnEachPage(): void
    {
        $pdf = self::convert('<div style="position:fixed;bottom:0;display:table-cell">foot</div><p>a</p><p style="page-break-before:always">b</p>');

        self::assertSame(['a|foot', 'b|foot'], DrawnText::readStrings($pdf));
    }

    public function testMinimumWidthOfAnInlineBlock(): void
    {
        $x = static fn(string $style): float => DrawnText::find(self::convert("<span style=\"display:inline-block;$style\">a</span>b"), 'b')->x;

        self::assertEqualsWithDelta(200.0, $x('min-width:200pt') - 50, 0.1);
        self::assertEqualsWithDelta(220.0, $x('min-width:200pt;padding:0 10pt') - 50, 0.1);
        self::assertEqualsWithDelta(200.0, $x('min-width:200pt;padding:0 10pt;box-sizing:border-box') - 50, 0.1);
        self::assertEqualsWithDelta(300.0, $x('min-width:200pt;width:300pt') - 50, 0.1);
    }

    public function testMaximumHeightOfAnImage(): void
    {
        $image = imagecreatetruecolor(100, 200);
        ob_start();
        imagepng($image);
        $source = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
        $content = self::convert("<img src=\"$source\" style=\"max-height:50pt;max-width:200pt\">")->getPages()[0]?->getRenderedContent() ?? '';

        self::assertMatchesRegularExpression('/^25[.0]* 0[.0]* 0[.0]* 50[.0]* [\d.]+ [\d.]+ cm$/m', $content);
    }

    public function testManyBoxes(): void
    {
        $start = microtime(true);
        $nested = str_repeat('<div style="position:absolute;right:1px"><div style="float:left">a', 100);
        $pdf = self::convert(str_repeat('<div style="float:left;width:0.1px;height:9000px">a</div>', 1000) . str_repeat('<p>x</p>', 1000) . $nested);

        self::assertNotSame('', $pdf->render());
        self::assertLessThan(10, microtime(true) - $start);
    }

    /** Distance of the baseline from the upper end of a line with the default font, 12 points and its normal height */
    private static function getAscent(): float
    {
        static $ascent = null;
        $ascent ??= 792.0 - DrawnText::find(self::convert('<body style="margin:0">a'), 'a')->y;
        assert(is_float($ascent));

        return $ascent;
    }

    private static function convert(string $html): PdfDocument
    {
        return (new HtmlConverter())->convert($html);
    }
}
