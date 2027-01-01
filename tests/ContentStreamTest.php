<?php

declare(strict_types=1);

namespace PdfLib\Tests;

use PdfLib\Color\RgbColor;
use PdfLib\Content\ContentStream;
use PdfLib\Font\Type1Font;
use PdfLib\Font\TrueTypeFont;
use PdfLib\Color\GrayColor;
use PdfLib\Color\CmykColor;
use PdfLib\Color\ColorFactory;
use PdfLib\Content\Graphics\Path;
use PdfLib\Tests\Font\FontBuilder;
use PHPUnit\Framework\TestCase;

class ContentStreamTest extends TestCase
{
    public function testEmptyContentStream(): void
    {
        $stream = new ContentStream();

        $this->assertSame('', $stream->toString());
    }

    public function testGraphicsStateSave(): void
    {
        $stream = new ContentStream();
        $stream->saveState();

        $this->assertStringContainsString('q', $stream->toString());
    }

    public function testGraphicsStateRestore(): void
    {
        $stream = new ContentStream();
        $stream->saveState();
        $stream->restoreState();

        $content = $stream->toString();
        $this->assertStringContainsString('q', $content);
        $this->assertStringContainsString('Q', $content);
    }

    public function testMoveTo(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(100, 200);

        $this->assertStringContainsString('100', $stream->toString());
        $this->assertStringContainsString('200', $stream->toString());
        $this->assertStringContainsString('m', $stream->toString());
    }

    public function testLineTo(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(0, 0);
        $stream->lineTo(100, 100);

        $this->assertStringContainsString('l', $stream->toString());
    }

    public function testCurveTo(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(0, 0);
        $stream->curveTo(10, 20, 30, 40, 50, 60);

        $this->assertStringContainsString('c', $stream->toString());
    }

    public function testClosePath(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(0, 0);
        $stream->lineTo(100, 0);
        $stream->lineTo(100, 100);
        $stream->closePath();

        $this->assertStringContainsString('h', $stream->toString());
    }

    public function testStroke(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(0, 0);
        $stream->lineTo(100, 100);
        $stream->stroke();

        $this->assertStringContainsString('S', $stream->toString());
    }

    public function testFill(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(0, 0);
        $stream->lineTo(100, 0);
        $stream->lineTo(50, 100);
        $stream->fill();

        $this->assertStringContainsString('f', $stream->toString());
    }

    public function testFillAndStroke(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(0, 0);
        $stream->lineTo(100, 0);
        $stream->lineTo(50, 100);
        $stream->fillAndStroke();

        $this->assertStringContainsString('B', $stream->toString());
    }

    public function testSetStrokeColor(): void
    {
        $stream = new ContentStream();
        $stream->setStrokeColor(RgbColor::red());

        $this->assertStringContainsString('RG', $stream->toString());
    }

    public function testSetFillColor(): void
    {
        $stream = new ContentStream();
        $stream->setFillColor(RgbColor::blue());

        $this->assertStringContainsString('rg', $stream->toString());
    }

    public function testSetLineWidth(): void
    {
        $stream = new ContentStream();
        $stream->setLineWidth(2.5);

        $content = $stream->toString();
        $this->assertStringContainsString('2.5', $content);
        $this->assertStringContainsString('w', $content);
    }

    public function testSetLineCap(): void
    {
        $stream = new ContentStream();
        $stream->setLineCap(1);

        $this->assertStringContainsString('1 J', $stream->toString());
    }

    public function testSetLineJoin(): void
    {
        $stream = new ContentStream();
        $stream->setLineJoin(2);

        $this->assertStringContainsString('2 j', $stream->toString());
    }

    public function testSetDashPattern(): void
    {
        $stream = new ContentStream();
        $stream->setDashPattern([3.0, 2.0], 0);

        $this->assertStringContainsString('[3.0000 2.0000] 0.0000 d', $stream->toString());
    }

    public function testRectangle(): void
    {
        $stream = new ContentStream();
        $stream->rectangle(10, 20, 100, 50);

        $content = $stream->toString();
        $this->assertStringContainsString('10', $content);
        $this->assertStringContainsString('20', $content);
        $this->assertStringContainsString('100', $content);
        $this->assertStringContainsString('50', $content);
        $this->assertStringContainsString('re', $content);
    }

    public function testBeginText(): void
    {
        $stream = new ContentStream();
        $stream->beginText();

        $this->assertStringContainsString('BT', $stream->toString());
    }

    public function testEndText(): void
    {
        $stream = new ContentStream();
        $stream->beginText();
        $stream->endText();

        $content = $stream->toString();
        $this->assertStringContainsString('BT', $content);
        $this->assertStringContainsString('ET', $content);
    }

