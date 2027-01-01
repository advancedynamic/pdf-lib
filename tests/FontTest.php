<?php

declare(strict_types=1);

namespace PdfLib\Tests;

use PdfLib\Font\FontFactory;
use PdfLib\Font\Type1Font;
use PHPUnit\Framework\TestCase;

class FontTest extends TestCase
{
    public function testType1FontHelvetica(): void
    {
        $font = Type1Font::helvetica();

        $this->assertSame('Helvetica', $font->getName());
        $this->assertSame('Type1', $font->getType());
        $this->assertFalse($font->isEmbedded());
    }

    public function testType1FontTimes(): void
    {
        $font = Type1Font::timesRoman();

        $this->assertSame('Times-Roman', $font->getName());
        $this->assertSame('Type1', $font->getType());
    }

    public function testType1FontCourier(): void
    {
        $font = Type1Font::courier();

        $this->assertSame('Courier', $font->getName());
        $this->assertTrue($font->getMetrics()->isFixedPitch());
    }

    public function testFontMetrics(): void
    {
        $font = Type1Font::helvetica();
        $metrics = $font->getMetrics();

        $this->assertGreaterThan(0, $metrics->getAscender());
        $this->assertLessThan(0, $metrics->getDescender());
        $this->assertGreaterThan(0, $metrics->getCapHeight());
        $this->assertGreaterThan(0, $metrics->getXHeight());
    }

    public function testTextWidth(): void
    {
        $font = Type1Font::helvetica();
        $width = $font->getTextWidth('Hello', 12);

        $this->assertGreaterThan(0, $width);
    }

    public function testCharWidth(): void
    {
        $font = Type1Font::helvetica();
        $width = $font->getCharWidth('A');

        $this->assertGreaterThan(0, $width);
    }

    public function testCourierMonospace(): void
    {
        $font = Type1Font::courier();

        // All chars in Courier should have same width
        $widthA = $font->getCharWidth('A');
        $widthI = $font->getCharWidth('i');

        $this->assertSame($widthA, $widthI);
    }

    public function testFontToDictionary(): void
    {
        $font = Type1Font::helvetica();
        $dict = $font->toDictionary();

        $this->assertSame('Font', $dict->get('Type')->getValue());
        $this->assertSame('Type1', $dict->get('Subtype')->getValue());
        $this->assertSame('Helvetica', $dict->get('BaseFont')->getValue());
    }

    public function testFontFactoryCreate(): void
    {
        $font = FontFactory::create('Helvetica');
        $this->assertSame('Helvetica', $font->getName());

        $font = FontFactory::create('arial'); // alias
        $this->assertSame('Helvetica', $font->getName());
    }

    public function testFontFactoryIsAvailable(): void
    {
        $this->assertTrue(FontFactory::isAvailable('Helvetica'));
        $this->assertTrue(FontFactory::isAvailable('arial'));
        $this->assertTrue(FontFactory::isAvailable('Times-Roman'));
        $this->assertFalse(FontFactory::isAvailable('NonExistentFont'));
    }

    public function testStandardFontNames(): void
    {
        $names = FontFactory::getStandardFontNames();

        $this->assertContains('Helvetica', $names);
        $this->assertContains('Times-Roman', $names);
        $this->assertContains('Courier', $names);
        $this->assertContains('Symbol', $names);
        $this->assertContains('ZapfDingbats', $names);
        $this->assertCount(14, $names);
    }

    public function testFontBoldVariant(): void
    {
        $font = Type1Font::helveticaBold();
        $metrics = $font->getMetrics();

        $this->assertTrue($metrics->isForceBold());
    }

    public function testFontItalicVariant(): void
    {
        $font = Type1Font::helveticaOblique();
        $metrics = $font->getMetrics();

        $this->assertTrue($metrics->isItalic());
        $this->assertNotSame(0, $metrics->getItalicAngle());
    }

