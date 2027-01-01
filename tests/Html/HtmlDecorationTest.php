<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Document\PdfDocument;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Html\CssColor;
use PdfLib\Html\HtmlConverter;
use PdfLib\Html\Transform;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Transformations, opacity, round corners, letter spacing and boxes around inline text.
 */
final class HtmlDecorationTest extends TestCase
{
    use QpdfAssertions;

    /**
     * @param array{float, float}|null $expected Where the point 10 to the right and 0 up goes, null if the value is not usable
     */
    #[DataProvider('provideTransforms')]
    public function testTransforms(string $value, ?array $expected): void
    {
        $matrix = Transform::parse($value, 200.0, 100.0, 12.0, 12.0);

        if ($expected === null) {
            self::assertNull($matrix);
            return;
        }
        self::assertNotNull($matrix);
        self::assertEqualsWithDelta($expected, [$matrix[0] * 10 + $matrix[4], $matrix[1] * 10 + $matrix[5]], 0.001);
    }

    /**
     * @return array<string, array{string, array{float, float}|null}>
     */
    public static function provideTransforms(): array
    {
        return [
            'clockwise' => ['rotate(90deg)', [0.0, -10.0]],
            'counter-clockwise' => ['rotate(-90deg)', [0.0, 10.0]],
            'turn' => ['rotate(.5turn)', [-10.0, 0.0]],
            'radians' => ['rotate(3.14159265rad)', [-10.0, 0.0]],
            'scale' => ['scale(2, 3)', [20.0, 0.0]],
            'scale one axis' => ['scaleY(3)', [10.0, 0.0]],
            'move down' => ['translate(5pt, 7pt)', [15.0, -7.0]],
            'percentages of the box' => ['translate(-50%, 50%)', [-90.0, -50.0]],
            'last one first' => ['translateX(5pt) scale(2)', [25.0, 0.0]],
            'matrix in pixels' => ['matrix(1, 0, 0, 1, 4, 8)', [13.0, -6.0]],
            'skew' => ['skewY(45deg)', [10.0, -10.0]],
            'none' => ['none', null],
            'unknown' => ['rotate(5deg) spin(1)', null],
            'no unit' => ['rotate(45)', null],
            'too few numbers' => ['matrix(1, 2)', null],
            'too many functions' => [str_repeat('scale(1000) ', 50), null],
            'too large' => [str_repeat('scale(1000) ', 5), null],
        ];
    }

    public function testRotationAroundTheMiddle(): void
    {
        // 100 x 40 points, upper left corner at 50 and 792
        $content = self::getContent('<div style="width:100pt;height:40pt;background:#f00;transform:rotate(-90deg)"></div>');
        [$a, $b, $c, $d, $e, $f] = self::findNumbers('/^(N) (N) (N) (N) (N) (N) cm$/m', $content) + array_fill(0, 6, 0.0);
        $move = static fn(float $x, float $y): array => [$a * $x + $c * $y + $e, $b * $x + $d * $y + $f];

        self::assertEqualsWithDelta([100.0, 772.0], $move(100.0, 772.0), 0.01);
        self::assertEqualsWithDelta([80.0, 722.0], $move(50.0, 792.0), 0.01);
    }

    public function testNestedTransformations(): void
    {
        // The inner one is applied first: 50 + 10 * 2 to the right of the left margin
        $pdf = self::convert('<div style="transform-origin:top left;transform:scale(2)">'
            . '<div style="height:20pt;background:#f00;transform-origin:top left;transform:translate(10pt,5pt)"></div></div>');
        $matrix = self::findNumbers('/^(N) (N) (N) (N) (N) (N) cm$/m', $pdf->getPages()[0]?->getRenderedContent() ?? '');
        [$a, , , $d, $e, $f] = $matrix + array_fill(0, 6, 0.0);

        self::assertEqualsWithDelta([2.0, 2.0], [$a, $d], 0.001);
        self::assertEqualsWithDelta([70.0, 782.0], [$a * 50 + $e, $d * 792 + $f], 0.01);
    }

