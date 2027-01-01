<?php

declare(strict_types=1);

namespace PdfLib\Tests\Import;

use PdfLib\Document\PdfDocument;
use PdfLib\Html\ConversionException;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\Pptx\PptxToPdfConverter;
use PdfLib\Page\PageSize;
use PdfLib\Tests\Html\DrawnText;
use PdfLib\Tests\Html\HtmlImageTest;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\TestCase;

/**
 * Coordinates of texts are those of the slide: points from the lower left corner.
 */
final class PptxLayoutTest extends TestCase
{
    use QpdfAssertions;

    private const LAYOUT_PARTS = [
        'ppt/slides/_rels/slide1.xml.rels' => ['rId1' => 'slideLayout|../slideLayouts/slideLayout1.xml'],
        'ppt/slideLayouts/_rels/slideLayout1.xml.rels' => ['rId1' => 'slideMaster|../slideMasters/slideMaster1.xml'],
        'ppt/slideMasters/_rels/slideMaster1.xml.rels' => ['rId1' => 'theme|../theme/theme1.xml'],
    ];

    public function testSlidesComeFromTheRelationshipsInPresentationOrder(): void
    {
        $file = OfficeFile::pptx([self::shape('first', 0, 0), self::shape('second', 0, 0), self::shape('0', 0, 0)]);

        self::assertSame(['first', 'second', '0'], self::read(self::create()->toPdfDocument($file)));
        self::assertSame(['second'], self::read(self::create()->setSlides([2])->toPdfDocument($file)));

        $this->expectException(\InvalidArgumentException::class);
        self::create()->setSlides([4])->toPdfDocument($file);
    }

    public function testSlideSizeIsUsedForTheScale(): void
    {
        // 960 x 540 points on a page with space for 720 x 540
        $file = OfficeFile::pptx([self::shape('x', 0, 0)], [], '<p:sldSz cx="12192000" cy="6858000"/>');
        $content = self::create()->toPdfDocument($file)->getPages()[0]?->getRenderedContent() ?? '';

        self::assertStringContainsString("0.7500 0.0000 0.0000 0.7500 36.0000 103.5000 cm\n", $content);
        self::assertStringContainsString("0.0000 0.0000 960.0000 540.0000 re\nW\nn\n", $content);
    }

    public function testPositionSizeAndColor(): void
    {
        $pdf = self::convert(self::shape('text', 100, 200, '<a:rPr sz="2400" b="1"><a:solidFill><a:srgbClr val="FF8000"/></a:solidFill></a:rPr>'));
        $text = DrawnText::find($pdf, 'text');

        self::assertEqualsWithDelta(107.2, $text->x, 0.01);
        self::assertEqualsWithDelta(540 - 200 - 3.6 - 24, $text->y, 6);
        self::assertSame(['Helvetica-Bold', 24.0], [$text->font, $text->size]);
        self::assertStringStartsWith('1.0000 0.5020 0.0', $text->color);
        self::assertQpdfAccepts($pdf->render());
    }

    public function testInvalidValuesAreIgnored(): void
    {
        $pdf = self::convert(self::shape('text', 0, 0, '<a:rPr sz="-5" baseline="x"><a:solidFill><a:srgbClr val="zz(0)"/></a:solidFill></a:rPr>'));

        self::assertStringStartsWith('0.0000 0.0000 0.0', DrawnText::find($pdf, 'text')->color);
    }

    public function testTextWrapsInsideItsShape(): void
    {
        $pdf = self::convert(self::shape(trim(str_repeat('word ', 30)), 100, 100, '', 150));
        $texts = DrawnText::read($pdf)[0];

        self::assertGreaterThan(3, count($texts));
        foreach ($texts as $text) {
            self::assertEqualsWithDelta(107.2, $text->x, 0.01);
            self::assertLessThan(30, strlen($text->text));
        }
    }

