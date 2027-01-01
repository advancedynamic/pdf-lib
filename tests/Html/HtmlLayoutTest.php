<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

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
        $content = self::convert('<table><tr><th>H</th></tr></table><pre>code</pre>')->getPages()[0]?->getRenderedContent() ?? '';

        self::assertMatchesRegularExpression('/0\.9333 0\.9333 0\.9333 rg\n[\d. ]+ re\nf/', $content);
        self::assertMatchesRegularExpression('/0\.9608 0\.9608 0\.9608 rg\n[\d. ]+ re\nf/', $content);
        self::assertMatchesRegularExpression('/0\.0000 0\.0000 0\.0000 RG\n[\d. ]+ re\nS/', $content);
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

        self::assertSame('one|two|3 < 4 & 5 > 1', DrawnText::readStrings($pdf)[0]);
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