    public function testManyNestedTransformationsStayFinite(): void
    {
        $depth = 50;
        $pdf = self::convert(str_repeat('<div style="transform:scale(900)">', $depth)
            . '<a href="https://example.com/">x</a>' . str_repeat('</div>', $depth));

        self::assertDoesNotMatchRegularExpression('/\b(?:nan|inf)\b/i', $pdf->getPages()[0]?->getRenderedContent() ?? '');
        self::assertQpdfAccepts($pdf->render());
    }

    public function testOriginOfATransformation(): void
    {
        self::assertSame([50.0, 20.0], Transform::parseOrigin('', 100.0, 40.0, 12.0, 12.0));
        self::assertSame([0.0, 0.0], Transform::parseOrigin('top left', 100.0, 40.0, 12.0, 12.0));
        self::assertSame([100.0, 40.0], Transform::parseOrigin('right bottom', 100.0, 40.0, 12.0, 12.0));
        self::assertSame([10.0, 20.0], Transform::parseOrigin('10%', 100.0, 40.0, 12.0, 12.0));
    }

    public function testTransformationTakesNoSpace(): void
    {
        $y = static fn(string $style): float => DrawnText::find(self::convert("<div style=\"$style\">a</div><p>after</p>"), 'after')->y;

        self::assertSame($y(''), $y('transform:rotate(45deg) scale(5)'));
    }

    public function testLinkOfRotatedText(): void
    {
        $pdf = self::convert('<div style="width:100pt;transform:rotate(90deg)"><a href="https://example.com/">a long link</a></div>')->render();

        [$left, $bottom, $right, $top] = self::findNumbers('/\/Rect\s*\[\s*(N) (N) (N) (N)/', $pdf) + array_fill(0, 4, 0.0);
        self::assertGreaterThan($right - $left, $top - $bottom);
    }

    public function testOpacityIsMultiplied(): void
    {
        $pdf = self::convert('<div style="opacity:.5;background:#f00">a<div style="opacity:50%">b</div></div><p>c</p>');
        $content = $pdf->getPages()[0]?->getRenderedContent() ?? '';

        self::assertSame(2, substr_count($content, '/GS500 gs'));
        self::assertSame(1, substr_count($content, '/GS250 gs'));
        self::assertQpdfAccepts($pdf->render());
    }

    public function testEffectsOnContentOfSeveralPages(): void
    {
        $pdf = self::convert('<div style="opacity:.5;border:1px solid #000;border-radius:9px">' . str_repeat('<p>x</p>', 150) . '</div>');

        self::assertGreaterThan(2, count($pdf->getPages()));
        self::assertSame(150, substr_count(implode('|', DrawnText::readStrings($pdf)), 'x'));
        self::assertQpdfAccepts($pdf->render());
    }