    public function testSetFont(): void
    {
        $stream = new ContentStream();
        $stream->setFont('F1', 12);

        $content = $stream->toString();
        $this->assertStringContainsString('/F1', $content);
        $this->assertStringContainsString('12', $content);
        $this->assertStringContainsString('Tf', $content);
    }

    public function testMoveTextPosition(): void
    {
        $stream = new ContentStream();
        $stream->beginText();
        $stream->moveTextPosition(100, 200);

        $content = $stream->toString();
        $this->assertStringContainsString('100', $content);
        $this->assertStringContainsString('200', $content);
        $this->assertStringContainsString('Td', $content);
    }

    public function testShowText(): void
    {
        $stream = new ContentStream();
        $stream->beginText();
        $stream->setFont('F1', 12);
        $stream->showText('Hello World');
        $stream->endText();

        $content = $stream->toString();
        $this->assertStringContainsString('Hello World', $content);
        $this->assertStringContainsString('Tj', $content);
    }

    public function testSetTextMatrix(): void
    {
        $stream = new ContentStream();
        $stream->beginText();
        $stream->setTextMatrix(1, 0, 0, 1, 100, 200);

        $this->assertStringContainsString('Tm', $stream->toString());
    }

    public function testSetCharacterSpacing(): void
    {
        $stream = new ContentStream();
        $stream->beginText();
        $stream->setCharacterSpacing(0.5);

        $this->assertStringContainsString('Tc', $stream->toString());
    }

    public function testSetWordSpacing(): void
    {
        $stream = new ContentStream();
        $stream->beginText();
        $stream->setWordSpacing(1.5);

        $this->assertStringContainsString('Tw', $stream->toString());
    }

    public function testTransformMatrix(): void
    {
        $stream = new ContentStream();
        $stream->transform(1, 0, 0, 1, 50, 50);

        $this->assertStringContainsString('cm', $stream->toString());
    }

    public function testDrawXObject(): void
    {
        $stream = new ContentStream();
        $stream->drawXObject('Im1');

        $this->assertStringContainsString('/Im1 Do', $stream->toString());
    }

    public function testRegisterFont(): void
    {
        $stream = new ContentStream();
        $font = Type1Font::helvetica();
        $name = $stream->registerFont($font);

        $this->assertStringStartsWith('F', $name);

        $fonts = $stream->getFonts();
        $this->assertArrayHasKey($name, $fonts);
        $this->assertSame($font, $fonts[$name]);
    }

    public function testFluentInterface(): void
    {
        $stream = new ContentStream();

        $result = $stream
            ->saveState()
            ->setStrokeColor(RgbColor::black())
            ->setLineWidth(1)
            ->moveTo(0, 0)
            ->lineTo(100, 100)
            ->stroke()
            ->restoreState();

        $this->assertSame($stream, $result);
    }

    public function testGetBytes(): void
    {
        $stream = new ContentStream();
        $stream->moveTo(100, 100);

        $this->assertSame($stream->toString(), $stream->getBytes());
    }

    public function testEllipse(): void
    {
        $stream = new ContentStream();
        $stream->ellipse(50, 50, 30, 20);

        $content = $stream->toString();
        // Ellipse uses curveTo commands
        $this->assertStringContainsString('c', $content);
    }

    public function testCircle(): void
    {
        $stream = new ContentStream();
        $stream->circle(50, 50, 25);

        $content = $stream->toString();
        $this->assertStringContainsString('c', $content);
    }

    public function testLine(): void
    {
        $stream = new ContentStream();
        $stream->line(0, 0, 100, 100);

        $content = $stream->toString();
        $this->assertStringContainsString('m', $content);
        $this->assertStringContainsString('l', $content);
        $this->assertStringContainsString('S', $content);
    }

    public function testTextConvenience(): void
    {
        $stream = new ContentStream();
        $stream->text('Hello', 100, 200);

        $content = $stream->toString();
        $this->assertStringContainsString('BT', $content);
        $this->assertStringContainsString('Hello', $content);
        $this->assertStringContainsString('ET', $content);
    }

    public function testClip(): void
    {
        $stream = new ContentStream();
        $stream->rectangle(0, 0, 100, 100);
        $stream->clip();
        $stream->endPath();

        $content = $stream->toString();
        $this->assertStringContainsString('W', $content);
        $this->assertStringContainsString('n', $content);
    }

