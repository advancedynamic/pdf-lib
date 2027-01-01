<?php

declare(strict_types=1);

namespace PdfLib\Tests\Font;

use PdfLib\Content\ContentStream;
use PdfLib\Content\Text\TextBlock;
use PdfLib\Content\Text\TextStyle;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Font\FontException;
use PdfLib\Font\FontFactory;
use PdfLib\Font\TrueType\TrueTypeFile;
use PdfLib\Font\TrueTypeFont;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Tests\Support\TestOutput;
use PdfLib\Writer\PdfWriter;
use PHPUnit\Framework\TestCase;

final class TrueTypeFontTest extends TestCase
{
    use QpdfAssertions;

    public function testLoadsFontFromFile(): void
    {
        $path = TestOutput::directory('font') . '/tiny.ttf';
        file_put_contents($path, (new FontBuilder())->build());

        $font = FontFactory::fromFile($path);

        $this->assertInstanceOf(EmbeddableFont::class, $font);
        $this->assertSame('TinyTestFont', $font->getPostScriptName());
        $this->assertSame('Type0', $font->getType());
        $this->assertSame('Identity-H', $font->getEncoding());
        $this->assertTrue($font->isEmbedded());
        $this->assertSame(800, $font->getAscender());
        $this->assertSame(-200, $font->getDescender());
        $this->assertSame(1090, $font->getLineHeight());
        $this->assertSame(650, $font->getCapHeight());
        $this->assertSame(450, $font->getXHeight());
        $this->assertSame(-120, $font->getUnderlinePosition());
        $this->assertSame(60, $font->getUnderlineThickness());
        $this->assertSame([0, -200, 1000, 800], $font->getMetrics()->getBoundingBox());
        $this->assertTrue($font->getMetrics()->isItalic());
    }

    public function testRejectsMissingFilesAndStreamWrappers(): void
    {
        foreach (['/nonexistent/font.ttf', 'data:,x', 'http://127.0.0.1/a.ttf', 'php://memory', __DIR__] as $path) {
            try {
                FontFactory::fromFile($path);
                $this->fail("Path was accepted: $path");
            } catch (FontException $exception) {
                $this->assertStringContainsString('not found', $exception->getMessage());
            }
        }
    }

    public function testEncodesGlyphIndexes(): void
    {
        $font = $this->createFont();

        $this->assertSame('0002000100040006', bin2hex($font->encodeText('A ÁЖ')));
        $this->assertSame('', $font->encodeText(''));
        $this->assertSame('0000', bin2hex($font->encodeText('€')), 'missing characters are not dropped');
        $this->assertSame('00020001', bin2hex($font->encodeText("A\n")));
    }

    public function testCharactersWithTheSameGlyphHaveTheirOwnCode(): void
    {
        $font = $this->createFont();

        $this->assertSame('0001', bin2hex($font->encodeText(' ')));
        $alias = bin2hex($font->encodeText("\u{A0}"));
        $this->assertSame('0007', $alias);
        $this->assertSame('0006', bin2hex($font->encodeText('Ж')));
        $this->assertSame('0008', bin2hex($font->encodeText('א')));
        $this->assertSame("0001$alias", bin2hex($font->encodeText(" \u{A0}")), 'codes are stable');
    }

    public function testRejectsInvalidUtf8(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createFont()->encodeText("A\xC1");
    }

    public function testWidthsMatchTheEncodedGlyphs(): void
    {
        $font = $this->createFont();

        $this->assertSame(600, $font->getCharWidth('Á'));
        $this->assertSame(500, $font->getCharWidth('€'));
        $this->assertSame(0, $font->getCharWidth(''));
        $this->assertSame((600 + 250 + 600 + 700 + 500) * 10 / 1000, $font->getTextWidth('A ÁЖ€', 10));
        $this->assertTrue($font->hasCharacter('Ж'));
        $this->assertFalse($font->hasCharacter('€'));
        $this->assertFalse($font->hasCharacter(''));
    }

