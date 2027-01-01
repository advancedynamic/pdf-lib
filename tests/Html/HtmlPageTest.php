<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Document\PdfDocument;
use PdfLib\Html\ConversionException;
use PdfLib\Html\Css;
use PdfLib\Html\HtmlConverter;
use PdfLib\Page\PageSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Page size and margins, content that is repeated on each page, and the selectors and warnings that go with it.
 */
final class HtmlPageTest extends TestCase
{
    /**
     * @param array{float, float} $size
     * @param array{float, float} $start Distance of the content from the left and the top
     */
    #[DataProvider('providePageRules')]
    public function testPageRule(string $css, array $size, array $start): void
    {
        $pdf = self::convert("<style>$css</style><div style=\"height: 10pt; background: #f00\"></div>");
        $page = $pdf->getPages()[0] ?? self::fail();

        self::assertEqualsWithDelta($size, [$page->getWidth(), $page->getHeight()], 0.5);
        [$x, $y, , $height] = self::getRectangle($pdf);
        self::assertEqualsWithDelta($start, [$x, $page->getHeight() - $y - $height], 0.1);
    }

    /**
     * @return array<string, array{string, array{float, float}, array{float, float}}>
     */
    public static function providePageRules(): array
    {
        $a4 = [595.28, 841.89];

        return [
            'none' => ['', $a4, [50.0, 50.0]],
            'landscape' => ['@page { size: landscape }', [841.89, 595.28], [50.0, 50.0]],
            'name and orientation' => ['@page { size: A5 landscape; margin: 10mm }', [595.28, 419.53], [28.35, 28.35]],
            'lengths' => ['@page{size:80mm 200mm;margin:3mm}', [226.77, 566.93], [8.5, 8.5]],
            'one length' => ['@page{size:10cm;margin:0}', [283.46, 283.46], [0.0, 0.0]],
            'single margin' => ['@page{margin-left:100pt}', $a4, [100.0, 50.0]],
            'rules are combined' => ['@page{margin:10pt} @media print{@page{margin-top:20pt}}', $a4, [10.0, 20.0]],
            'boxes in the margin are skipped' => ['@page{margin:10pt;@bottom-center{content:"x";margin:5pt}}', $a4, [10.0, 10.0]],
            'unknown size' => ['@page{size:huge;margin:10pt}', $a4, [10.0, 10.0]],
            'too small' => ['@page{size:1pt 1pt;margin:10pt}', $a4, [10.0, 10.0]],
            'margins without space' => ['@page{margin:2000pt}', $a4, [59.5, 84.2]],
            'body' => ['@page{margin:0} body{margin:20pt 30pt;padding:5pt}', $a4, [35.0, 25.0]],
        ];
    }

    public function testFixedElementsAreOnEveryPage(): void
    {
        $pdf = self::convert(
            '<style>@page{margin:80pt 30pt} header{position:fixed;top:-60pt;left:0;right:0;text-align:center}'
            . 'footer{position:fixed;bottom:-60pt;left:0;height:20pt} .n::after{content:counter(page) " of " counter(pages)}</style>'
            . '<header>head</header><footer>foot <span class="n"></span></footer>'
            . '<p>one</p><p style="page-break-before:always">two</p><p style="page-break-before:always">three</p>',
        );
        $pages = DrawnText::read($pdf);

        self::assertCount(3, $pages);
        foreach (['one', 'two', 'three'] as $index => $text) {
            $found = [];
            foreach ($pages[$index] as $drawn) {
                $found[$drawn->text] = $drawn;
            }
            self::assertArrayHasKey($text, $found);
            self::assertArrayHasKey('head', $found);
            self::assertSame('foot ' . ($index + 1) . ' of 3', implode('', array_slice(array_column($pages[$index], 'text'), -4)));
            self::assertEqualsWithDelta(841.89 - 20 - 10, $found['head']->y, 8);
            self::assertEqualsWithDelta(40 - 10, $found['foot ']->y, 8);
            self::assertEqualsWithDelta(595.28 / 2, $found['head']->x, 20);
            self::assertEqualsWithDelta(841.89 - 80 - 10, $found[$text]->y, 8);
        }
    }