    public function testFontLineHeight(): void
    {
        $font = Type1Font::helvetica();
        $lineHeight = $font->getLineHeight();

        $this->assertGreaterThan($font->getAscender(), $lineHeight);
    }

    public function testHasCharacter(): void
    {
        $font = Type1Font::helvetica();

        $this->assertTrue($font->hasCharacter('A'));
        $this->assertTrue($font->hasCharacter('z'));
        $this->assertTrue($font->hasCharacter('0'));
        $this->assertTrue($font->hasCharacter(' '));
    }

    public function testStandardFontEncodesWinAnsi(): void
    {
        $font = Type1Font::helvetica();

        $this->assertSame("Caf\xE9 \x80 \x93\x94 \x96\xA0\xAD", $font->encodeText("Café € “” –\u{A0}\u{AD}"));
        $this->assertSame('a?b?c', $font->encodeText("aЖb😀c"));
        $this->assertSame('a b c d', $font->encodeText("a\tb\nc\r\nd"));
        $this->assertSame('?', $font->encodeText("\u{81}"), 'codes without a character are not used');
    }

    public function testStandardFontRejectsInvalidUtf8(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Type1Font::helvetica()->encodeText("Caf\xE9");
    }

    /**
     * Widths are those of the Adobe font metrics files.
     */
    public function testStandardFontMeasuresCharactersNotBytes(): void
    {
        $font = Type1Font::helvetica();

        $this->assertSame(556, $font->getCharWidth('é'));
        $this->assertSame(556, $font->getCharWidth('€'));
        $this->assertSame(1000, $font->getCharWidth('—'));
        $this->assertSame($font->getTextWidth('Cafe', 1000), $font->getTextWidth('Café', 1000));
        $this->assertSame((722 + 556 + 278 + 556) * 1.0, $font->getTextWidth('Café', 1000));
        $this->assertSame($font->getTextWidth('?', 10), $font->getTextWidth('Ж', 10), 'measured as encoded');
        $this->assertSame(0, $font->getCharWidth(''));

        $this->assertSame(980, Type1Font::timesRoman()->getCharWidth('™'));
        $this->assertSame(722, Type1Font::timesBold()->getCharWidth('Ä'));
        $this->assertSame(600, Type1Font::courier()->getCharWidth('ß'));
    }

    public function testHasCharacterChecksTheEncoding(): void
    {
        $font = Type1Font::helvetica();

        $this->assertTrue($font->hasCharacter('é'));
        $this->assertTrue($font->hasCharacter('€'));
        $this->assertFalse($font->hasCharacter('Ж'));
        $this->assertFalse($font->hasCharacter(''));
        $this->assertTrue(Type1Font::symbol()->hasCharacter('α'));
        $this->assertFalse(Type1Font::symbol()->hasCharacter('é'));
    }

    public function testSymbolicFontsUseTheirOwnEncoding(): void
    {
        $symbol = Type1Font::symbol();
        $this->assertSame('ab', $symbol->encodeText('αβ'));
        $this->assertSame('ab', $symbol->encodeText('ab'), 'codes can be given as ASCII');
        $this->assertSame("\xE5", $symbol->encodeText('∑'));
        $this->assertSame(631, $symbol->getCharWidth('α'));
        $this->assertSame('?', $symbol->encodeText('é'));

        $dingbats = Type1Font::zapfDingbats();
        $this->assertSame('4l', $dingbats->encodeText('✔●'));
        $this->assertSame('4', $dingbats->encodeText('4'));
        $this->assertSame(846, $dingbats->getCharWidth('✔'));
        $this->assertFalse($dingbats->toDictionary()->has('Encoding'));
    }

    public function testBoldVariant(): void
    {
        $this->assertSame('Helvetica-Bold', Type1Font::helvetica()->toBold()->getName());
        $this->assertSame('Times-BoldItalic', Type1Font::timesItalic()->toBold()->getName());
        $this->assertSame('Symbol', Type1Font::symbol()->toBold()->getName());
    }
}