    public function testWidthsAreScaledToTheFontUnits(): void
    {
        $builder = new FontBuilder();
        $head = substr_replace($builder->getTable('head'), pack('n', 2048), 18, 2);
        $font = TrueTypeFont::fromString($builder->setTable('head', $head)->build());

        $this->assertSame(293, $font->getCharWidth('A'));
        $this->assertSame(391, $font->getAscender());
    }

    public function testSupportsCharactersOutsideTheBasicPlane(): void
    {
        $font = TrueTypeFont::fromString((new FontBuilder())->setFullCharacterMap([0x41 => 2, 0x1F600 => 6])->build());

        $this->assertSame('00020006', bin2hex($font->encodeText('A😀')));
        $this->assertFalse($font->hasCharacter('B'));

        $fontDictionary = $this->writeFont($font, $parser);
        $this->assertStringContainsString('<0006> <D83DDE00>', $this->readStream($parser, $fontDictionary->get('ToUnicode')));
    }

    public function testSupportsSymbolCharacterMaps(): void
    {
        $builder = new FontBuilder();
        $map = pack('n4', 4, 0, 0, 0) . pack('n', 0xF041) . pack('n', 0xFFFF) . "\0\0"
            . pack('n', 0xF041) . pack('n', 0xFFFF) . pack('n', (2 - 0xF041) & 0xFFFF) . pack('n', 1) . pack('n2', 0, 0);
        $builder->setTable('cmap', pack('nnnnN', 0, 1, 3, 0, 12) . pack('nnn', 4, 6 + strlen($map), 0) . $map);

        $font = TrueTypeFont::fromString($builder->build());

        $this->assertSame('00020002', bin2hex($font->encodeText('A') . $font->encodeText('A')));
    }

    public function testWritesCompositeFont(): void
    {
        $font = $this->createFont();
        $font->encodeText("ÁЖ \u{A0}");
        $dictionary = $this->writeFont($font, $parser);

        $this->assertSame('Type0', $dictionary->getSubtype());
        $this->assertSame('Identity-H', $dictionary->get('Encoding')?->getValue());
        $baseFont = $dictionary->get('BaseFont')?->getValue();
        $this->assertIsString($baseFont);
        $this->assertMatchesRegularExpression('/^[A-Z]{6}\+TinyTestFont$/D', $baseFont);

        $descendants = $dictionary->get('DescendantFonts');
        $this->assertInstanceOf(PdfArray::class, $descendants);
        $descendant = $this->resolve($parser, $descendants->get(0));
        $this->assertInstanceOf(PdfDictionary::class, $descendant);
        $this->assertSame('CIDFontType2', $descendant->getSubtype());
        $this->assertSame(
            '[0 [500 250] 4 [600] 6 [700 250]]',
            preg_replace('/\s+/', ' ', (string) $descendant->get('W')?->toPdfString()),
        );
        $this->assertSame(
            bin2hex(pack('n*', 0, 1, 0, 0, 4, 0, 6, 1)),
            bin2hex($this->readStream($parser, $descendant->get('CIDToGIDMap'))),
        );

        $descriptor = $this->resolve($parser, $descendant->get('FontDescriptor'));
        $this->assertInstanceOf(PdfDictionary::class, $descriptor);
        $this->assertSame($baseFont, $descriptor->get('FontName')?->getValue());
        $this->assertSame(-9.5, $descriptor->get('ItalicAngle')?->getValue());
        $this->assertSame('ff', bin2hex($this->readStream($parser, $descriptor->get('CIDSet'))));

        $map = $this->readStream($parser, $dictionary->get('ToUnicode'));
        foreach (['<0000> <FFFD>', '<0001> <0020>', '<0004> <00C1>', '<0006> <0416>', '<0007> <00A0>'] as $line) {
            $this->assertStringContainsString($line, $map);
        }
        $this->assertStringContainsString('5 beginbfchar', $map);
    }