    public function testPlaceholdersGetPositionAndFormatFromLayoutAndMaster(): void
    {
        $slide = self::placeholder('Title text', 'type="title"') . self::placeholder('Body text', 'idx="1"');
        $layout = self::placeholder('CLICK', 'type="title"') . self::placeholder('CLICK', 'idx="1"', self::xfrm(50, 300, 600, 100));
        $master = self::placeholder('CLICK', 'type="title"', self::xfrm(50, 30, 600, 100)) . self::placeholder('CLICK', 'type="body" idx="1"')
            . self::shape('LOGO', 600, 500);
        $styles = '<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1"/><p:txStyles>'
            . '<p:titleStyle><a:lvl1pPr algn="ctr"><a:defRPr sz="4000"><a:solidFill><a:schemeClr val="accent1"/></a:solidFill></a:defRPr></a:lvl1pPr></p:titleStyle>'
            . '<p:bodyStyle><a:lvl1pPr marL="254000" indent="-254000"><a:buChar char="x"/><a:defRPr sz="2000"/></a:lvl1pPr></p:bodyStyle></p:txStyles>';
        $background = '<p:bg><p:bgPr><a:solidFill><a:schemeClr val="bg2"/></a:solidFill></p:bgPr></p:bg>';
        $pdf = self::create()->toPdfDocument(OfficeFile::pptx([$slide], [
            'ppt/slideLayouts/slideLayout1.xml' => OfficeFile::slide($layout, 'sldLayout'),
            'ppt/slideMasters/slideMaster1.xml' => OfficeFile::slide($master, 'sldMaster', $background, $styles),
            'ppt/theme/theme1.xml' => '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:themeElements><a:clrScheme>'
                . '<a:lt2><a:srgbClr val="FFFF00"/></a:lt2><a:accent1><a:srgbClr val="0000FF"/></a:accent1></a:clrScheme></a:themeElements></a:theme>',
            ...array_map(OfficeFile::relationships(...), self::LAYOUT_PARTS),
        ]));

        self::assertSame(["LOGO|Title text|\u{2022}|Body text"], self::read($pdf));
        $title = DrawnText::find($pdf, 'Title');
        self::assertSame(40.0, $title->size);
        self::assertGreaterThan(150, $title->x);
        self::assertEqualsWithDelta(470, $title->y, 15);
        self::assertStringStartsWith('0.0000 0.0000 1.0', $title->color);
        $body = DrawnText::find($pdf, 'Body');
        self::assertSame(20.0, $body->size);
        self::assertEqualsWithDelta(77.2, $body->x, 0.01);
        self::assertEqualsWithDelta(215, $body->y, 15);
        self::assertStringContainsString("1.0000 1.0000 0.0000 rg\n0.0000 0.0000 720.0000 540.0000 re", $pdf->getPages()[0]?->getRenderedContent() ?? '');
    }

    public function testTextInEllipse(): void
    {
        $shape = str_replace('</a:xfrm>', '</a:xfrm><a:prstGeom prst="ellipse"/>', self::shape('round', 100, 0));

        self::assertEqualsWithDelta(100 + 300 * 0.14645 + 7.2, DrawnText::find(self::convert($shape), 'round')->x, 0.01);
    }

    public function testGroupTransformation(): void
    {
        $group = '<p:grpSp><p:grpSpPr><a:xfrm><a:off x="1270000" y="1270000"/><a:ext cx="2540000" cy="2540000"/>'
            . '<a:chOff x="0" y="0"/><a:chExt cx="1270000" cy="1270000"/></a:xfrm></p:grpSpPr>' . self::shape('inside', 50, 0) . '</p:grpSp>';

        self::assertEqualsWithDelta(207.2, DrawnText::find(self::convert($group), 'inside')->x, 0.01);
    }

    public function testBreaksFieldsAndNumbers(): void
    {
        $paragraph = static fn(string $text): string => "<a:p><a:pPr marL=\"254000\" indent=\"-254000\"><a:buAutoNum type=\"arabicPeriod\"/></a:pPr>$text</a:p>";
        $shape = '<p:sp><p:spPr>' . self::xfrm(0, 0, 500, 300) . '</p:spPr><p:txBody><a:bodyPr/>'
            . $paragraph('<a:r><a:t>a</a:t></a:r><a:br/><a:r><a:t>b</a:t></a:r>')
            . $paragraph('<a:fld type="slidenum"><a:t>99</a:t></a:fld>') . '</p:txBody></p:sp>';

        // Markers are drawn before the lines
        self::assertSame(['1.|2.|a|b|1'], self::read(self::convert($shape)));
    }

    public function testTableCells(): void
    {
        $cell = static fn(string $text): string => "<a:tc><a:txBody><a:p><a:r><a:t>$text</a:t></a:r></a:p></a:txBody></a:tc>";
        $table = '<p:graphicFrame><p:xfrm><a:off x="1270000" y="0"/><a:ext cx="2540000" cy="1270000"/></p:xfrm><a:graphic><a:graphicData><a:tbl>'
            . '<a:tblGrid><a:gridCol w="1270000"/><a:gridCol w="1270000"/></a:tblGrid>'
            . '<a:tr h="635000">' . $cell('a') . $cell('b') . '</a:tr><a:tr h="635000">' . $cell('c') . $cell('d') . '</a:tr></a:tbl></a:graphicData></a:graphic></p:graphicFrame>';
        $pdf = self::convert($table);

        self::assertEqualsWithDelta(100, DrawnText::find($pdf, 'b')->x - DrawnText::find($pdf, 'a')->x, 0.01);
        self::assertEqualsWithDelta(50, DrawnText::find($pdf, 'b')->y - DrawnText::find($pdf, 'd')->y, 0.01);
    }

    public function testPicture(): void
    {
        $picture = '<p:pic><p:blipFill><a:blip r:embed="rId9"/></p:blipFill><p:spPr>' . self::xfrm(10, 20, 100, 50) . '</p:spPr></p:pic>';
        $file = OfficeFile::pptx([$picture], [
            'ppt/media/i.png' => HtmlImageTest::createPng(),
            'ppt/slides/_rels/slide1.xml.rels' => OfficeFile::relationships(['rId9' => 'image|../media/i.png']),
        ]);
        $pdf = self::create()->toPdfDocument($file);

        self::assertStringContainsString('100.0000 0.0000 0.0000 50.0000 10.0000 470.0000 cm', $pdf->getPages()[0]?->getRenderedContent() ?? '');
        self::assertQpdfAccepts($pdf->render());
    }