    public function testFixedElementsTakeNoSpace(): void
    {
        $y = static fn(string $html): float => DrawnText::find(self::convert($html), 'text')->y;

        foreach (['div', 'span', 'table'] as $tag) {
            self::assertSame($y('<p>text</p>'), $y("<$tag style=\"position: fixed; top: 0; right: 0; height: 90pt\"></$tag><p>text</p>"));
        }
        self::assertSame($y('<p>a text</p>'), $y('<p>a <b style="position: fixed; top: 300pt">x</b>text</p>'));
    }

    /**
     * @param array{float, float, float, float} $expected Left and upper edge, width and height
     */
    #[DataProvider('provideFixedPositions')]
    public function testPlaceOfFixedElements(string $style, array $expected): void
    {
        $pdf = self::convert("<style>@page{size:400pt 600pt;margin:100pt}</style><p>x</p><div style=\"position:fixed;background:#f00;$style\"></div>");
        [$x, $y, $width, $height] = self::getRectangle($pdf);
        self::assertEqualsWithDelta($expected, [$x, 600 - $y - $height, $width, $height], 0.1);
    }

    /**
     * @return array<string, array{string, array{float, float, float, float}}>
     */
    public static function provideFixedPositions(): array
    {
        return [
            'upper left' => ['top:0;left:0;width:50pt;height:10pt', [100.0, 100.0, 50.0, 10.0]],
            'lower right' => ['bottom:0;right:0;width:50pt;height:10pt', [250.0, 490.0, 50.0, 10.0]],
            'in the margins' => ['bottom:-100pt;left:-100pt;right:-100pt;height:10pt', [0.0, 590.0, 400.0, 10.0]],
            'whole page' => ['top:-100pt;bottom:-100pt;left:-100pt;right:-100pt', [0.0, 0.0, 400.0, 600.0]],
            'percentages' => ['top:50%;left:50%;width:25%;height:10%', [200.0, 300.0, 50.0, 40.0]],
            'centered' => ['top:0;left:0;right:0;margin:0 auto;width:50pt;height:10pt', [175.0, 100.0, 50.0, 10.0]],
        ];
    }

    public function testOrderOfFixedElements(): void
    {
        $order = static fn(string $style): array => array_column(
            DrawnText::read(self::convert("<div style=\"position:fixed;top:0;$style\">mark</div><p>text</p>"))[0],
            'text',
        );

        self::assertSame(['mark', 'text'], $order('z-index:-1'));
        self::assertSame(['text', 'mark'], $order(''));
    }

    public function testNestedFixedElementsAreDrawnOnce(): void
    {
        $pdf = self::convert('<div style="position:fixed;top:0">a<div style="position:fixed;top:50pt">b</div></div><p>c</p>');

        self::assertSame(['c|a|b'], DrawnText::readStrings($pdf));
    }

    public function testPageNumberInTheTextIsReported(): void
    {
        $converter = HtmlConverter::create();
        $pdf = $converter->convert('<style>p::after{content:counter(page)}</style><p>text</p>');

        self::assertSame(['text'], DrawnText::readStrings($pdf));
        self::assertStringContainsString('counter(page)', implode($converter->getWarnings()));
    }