    public function testCidSetIncludesComponentsBehindAllGlyphsOfTheText(): void
    {
        $font = TrueTypeFont::fromString((new FontBuilder())
            ->setGlyphs(['', '', '', '', FontBuilder::composite([6]), '', ''])->build());
        $font->encodeText("\u{C1}");
        $dictionary = $this->writeFont($font, $parser);

        $descendants = $dictionary->get('DescendantFonts');
        $this->assertInstanceOf(PdfArray::class, $descendants);
        $descendant = $this->resolve($parser, $descendants->get(0));
        $this->assertInstanceOf(PdfDictionary::class, $descendant);
        $descriptor = $this->resolve($parser, $descendant->get('FontDescriptor'));
        $this->assertInstanceOf(PdfDictionary::class, $descriptor);
        $this->assertSame('fe', bin2hex($this->readStream($parser, $descriptor->get('CIDSet'))));
    }

    public function testEmbedsOnlyUsedGlyphs(): void
    {
        $builder = new FontBuilder();
        $font = TrueTypeFont::fromString($builder->build());
        $font->encodeText('Á');
        $program = $this->readFontProgram($font);

        $subset = new TrueTypeFile($program);
        $source = new TrueTypeFile($builder->build());
        $this->assertSame(5, $subset->getGlyphCount(), 'glyphs after the last used one are cut off');
        foreach ([0, 2, 3, 4] as $glyph) {
            $this->assertNotSame('', $source->getGlyph($glyph));
            $this->assertSame($source->getGlyph($glyph), $subset->getGlyph($glyph), "glyph $glyph");
            $this->assertSame($source->getHorizontalMetrics($glyph), $subset->getHorizontalMetrics($glyph));
        }
        $this->assertSame('', $subset->getGlyph(1));
        $this->assertSame($builder->getTable('cvt '), $subset->getTable('cvt '));
    }

    /**
     * The sum of all words of a correct font file is a fixed number.
     */
    public function testSubsetHasValidChecksums(): void
    {
        $font = $this->createFont();
        $font->encodeText('A');
        $program = $this->readFontProgram($font);

        $words = unpack('N*', $program);
        $this->assertIsArray($words);
        $this->assertSame(0xB1B0AFBA, array_sum($words) & 0xFFFFFFFF);
    }

    public function testFontWithoutTextHasNotdefOnly(): void
    {
        $this->assertSame(1, (new TrueTypeFile($this->readFontProgram($this->createFont())))->getGlyphCount());
    }

    public function testFontCanBeWrittenTwice(): void
    {
        $font = $this->createFont();
        $font->encodeText('A');

        $this->assertSame($this->readFontProgram($font), $this->readFontProgram($font));
    }

    public function testTextCanBeExtracted(): void
    {
        $text = "AÁ ЖA";
        $font = $this->createFont();
        $content = new ContentStream();
        TextBlock::create($text, new TextStyle($font, 20))->setPosition(50, 700)->render($content);
        $pdf = FontDocument::render($content);

        $this->assertQpdfAccepts($pdf);
        $this->assertStringContainsString('<' . bin2hex($font->encodeText($text)) . '> Tj', $content->toString());

        exec('command -v pdftotext 2>/dev/null', $output, $status);
        if ($status === 0) {
            $path = TestOutput::directory('font') . '/text.pdf';
            file_put_contents($path, $pdf);
            $extracted = shell_exec('pdftotext -enc UTF-8 ' . escapeshellarg($path) . ' -');
            $this->assertSame($text, trim((string) $extracted, "\n\f"));
        }
    }

    public function testDictionaryIsNotAvailable(): void
    {
        $this->expectException(\LogicException::class);

        $this->createFont()->toDictionary();
    }