    public function testTextIsEncodedForTheFont(): void
    {
        $stream = new ContentStream();
        $stream->setFont($stream->registerFont(Type1Font::helvetica()), 12)->showText('Café (€)');
        $this->assertStringContainsString("(Caf\xE9 \\(\x80\\)) Tj", $stream->toString());

        $stream = new ContentStream();
        $stream->setFont($stream->registerFont(Type1Font::symbol()), 12)->showTextOnNextLine('α');
        $this->assertStringContainsString("(a) '", $stream->toString());

        $font = TrueTypeFont::fromString((new FontBuilder())->build());
        $stream = new ContentStream();
        $stream->setFont($stream->registerFont($font), 12)
            ->showText('AÁ')
            ->showTextWithPositioning(['A', -120, 'Ж'])
            ->showTextOnNextLine('A');
        $this->assertStringContainsString('<00020004> Tj', $stream->toString());
        $this->assertStringContainsString('[<0002> -120.0000 <0006>] TJ', $stream->toString());
        $this->assertStringContainsString("<0002> '", $stream->toString());
    }

    public function testFontIsRestoredWithTheGraphicsState(): void
    {
        $embedded = TrueTypeFont::fromString((new FontBuilder())->build());
        $stream = new ContentStream();
        $stream->setFont($stream->registerFont(Type1Font::helvetica()), 12)
            ->saveState()
            ->setFont($stream->registerFont($embedded), 12)
            ->restoreState()
            ->showText('A');

        $this->assertStringEndsWith('(A) Tj', $stream->toString());
    }

    /**
     * The Tw operator has no effect on two-byte codes.
     */
    public function testWordSpacingOfEmbeddedFonts(): void
    {
        $font = TrueTypeFont::fromString((new FontBuilder())->build());
        $stream = new ContentStream();
        $stream->setFont($stream->registerFont($font), 10)->setWordSpacing(5)->showText('A Á A');

        $this->assertStringContainsString('[<00020001> -500.0000 <00040001> -500.0000 <0002>] TJ', $stream->toString());
    }

    public function testEveryEmbeddedFontHasItsOwnName(): void
    {
        $data = (new FontBuilder())->build();
        $first = TrueTypeFont::fromString($data);
        $second = TrueTypeFont::fromString($data);
        $stream = new ContentStream();

        $this->assertSame('F1', $stream->registerFont($first));
        $this->assertSame('F2', $stream->registerFont($second));
        $this->assertSame('F1', $stream->registerFont($first));
        $this->assertSame('F3', $stream->registerFont(Type1Font::helvetica()));
        $this->assertSame('F3', $stream->registerFont(Type1Font::helvetica()));
    }

    public function testRejectsInvalidUtf8(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ContentStream())->showText("\xFF");
    }

    public function testRejectsNumbersThatPdfCannotRepresent(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ContentStream())->moveTo(NAN, 0);
    }

    public function testResourceNamesAreEscaped(): void
    {
        $content = (new ContentStream())->setFont('A B/C', 1)->drawXObject("X\n(")->toString();

        $this->assertSame("/A#20B#2FC 1.0000 Tf\n/X#0A#28 Do", $content);
    }

    public function testNumbersDoNotDependOnTheLocale(): void
    {
        $previous = setlocale(LC_NUMERIC, '0');
        try {
            if (setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'fr_FR.UTF-8', 'id_ID.UTF-8') === false) {
                $this->markTestSkipped('No locale with a decimal comma is installed');
            }

            $stream = new ContentStream();
            $stream->setFillColor(new RgbColor(0.5, 0.25, 0))
                ->setStrokeColor(new RgbColor(0.5, 0.25, 0))
                ->setFillColor(new GrayColor(0.5))
                ->setStrokeColor(new CmykColor(0.5, 0, 0, 0))
                ->rectangle(1.5, 2, 3, 4)
                ->setDashPattern([1.5], 0.5)
                ->setFont('F1', 9.5);
        } finally {
            setlocale(LC_NUMERIC, (string) $previous);
        }

        $this->assertStringNotContainsString(',', $stream->toString());
        $this->assertStringContainsString('1.5000 2.0000 3.0000 4.0000 re', $stream->toString());
    }

    public function testBoundingBoxOfNegativeCoordinates(): void
    {
        $this->assertSame(
            ['x' => -50.0, 'y' => -60.0, 'width' => 40.0, 'height' => 40.0],
            Path::create()->moveTo(-50, -60)->lineTo(-10, -20)->getBoundingBox(),
        );
    }

    public function testArcWithoutAngleIsAPoint(): void
    {
        $this->assertCount(1, Path::create()->arc(0, 0, 5, 90, 90)->getOperations());
    }

    public function testColorsThatDoNotExistAreRejected(): void
    {
        $this->assertFalse(ColorFactory::isNamedColor('transparent'));
        foreach (['transparent', '#00000000', '#GG0000'] as $color) {
            try {
                ColorFactory::parse($color);
                $this->fail("Color was accepted: $color");
            } catch (\InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }
}