    #[DataProvider('provideTableStyles')]
    public function testTableHeaderIsRepeated(string $style): void
    {
        $rows = '';
        for ($i = 0; $i < 150; $i++) {
            $rows .= "<tr><td>row $i</td></tr>";
        }
        $pdf = self::convert("<p>before</p><table style=\"$style\"><thead><tr><th>head</th></tr></thead><tbody>$rows</tbody></table><p>after</p>");
        $pages = DrawnText::readStrings($pdf);

        self::assertGreaterThan(2, count($pages));
        $found = [];
        foreach (DrawnText::read($pdf) as $index => $page) {
            self::assertSame(1, substr_count($pages[$index], 'head'));
            $head = $page[$index === 0 ? 1 : 0];
            self::assertSame('head', $head->text);
            foreach ($page as $text) {
                if (str_starts_with($text->text, 'row')) {
                    $found[] = $text->text;
                    self::assertLessThan($head->y - 5, $text->y);
                    self::assertGreaterThan(50, $text->y);
                }
            }
        }
        self::assertSame(array_map(static fn(int $i): string => "row $i", range(0, 149)), $found);
        self::assertStringEndsWith('after', $pages[count($pages) - 1]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideTableStyles(): array
    {
        return [
            'separate' => ['border: 1px solid #000'],
            'collapsed' => ['border-collapse: collapse'],
            'much space' => ['border-spacing: 10pt'],
        ];
    }

    public function testHeaderIsOnlyRepeatedWhileTheTableContinues(): void
    {
        $table = '<table><thead><tr><td>head</td></tr></thead><tr><td>row</td></tr></table>';
        $pages = DrawnText::readStrings(self::convert($table . '<p style="page-break-before:always">next</p>'));

        self::assertSame(['head|row', 'next'], $pages);
    }

    public function testHeaderHigherThanHalfAPageIsNotRepeated(): void
    {
        $rows = str_repeat('<tr><td>row</td></tr>', 100);
        $pages = DrawnText::readStrings(self::convert("<table><thead><tr style=\"height:500pt\"><td>head</td></tr></thead>$rows</table>"));

        self::assertSame(1, substr_count(implode('|', $pages), 'head'));
        self::assertSame(100, substr_count(implode('|', $pages), 'row'));
    }

    public function testHeadersOfNestedTables(): void
    {
        $rows = '';
        for ($i = 0; $i < 100; $i++) {
            $rows .= "<tr><td>row $i</td></tr>";
        }
        $inner = "<table><thead><tr><td>inner</td></tr></thead>$rows</table>";
        $pages = DrawnText::readStrings(self::convert("<table><thead><tr><td>outer</td></tr></thead><tr><td>$inner</td></tr></table>"));

        self::assertGreaterThan(1, count($pages));
        foreach ($pages as $page) {
            self::assertStringStartsWith('outer|inner|row', $page);
        }
    }

    public function testTooManyRepetitionsAreRefused(): void
    {
        $many = str_repeat('<b>x</b><i>y</i>', 5000);
        $breaks = str_repeat('<p style="page-break-before:always">p</p>', 200);

        $this->expectException(ConversionException::class);
        self::convert("<div style=\"position:fixed;top:0\">$many</div>$breaks");
    }

    /**
     * @param string $expected Numbers of the items that match
     */
    #[DataProvider('providePositionSelectors')]
    public function testSelectorsForThePlaceOfAnElement(string $selector, string $expected): void
    {
        $pdf = self::convert("<style>$selector{color:#f00}</style><div><p>1</p><p>2</p> <p>3</p><h6>4</h6><p>5</p><p>6</p></div>");
        $found = '';
        foreach (DrawnText::read($pdf)[0] as $text) {
            $found .= str_starts_with($text->color, '1.0000 0.0000') ? $text->text : '';
        }

        self::assertSame($expected, $found);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function providePositionSelectors(): array
    {
        return [
            'first' => ['p:first-child', '1'],
            'last' => ['p:last-child', '6'],
            'even' => ['p:nth-child(even)', '26'],
            'odd' => ['div > :nth-child(odd)', '135'],
            'formula with spaces' => ['p:nth-child( 3n + 2 )', '25'],
            'negative step' => ['p:nth-child(-n+2)', '12'],
            'number' => ['p:nth-child(3)', '3'],
            'from the end' => ['p:nth-last-child(2)', '5'],
            'of type' => ['p:nth-of-type(4)', '5'],
            'only one of its type' => ['h6:only-of-type', '4'],
            'combined' => ['div p:nth-child(n+2):nth-child(-n+3), h6:last-child', '23'],
            'zero' => ['p:nth-child(0)', ''],
            'unusable' => ['p:nth-child(x)', ''],
        ];
    }

    public function testPositionSelectorsAreFastInLongTables(): void
    {
        $rows = str_repeat('<tr><td>x</td></tr>', 5000);
        $start = microtime(true);
        $pdf = self::convert("<style>tr:nth-child(even){background:#eee}tr:last-child{color:#f00}</style><table>$rows</table>");

        self::assertGreaterThan(50, count($pdf->getPages()));
        self::assertLessThan(20, microtime(true) - $start);
    }

    public function testPseudoElements(): void
    {
        $pdf = self::convert(
            '<style>.a::before{content:"[" attr(title) ": "} .a:after{content:"\5D  \";"} .b::before{content:none} .c::before{content:"\201C";color:#f00}'
            . '</style><p class="a" title="T">a</p><p class="b">b</p><p class="c">c</p>',
        );

        self::assertSame("[T: |a|] \";|b|\u{201C}|c", preg_replace('/\|(?=T)|(?<=T)\|/', '', DrawnText::readStrings($pdf)[0]));
        self::assertStringStartsWith('1.0000 0.0000', DrawnText::find($pdf, "\u{201C}")->color);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideDeclarations')]
    public function testSplitOutsideOfStringsAndBrackets(string $css, array $expected): void
    {
        self::assertSame($expected, Css::split($css, ';'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function provideDeclarations(): array
    {
        return [
            'plain' => ['a:b;c:d;', ['a:b', 'c:d', '']],
            'strings' => ['a:";";b:\';"\';c', ['a:";"', 'b:\';"\'', 'c']],
            'escaped quotes' => ['a:"\\";";b:"\\\\";c', ['a:"\\";"', 'b:"\\\\"', 'c']],
            'brackets' => ['a:url(data:x;y);b', ['a:url(data:x;y)', 'b']],
            'never closed' => ['a:(b;c:\'d;e:"f;g', ['a:(b', "c:'d", 'e:"f', 'g']],
            'backslash at the end' => ['a:"b\\', ['a:"b\\']],
        ];
    }

    public function testCssThatIsNeverClosedIsFast(): void
    {
        $start = microtime(true);
        foreach (["'(", '"', '\\"', ',', ';', '(('] as $part) {
            Css::split(str_repeat($part, 500_000), ';');
            Css::split(str_repeat($part, 500_000), ',');
        }

        self::assertLessThan(10, microtime(true) - $start);
    }

    public function testCssWithoutEffectIsReported(): void
    {
        $converter = HtmlConverter::create();
        $converter->convert(
            '<style>@page{size:A4;margin:1cm} a:hover{color:red} a[href]{color:red} .x{float:left;color:red} @page :first{margin:0}</style>'
            . '<p class="x" style="box-shadow:0 0 2px #000;letter-spacing:1px;opacity:.5;transform:rotate(1deg)">a</p><p style="transform:spin(1deg)">c</p><p style="position:absolute;width:calc(100% - 1px)">b</p>',
        );
        $warnings = implode("\n", $converter->getWarnings());

        foreach (['float', 'box-shadow', 'transform: spin(1deg)', 'position: absolute', 'calc()', 'a[href]', '@page :first'] as $name) {
            self::assertStringContainsString($name, $warnings);
        }
        foreach (['hover', 'letter-spacing', 'color', 'opacity', 'rotate'] as $name) {
            self::assertStringNotContainsString($name, $warnings);
        }

        $converter->convert('<style>p{color:red}</style><p>a</p>');
        self::assertSame([], $converter->getWarnings());
    }

    public function testPageRuleReplacesTheSizeOfTheConverter(): void
    {
        $converter = HtmlConverter::create()->setPageSize(PageSize::a5());

        self::assertEqualsWithDelta(419.53, $converter->convert('<p>a</p>')->getPages()[0]?->getWidth(), 0.5);
        self::assertEqualsWithDelta(
            841.89,
            $converter->convert('<style>@page{size:A4 landscape}</style><p>a</p>')->getPages()[0]?->getWidth(),
            0.5,
        );
        self::assertEqualsWithDelta(419.53, $converter->convert('<p>a</p>')->getPages()[0]?->getWidth(), 0.5);
    }

    /**
     * @return array{float, float, float, float} Position and size of the first rectangle
     */
    private static function getRectangle(PdfDocument $pdf): array
    {
        $content = $pdf->getPages()[0]?->getRenderedContent() ?? '';
        if (preg_match('/([-\d.]+) ([-\d.]+) ([\d.]+) ([\d.]+) re/', $content, $match) !== 1) {
            self::fail("No rectangle in $content");
        }

        return [(float) $match[1], (float) $match[2], (float) $match[3], (float) $match[4]];
    }

    private static function convert(string $html): PdfDocument
    {
        return HtmlConverter::create()->convert($html);
    }

    #[DataProvider('provideMediaRules')]
    public function testMediaType(string $media, string $html, bool $applies): void
    {
        $pdf = HtmlConverter::create()->setMediaType($media)->convert($html . '<p>x</p>');

        self::assertSame($applies ? '1.0000 0.0000 0.0000' : '0.0000 0.0000 0.0000', DrawnText::read($pdf)[0][0]->color);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function provideMediaRules(): array
    {
        $style = static fn(string $query): string => "<style>@media $query{p{color:red}}</style>";

        return [
            'print' => ['print', $style('print'), true],
            'print with a condition' => ['print', $style('print and (min-width: 1cm)'), true],
            'screen in print' => ['print', $style('screen'), false],
            'screen' => ['screen', $style('only screen'), true],
            'print in screen' => ['screen', $style('print'), false],
            'all in screen' => ['screen', $style('all'), true],
            'list' => ['screen', $style('print, screen'), true],
            'small screens' => ['screen', $style('screen and (max-width: 600px)'), false],
            'not' => ['screen', $style('not screen'), false],
            'attribute' => ['screen', '<style media="print">p{color:red}</style>', false],
            'attribute with the type' => ['print', '<style media="print">p{color:red}</style>', true],
            'attribute for all' => ['print', '<style media="all">p{color:red}</style>', true],
            'empty attribute' => ['print', '<style media="">p{color:red}</style>', true],
        ];
    }

    public function testMediaTypeHasToBeAWord(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HtmlConverter::create()->setMediaType('not print');
    }

    #[DataProvider('provideNotSelectors')]
    public function testNotSelector(string $selector, string $expected): void
    {
        $html = "<style>$selector{color:red}</style>"
            . '<table class="t"><tr><td>a</td><td class="x">b</td><td class="y z">c</td><td id="i">d</td></tr></table>';
        $converter = new HtmlConverter();
        $red = array_filter(DrawnText::read($converter->convert($html))[0], static fn(DrawnText $text): bool => $text->color === '1.0000 0.0000 0.0000');

        self::assertSame($expected, implode('', array_map(static fn(DrawnText $text): string => $text->text, $red)));
        self::assertSame([], $converter->getWarnings());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideNotSelectors(): array
    {
        return [
            'position' => ['td:not(:first-child)', 'bcd'],
            'class' => ['td:not(.x)', 'acd'],
            'two classes' => ['td:not(.y.z)', 'abd'],
            'list' => ['td:not( .x , :nth-child( 2n + 3 ), #i )', 'a'],
            'twice' => ['td:not(.x):not(#i)', 'ac'],
            'without a type' => ['tr > :not(td)', ''],
            'with more selectors' => ['td:not(:nth-child(2), .y), #i', 'ad'],
            'on a parent' => ['table:not(.u) td', 'abcd'],
            'pointer' => ['td:not(:hover)', 'abcd'],
        ];
    }

    public function testNotSelectorHasTheSpecificityOfItsContent(): void
    {
        $pdf = (new HtmlConverter())->convert('<style>p:not(#a){color:red} p.b{color:blue}</style><p class="b">x</p>');

        self::assertSame('1.0000 0.0000 0.0000', DrawnText::read($pdf)[0][0]->color);
    }

    #[DataProvider('provideUnsupportedNotSelectors')]
    public function testOtherNotSelectorsAreIgnored(string $selector): void
    {
        $converter = new HtmlConverter();
        $pdf = $converter->convert("<style>$selector{color:red}</style><p>x</p>");

        self::assertSame('0.0000 0.0000 0.0000', DrawnText::read($pdf)[0][0]->color);
        self::assertCount(1, $converter->getWarnings());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnsupportedNotSelectors(): array
    {
        return [
            'combinator' => ['p:not(div p)'],
            'child' => ['p:not(div > b)'],
            'nested' => ['p:not(:not(b))'],
            'attribute' => ['p:not([title])'],
            'empty' => ['p:not()'],
            'open' => ['p:not(.a'],
            'many brackets' => ['p:not' . str_repeat('(', 1900)],
        ];
    }

    public function testALongWordLeavesOtherColumnsWhole(): void
    {
        $pdf = (new HtmlConverter())->convert('<table style="width:200pt"><tr><td>Account</td><td>Description</td><td>'
            . str_repeat('W', 40) . '</td></tr></table>');
        $texts = array_map(static fn(DrawnText $text): string => $text->text, DrawnText::read($pdf)[0]);

        self::assertContains('Account', $texts);
        self::assertContains('Description', $texts);
        self::assertSame(40, substr_count(implode('', $texts), 'W'));
    }

    public function testColumnsThatAllNeedMoreAreEquallyWide(): void
    {
        $word = str_repeat('W', 40);
        $pdf = (new HtmlConverter())->convert("<table style=\"width:200pt\"><tr><td>$word</td><td>$word$word</td></tr></table>");
        $lengths = array_map(static fn(DrawnText $text): int => strlen($text->text), DrawnText::read($pdf)[0]);

        self::assertCount(1, array_unique([$lengths[0], $lengths[count($lengths) - 2]]));
    }
}