    public function testBackgroundPictureIsBehindShapesOfTheMaster(): void
    {
        $background = '<p:bg><p:bgPr><a:blipFill><a:blip r:embed="rId9"/></a:blipFill></p:bgPr></p:bg>';
        $pdf = self::create()->toPdfDocument(OfficeFile::pptx([''], [
            'ppt/media/i.png' => HtmlImageTest::createPng(),
            'ppt/slideMasters/slideMaster1.xml' => OfficeFile::slide(self::shape('LOGO', 0, 0), 'sldMaster'),
            'ppt/slideLayouts/slideLayout1.xml' => OfficeFile::slide('', 'sldLayout'),
            'ppt/slides/slide1.xml' => OfficeFile::slide(self::shape('text', 0, 0), 'sld', $background),
            ...array_map(OfficeFile::relationships(...), self::LAYOUT_PARTS),
            'ppt/slides/_rels/slide1.xml.rels' => OfficeFile::relationships([
                'rId1' => 'slideLayout|../slideLayouts/slideLayout1.xml',
                'rId9' => 'image|../media/i.png',
            ]),
        ]));

        self::assertMatchesRegularExpression('/ Do\b.*LOGO.*text/s', $pdf->getPages()[0]?->getRenderedContent() ?? '');
    }

    public function testManyPlaceholdersAndShapes(): void
    {
        $placeholders = str_repeat(self::placeholder('x', 'idx="1"'), 5000);
        $parts = [
            'ppt/slideMasters/slideMaster1.xml' => OfficeFile::slide(str_repeat('<p:sp/>', 50_000), 'sldMaster'),
            'ppt/slideLayouts/slideLayout1.xml' => OfficeFile::slide(str_repeat(self::placeholder('x', 'idx="2"'), 5000), 'sldLayout'),
            ...array_map(OfficeFile::relationships(...), self::LAYOUT_PARTS),
            'ppt/slides/_rels/slide2.xml.rels' => OfficeFile::relationships(['rId1' => 'slideLayout|../slideLayouts/slideLayout1.xml']),
        ];

        $start = microtime(true);
        self::create()->toPdfDocument(OfficeFile::pptx([$placeholders], $parts));
        self::assertLessThan(10, microtime(true) - $start);

        $this->expectException(ConversionException::class);
        self::create()->toPdfDocument(OfficeFile::pptx(['', ''], $parts));
    }

    public function testHandoutMode(): void
    {
        $file = OfficeFile::pptx(array_map(static fn(int $number): string => self::shape("slide $number", 0, 0), range(1, 5)));
        $pages = self::read(self::create()->setHandoutMode(4)->setPageSize(PageSize::a4())->toPdfDocument($file));

        self::assertSame(['slide 1|slide 2|slide 3|slide 4', 'slide 5'], $pages);
    }

    public function testLimits(): void
    {
        $file = OfficeFile::pptx([self::shape('first', 0, 0), self::shape('second', 0, 0)]);
        foreach ([new OfficeLimits(maxPages: 1), new OfficeLimits(maxTextBytes: 8)] as $limits) {
            try {
                self::create()->setLimits($limits)->toPdfDocument($file);
                self::fail('The limit has no effect');
            } catch (ConversionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private static function create(): PptxToPdfConverter
    {
        return PptxToPdfConverter::create()->includeSlideNumbers(false);
    }

    private static function convert(string $shapes): PdfDocument
    {
        return self::create()->toPdfDocument(OfficeFile::pptx([$shapes]));
    }

    /**
     * @return list<string>
     */
    private static function read(PdfDocument $pdf): array
    {
        return DrawnText::readStrings($pdf);
    }

    private static function shape(string $text, int $x, int $y, string $format = '', int $width = 300): string
    {
        return '<p:sp><p:spPr>' . self::xfrm($x, $y, $width, 50) . "</p:spPr><p:txBody><a:bodyPr/><a:p><a:r>$format<a:t>$text</a:t></a:r></a:p></p:txBody></p:sp>";
    }

    private static function placeholder(string $text, string $attributes, string $xfrm = ''): string
    {
        return "<p:sp><p:nvSpPr><p:nvPr><p:ph $attributes/></p:nvPr></p:nvSpPr><p:spPr>$xfrm</p:spPr>"
            . "<p:txBody><a:bodyPr/><a:p><a:r><a:t>$text</a:t></a:r></a:p></p:txBody></p:sp>";
    }

    private static function xfrm(int $x, int $y, int $width, int $height): string
    {
        return '<a:xfrm><a:off x="' . $x * 12700 . '" y="' . $y * 12700 . '"/><a:ext cx="' . $width * 12700 . '" cy="' . $height * 12700 . '"/></a:xfrm>';
    }
}