    /**
     * @dataProvider provideEmbeddingPermissions
     */
    public function testRespectsEmbeddingPermissions(int $fsType, bool $isAllowed): void
    {
        $data = (new FontBuilder())->setEmbeddingPermissions($fsType)->build();

        $this->assertSame($fsType, TrueTypeFont::fromString($data, true)->getEmbeddingPermissions());

        if (!$isAllowed) {
            $this->expectException(FontException::class);
            $this->expectExceptionMessage('license');
        }
        $this->assertSame($fsType, TrueTypeFont::fromString($data)->getEmbeddingPermissions());
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function provideEmbeddingPermissions(): iterable
    {
        yield 'installable' => [0x0000, true];
        yield 'restricted' => [0x0002, false];
        yield 'preview and print' => [0x0004, true];
        yield 'editable' => [0x0008, true];
        yield 'restricted and editable, old fonts' => [0x000A, true];
        yield 'no subsetting' => [0x0108, true];
        yield 'bitmap only' => [0x0200, false];
    }

    public function testEmbedsWholeFontIfSubsettingIsForbidden(): void
    {
        $data = (new FontBuilder())->setEmbeddingPermissions(0x0100)->build();
        $font = TrueTypeFont::fromString($data);
        $font->encodeText('A');

        $this->assertSame($data, $this->readFontProgram($font));
        $this->assertSame('TinyTestFont', $this->writeFont($font, $parser)->get('BaseFont')?->getValue());
    }

    /**
     * @dataProvider provideUnsupportedFonts
     */
    public function testRejectsUnsupportedFonts(string $data, string $message): void
    {
        $this->expectException(FontException::class);
        $this->expectExceptionMessage($message);

        $font = TrueTypeFont::fromString($data);
        $font->encodeText('AÁ');
        $font->writeTo(new PdfWriter());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnsupportedFonts(): iterable
    {
        $build = static fn(): FontBuilder => new FontBuilder();
        $replace = static fn(string $tag, int $offset, string $bytes): string => $build()
            ->setTable($tag, substr_replace($build()->getTable($tag), $bytes, $offset, strlen($bytes)))
            ->build();

        yield 'empty' => ['', 'not a TrueType font'];
        yield 'not a font' => [str_repeat('x', 100), 'not a TrueType font'];
        yield 'CFF outlines' => [$build()->setSignature('OTTO')->build(), 'CFF'];
        yield 'collection' => [$build()->setSignature('ttcf')->build(), 'collections'];
        yield 'web font' => [$build()->setSignature('wOF2')->build(), 'WOFF'];
        yield 'truncated directory' => [substr($build()->build(), 0, 60), 'directory is truncated'];
        yield 'truncated table' => [substr($build()->build(), 0, -40), 'exceeds the file'];
        yield 'missing character map' => [$build()->removeTable('cmap')->build(), 'no "cmap" table'];
        yield 'missing table' => [$build()->removeTable('hmtx')->build(), 'no "hmtx" table'];
        yield 'short head' => [$build()->setTable('head', str_repeat("\0", 10))->build(), 'too short'];
        yield 'zero units per em' => [$replace('head', 18, "\0\0"), 'units per em'];
        yield 'bad offset format' => [$replace('head', 50, "\0\x02"), 'offset format'];
        yield 'no glyphs' => [$replace('maxp', 4, "\0\0"), 'no glyphs'];
        yield 'too many glyphs' => [$replace('maxp', 4, "\xFF\xFF"), '"loca" is too short'];
        yield 'no metrics' => [$replace('hhea', 34, "\0\0"), 'horizontal metrics'];
        yield 'too many metrics' => [$replace('hhea', 34, "\0\xFF"), 'horizontal metrics'];
        yield 'glyph outside the table' => [$replace('loca', 6, "\xFF\xFF"), 'invalid outline'];
        yield 'glyph with negative size' => [$replace('loca', 6, "\0\0"), 'invalid outline'];
        yield 'no Unicode map' => [$replace('cmap', 4, "\0\x01"), 'character map'];
        yield 'huge group count' => [
            $build()->setTable('cmap', pack('nnnnN', 0, 1, 3, 10, 12) . pack('nnNNN', 12, 0, 16, 0, 0xFFFFFFFF))->build(),
            'too short',
        ];

        $glyphs = static fn(string $composite): string => $build()
            ->setGlyphs(['', '', $composite, $composite, FontBuilder::composite([2]), '', ''])
            ->build();
        yield 'glyph that contains itself' => [$glyphs(FontBuilder::composite([2])), 'contains itself'];
        yield 'glyph cycle' => [$glyphs(FontBuilder::composite([4])), 'contains itself'];
        yield 'missing component' => [$glyphs(FontBuilder::composite([500])), 'no glyph 500'];
        yield 'truncated composite' => [$glyphs(substr(FontBuilder::composite([0]), 0, 12)), 'truncated'];
    }

    public function testRejectsDeeplyNestedGlyphs(): void
    {
        $glyphs = ['', '', FontBuilder::composite([3])];
        for ($glyph = 3; $glyph < 60; $glyph++) {
            $glyphs[] = FontBuilder::composite([$glyph + 1]);
        }
        $glyphs[] = '';
        $builder = new FontBuilder();
        $builder->setGlyphs($glyphs)
            ->setWidths(array_fill(0, 61, 500))
            ->setTable('maxp', substr_replace($builder->getTable('maxp'), pack('n', 61), 4, 2));
        $font = TrueTypeFont::fromString($builder->build());
        $font->encodeText('A');

        $this->expectException(FontException::class);
        $this->expectExceptionMessage('nested too deeply');
        $font->writeTo(new PdfWriter());
    }

    /**
     * Damaged fonts may be refused or used, but must not cause PHP errors.
     */
    public function testSurvivesRandomDamage(): void
    {
        $data = (new FontBuilder())->build();
        mt_srand(7);
        $accepted = 0;
        for ($i = 0; $i < 1000; $i++) {
            $damaged = $data;
            for ($j = mt_rand(1, 4); $j > 0; $j--) {
                $damaged[mt_rand(4, strlen($data) - 1)] = chr(mt_rand(0, 255));
            }
            try {
                $font = TrueTypeFont::fromString($damaged, true);
                $font->encodeText('A ÁЖ€א');
                $font->writeTo(new PdfWriter());
                $accepted++;
            } catch (FontException) {
                // Refused
            }
        }

        $this->assertGreaterThan(0, $accepted);
        $this->assertLessThan(1000, $accepted);
    }

    private function createFont(): TrueTypeFont
    {
        return TrueTypeFont::fromString((new FontBuilder())->build());
    }

    /**
     * @param-out PdfParser $parser
     */
    private function writeFont(TrueTypeFont $font, ?PdfParser &$parser = null): PdfDictionary
    {
        $writer = new PdfWriter();
        $reference = $font->writeTo($writer);
        $writer->setCatalog(new PdfDictionary(['Font' => $reference]));
        $parser = PdfParser::parseString($writer->write());
        $dictionary = $parser->getObject($reference->getObjectNumber());
        $this->assertInstanceOf(PdfDictionary::class, $dictionary);

        return $dictionary;
    }

    private function readFontProgram(TrueTypeFont $font): string
    {
        $dictionary = $this->writeFont($font, $parser);
        $descendants = $dictionary->get('DescendantFonts');
        $this->assertInstanceOf(PdfArray::class, $descendants);
        $descendant = $this->resolve($parser, $descendants->get(0));
        $this->assertInstanceOf(PdfDictionary::class, $descendant);
        $descriptor = $this->resolve($parser, $descendant->get('FontDescriptor'));
        $this->assertInstanceOf(PdfDictionary::class, $descriptor);

        $stream = $this->resolve($parser, $descriptor->get('FontFile2'));
        $this->assertInstanceOf(PdfStream::class, $stream);
        $program = $this->readStream($parser, $stream);
        $this->assertSame(strlen($program), $stream->get('Length1')?->getValue());

        return $program;
    }

    private function readStream(PdfParser $parser, ?PdfObject $object): string
    {
        $stream = $this->resolve($parser, $object);
        $this->assertInstanceOf(PdfStream::class, $stream);

        return $parser->decodeStream($stream);
    }

    private function resolve(PdfParser $parser, ?PdfObject $object): ?PdfObject
    {
        return $object instanceof PdfReference ? $parser->getObject($object->getObjectNumber()) : $object;
    }
}