    /**
     * @param int $curves Number of round corners
     */
    #[DataProvider('provideCorners')]
    public function testRoundCorners(string $style, int $curves): void
    {
        $content = self::getContent("<div style=\"height:40pt;$style\"></div>");
        preg_match_all('/^([-\d.]+) ([-\d.]+) [-\d. ]+ ([-\d.]+) ([-\d.]+) c$/m', $content, $match, PREG_SET_ORDER);

        self::assertCount($curves, array_filter($match, static fn(array $curve): bool => $curve[1] !== $curve[3] || $curve[2] !== $curve[4]));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function provideCorners(): array
    {
        return [
            'none' => ['background:#f00', 0],
            'zero' => ['background:#f00;border-radius:0', 0],
            'background' => ['background:#f00;border-radius:5px', 4],
            'background and border' => ['background:#f00;border:1px solid #000;border-radius:5px', 8],
            'two corners' => ['background:#f00;border-radius:5px 0', 2],
            'one corner' => ['background:#f00;border-top-left-radius:5px', 1],
            'border on one side is cut' => ['border-left:5px solid #f00;border-radius:5px', 4],
            'two radii' => ['background:#f00;border-radius:5px / 9px', 4],
        ];
    }

    public function testRadiusIsNotLargerThanTheBox(): void
    {
        $content = self::getContent('<div style="width:40pt;height:40pt;background:#f00;border-radius:999px"></div>');
        $circle = self::getContent('<div style="width:40pt;height:40pt;background:#f00;border-radius:50%"></div>');

        self::assertSame($circle, $content);
        self::assertStringContainsString("70.0000 792.0000 m\n", $content);
    }

    public function testLetterSpacing(): void
    {
        $x = static fn(string $style): float => DrawnText::find(self::convert("<p><span style=\"$style\">abcd</span><b>B</b></p>"), 'B')->x;

        self::assertEqualsWithDelta($x('') + 8, $x('letter-spacing:2pt'), 0.01);
        self::assertEqualsWithDelta($x('') - 4, $x('letter-spacing:-1pt'), 0.01);
        self::assertSame($x(''), $x('letter-spacing:normal'));
    }

    public function testWordsWithLetterSpacingAreReadAsWords(): void
    {
        $pdf = self::convert('<h1 style="letter-spacing:10px">TITLE PAGE</h1>')->render();

        self::assertSame('TITLE PAGE', trim(TextExtractor::fromString($pdf)->extractText(0)));
    }

    public function testBoxAroundInlineText(): void
    {
        $badge = '<span style="background:#f00;padding:3pt 8pt">PAID</span>';
        $pdf = self::convert("<p>a $badge<b>B</b></p><p>after</p>");
        $plain = self::convert('<p>a <span>PAID</span><b>B</b></p><p>after</p>');

        self::assertEqualsWithDelta(DrawnText::find($plain, 'PAID')->x + 8, DrawnText::find($pdf, 'PAID')->x, 0.01);
        self::assertEqualsWithDelta(DrawnText::find($plain, 'B')->x + 16, DrawnText::find($pdf, 'B')->x, 0.02);
        // The padding does not move anything up or down.
        foreach (['PAID', 'B', 'after'] as $text) {
            self::assertEqualsWithDelta(DrawnText::find($plain, $text)->y, DrawnText::find($pdf, $text)->y, 0.01);
        }
    }

    public function testBoxInTheFirstLineOfAPageIsNotCut(): void
    {
        $badge = '<p><span style="border:1pt solid #f00;padding:5pt">x</span></p>';
        $pages = self::convert($badge . '<p style="page-break-before:always"></p>' . $badge)->getPages();

        self::assertCount(2, $pages);
        foreach ($pages as $page) {
            [$y, $height] = self::findNumbers('/N (N) N (N) re\nS/', $page->getRenderedContent() ?? '') + [0.0, 0.0];
            self::assertGreaterThan(20, $height);
            self::assertGreaterThan(792, $y + $height);
        }
    }

    public function testLongInlineTextWithPaddingIsStillBroken(): void
    {
        $words = trim(str_repeat('lorem ipsum ', 30));
        $pdf = self::convert("<p><span style=\"padding:0 4pt;background:#ff0\">$words</span></p><p><code>a<br>b</code></p>");

        self::assertSame(1, count($pdf->getPages()));
        self::assertGreaterThan(3, count(array_unique(array_column(DrawnText::read($pdf)[0], 'y'))));
        foreach (DrawnText::read($pdf)[0] as $text) {
            self::assertLessThan(545, $text->x);
        }
    }

    /**
     * @param string $pattern Regular expression in which N is a number
     * @return list<float>
     */
    private static function findNumbers(string $pattern, string $content): array
    {
        if (preg_match(str_replace('N', '[-\d.]+', $pattern), $content, $match) !== 1) {
            self::fail("$pattern is not in $content");
        }

        return array_map(floatval(...), array_slice($match, 1));
    }

    private static function convert(string $html): PdfDocument
    {
        return HtmlConverter::create()->convert($html);
    }

    private static function getContent(string $html): string
    {
        return self::convert($html)->getPages()[0]?->getRenderedContent() ?? '';
    }

    /**
     * @param array<int, float>|null $expected
     */
    #[DataProvider('provideColors')]
    public function testColorsKeepTheirOpacity(string $value, ?array $expected): void
    {
        self::assertEquals($expected, CssColor::parse($value));
    }

    /**
     * @return array<string, array{string, array<int, float>|null}>
     */
    public static function provideColors(): array
    {
        return [
            'opaque' => ['rgba(255, 0, 0, 1)', [1.0, 0.0, 0.0]],
            'transparent white' => ['rgba(255, 255, 255, 0.25)', [1.0, 1.0, 1.0, 0.25]],
            'percent' => ['rgb(0 0 255 / 50%)', [0.0, 0.0, 1.0, 0.5]],
            'hex' => ['#00ff0033', [0.0, 1.0, 0.0, 0.2]],
            'invisible' => ['rgba(1, 2, 3, 0)', null],
        ];
    }

    public function testTransparentColorsShowWhatIsBehind(): void
    {
        $content = self::draw('<div style="background:#2563eb;color:#fff"><div style="background:rgba(255,255,255,0.15)">TEXT</div></div>'
            . '<p style="color:rgba(0,0,0,0.5)">grey</p>');

        self::assertSame(1, preg_match('~/GS150 gs\nq\n1.0000 1.0000 1.0000 rg\n~', $content), $content);
        self::assertSame(1, preg_match('~/GS500 gs(?:(?!\bQ\b).)*\(grey\)~s', $content), $content);
        self::assertSame(2, substr_count($content, ' gs'), 'The text on the box is opaque');
    }

    public function testOpacityAndTransparentColorsAreCombined(): void
    {
        self::assertStringContainsString('/GS250 gs', self::draw('<div style="opacity:0.5;background:rgba(0,0,0,0.5)">x</div>'));
    }

    public function testACellIsMixedWithItsRow(): void
    {
        $content = self::draw('<table><tr style="background:#000"><td style="background:rgba(255,255,255,0.5)">x</td></tr></table>');

        self::assertStringContainsString('0.5000 0.5000 0.5000 rg', $content);
        self::assertStringNotContainsString(' gs', $content);
    }

    #[DataProvider('provideTransparentBorders')]
    public function testTransparentBordersDoNotOverlap(string $html, int $lines): void
    {
        $content = self::draw($html);

        self::assertSame($lines, preg_match_all('/([\d.]+) ([\d.]+) ([\d.]+) ([\d.]+) re/', $content, $matches, PREG_SET_ORDER));
        $areas = array_map(static fn(array $match): array => array_map(floatval(...), array_slice($match, 1)), $matches);
        foreach ($areas as $i => [$x, $y, $width, $height]) {
            foreach (array_slice($areas, $i + 1) as [$otherX, $otherY, $otherWidth, $otherHeight]) {
                $common = [min($x + $width, $otherX + $otherWidth) - max($x, $otherX), min($y + $height, $otherY + $otherHeight) - max($y, $otherY)];
                self::assertLessThan(0.01, min($common));
            }
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function provideTransparentBorders(): array
    {
        $table = '<style>table{border-collapse:collapse} td{border:3pt solid rgba(0,0,0,0.5)}</style><table>';

        return [
            'box' => ['<div style="width:100pt;height:50pt;border:4pt solid rgba(0,0,0,0.5);border-left-width:8pt"></div>', 4],
            'table' => [$table . '<tr><td>a</td><td>b</td></tr><tr><td>c</td><td>d</td></tr></table>', 9],
            'table with its own border' => [
                '<style>table{border-collapse:collapse} table,td{border:3pt solid rgba(0,0,0,0.5)}</style>'
                . '<table><tr><td>a</td><td>b</td></tr><tr><td>c</td><td>d</td></tr></table>',
                9,
            ],
            'cells over several rows' => [$table . '<tr><td rowspan="2">a</td><td>b</td></tr><tr><td>c</td></tr></table>', 7],
        ];
    }

    public function testBordersOfVeryWideCellsNeedLittleMemory(): void
    {
        if (!function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('Needs PHP 8.2 or later');
        }
        $rows = str_repeat('<tr><td colspan="1000">x</td></tr>', 2000);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        (new HtmlConverter())->convert("<style>table{border-collapse:collapse} td{border:1px solid rgba(0,0,0,.5)}</style><table>$rows</table>");

        self::assertLessThan(120_000_000, memory_get_peak_usage() - $before);
    }

    private static function draw(string $html): string
    {
        return (new HtmlConverter())->convert($html)->getPage(0)?->getRenderedContent() ?? '';
    }
}
