<?php

declare(strict_types=1);

namespace PdfLib\Font;

use PdfLib\Font\TrueType\TrueTypeFile;
use PdfLib\Font\TrueType\TrueTypeSubsetter;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Writer\PdfWriter;

/**
 * TrueType font that is embedded in the document.
 *
 * Written as a composite font (Type0 with a CIDFontType2 descendant) in the
 * Identity-H encoding, so any character of the font can be used. Only the used
 * glyphs are embedded. A ToUnicode map keeps the text searchable.
 *
 * Text is set character by character: there is no kerning, no ligatures, no
 * contextual shaping and no reordering of right-to-left text.
 *
 * @example
 * ```php
 * $font = FontFactory::fromFile('/path/to/font.ttf');
 * $style = new TextStyle($font, 12);
 * ```
 */
final class TrueTypeFont implements EmbeddableFont
{
    private const EMBEDDING_RESTRICTED = 0x0002;
    private const EMBEDDING_LEVEL_MASK = 0x000E;
    private const EMBEDDING_NO_SUBSET = 0x0100;
    private const EMBEDDING_BITMAP_ONLY = 0x0200;

    private readonly TrueTypeFile $file;
    private readonly string $name;
    private readonly FontMetrics $metrics;

    /** Value of the "OS/2" field fsType, 0 if the font has none */
    private readonly int $embeddingPermissions;

    /** @var array<int, array{cid: int, glyph: int}> Assigned codes by code point */
    private array $codes = [];

    /** @var array<int, array{glyph: int, codePoint: int}> Recorded characters by CID */
    private array $used = [];

    /** @var array<int, int> Code points that own the CID equal to their glyph */
    private array $glyphOwners = [];

    private int $nextAlias;

    private function __construct(string $data, bool $ignoreEmbeddingRestrictions)
    {
        $this->file = new TrueTypeFile($data);
        $this->nextAlias = $this->file->getGlyphCount();
        $this->embeddingPermissions = $this->file->getTableLength('OS/2') >= 10
            ? $this->file->readUnsigned('OS/2', 8, 2)
            : 0;
        $this->name = $this->readPostScriptName();

        if (!$ignoreEmbeddingRestrictions) {
            $this->assertEmbeddingAllowed();
        }

        $this->metrics = $this->readMetrics();
    }

    /**
     * Load a font from a TTF file.
     *
     * @param bool $ignoreEmbeddingRestrictions Accept a font whose license bits
     *                                          (OS/2 fsType) forbid embedding.
     *                                          Only for a font that you have a
     *                                          separate permission to embed.
     *
     * @throws FontException if the font cannot be read, is not supported or
     *                       must not be embedded
     */
    public static function fromFile(string $path, bool $ignoreEmbeddingRestrictions = false): self
    {
        if (preg_match('/^[a-z][a-z0-9+.-]+:/i', $path) === 1 || !is_file($path)) {
            throw new FontException("Font file not found: $path");
        }

        $data = @file_get_contents($path, false, null, 0, TrueTypeFile::MAX_FILE_SIZE + 1);
        if ($data === false) {
            throw new FontException("Could not read font file: $path");
        }

        return new self($data, $ignoreEmbeddingRestrictions);
    }

    /**
     * Load a font from the contents of a TTF file.
     *
     * @param bool $ignoreEmbeddingRestrictions See fromFile()
     *
     * @throws FontException if the font is damaged, not supported or must not
     *                       be embedded
     */
    public static function fromString(string $data, bool $ignoreEmbeddingRestrictions = false): self
    {
        return new self($data, $ignoreEmbeddingRestrictions);
    }

    public function encodeText(string $utf8): string
    {
        $encoded = '';
        foreach (Utf8::codePoints($utf8) as $codePoint) {
            $code = $this->assignCode($codePoint);
            $this->used[$code['cid']] ??= ['glyph' => $code['glyph'], 'codePoint' => $codePoint];
            $encoded .= pack('n', $code['cid']);
        }

        return $encoded;
    }

    public function writeTo(PdfWriter $writer): PdfReference
    {
        $used = $this->used + [0 => ['glyph' => 0, 'codePoint' => 0xFFFD]];
        ksort($used);

        $mustEmbedAll = ($this->embeddingPermissions & self::EMBEDDING_NO_SUBSET) !== 0;
        if ($mustEmbedAll) {
            $program = $this->file->getData();
            $baseFont = $this->name;
        } else {
            $glyphs = array_values(array_unique(array_column($used, 'glyph')));
            $program = (new TrueTypeSubsetter($this->file))->createSubset($glyphs);
            $baseFont = $this->createSubsetTag($used) . '+' . $this->name;
        }

        $streams = $writer->getStreamWriter();
        $programReference = $writer->addObject($streams->createStream($program, new PdfDictionary([
            'Length1' => PdfNumber::int(strlen($program)),
        ])));

        $descriptor = new PdfDictionary([
            'Type' => PdfName::create('FontDescriptor'),
            'FontName' => PdfName::create($baseFont),
            'Flags' => PdfNumber::int($this->metrics->getFlags()),
            'FontBBox' => PdfArray::fromValues($this->metrics->getBoundingBox()),
            'ItalicAngle' => PdfNumber::create($this->readItalicAngle()),
            'Ascent' => PdfNumber::int($this->metrics->getAscender()),
            'Descent' => PdfNumber::int($this->metrics->getDescender()),
            'CapHeight' => PdfNumber::int($this->metrics->getCapHeight()),
            'XHeight' => PdfNumber::int($this->metrics->getXHeight()),
            'StemV' => PdfNumber::int($this->metrics->getStemV()),
            'FontFile2' => $programReference,
        ]);
        if (!$mustEmbedAll) {
            // Required by PDF/A-1. The subset has an entry for every lower glyph, and the
            // components of a glyph can be higher than all glyphs of the text.
            $highest = max([...array_keys($used), ...$this->file->addComponents(array_column($used, 'glyph'))]);
            $set = str_repeat("\xFF", intdiv($highest, 8) + 1);
            $set[-1] = chr(0xFF00 >> ($highest % 8 + 1) & 0xFF);
            $descriptor->set('CIDSet', $writer->addObject($streams->createStream($set)));
        }

        $hasAliases = max(array_keys($used)) >= $this->file->getGlyphCount();
        $descendant = $writer->addObject(new PdfDictionary([
            'Type' => PdfName::create('Font'),
            'Subtype' => PdfName::create('CIDFontType2'),
            'BaseFont' => PdfName::create($baseFont),
            'CIDSystemInfo' => new PdfDictionary([
                'Registry' => PdfString::literal('Adobe'),
                'Ordering' => PdfString::literal('Identity'),
                'Supplement' => PdfNumber::int(0),
            ]),
            'FontDescriptor' => $writer->addObject($descriptor),
            'DW' => PdfNumber::int($this->getGlyphWidth(0)),
            'W' => $this->createWidths($used),
            'CIDToGIDMap' => $hasAliases
                ? $writer->addObject($streams->createStream($this->createGlyphMap($used)))
                : PdfName::create('Identity'),
        ]));

        return $writer->addObject(new PdfDictionary([
            'Type' => PdfName::create('Font'),
            'Subtype' => PdfName::create('Type0'),
            'BaseFont' => PdfName::create($baseFont),
            'Encoding' => PdfName::create('Identity-H'),
            'DescendantFonts' => new PdfArray([$descendant]),
            'ToUnicode' => $writer->addObject($streams->createStream($this->createUnicodeMap($used))),
        ]));
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPostScriptName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return 'Type0';
    }

    public function getEncoding(): string
    {
        return 'Identity-H';
    }

    public function isEmbedded(): bool
    {
        return true;
    }

    /**
     * Get the license bits of the font (OS/2 fsType).
     */
    public function getEmbeddingPermissions(): int
    {
        return $this->embeddingPermissions;
    }

    /**
     * Check if the font has a glyph for the first character of a UTF-8 string.
     */
    public function hasCharacter(string $char): bool
    {
        $codePoint = Utf8::codePoints($char)[0] ?? null;

        return $codePoint !== null && $this->file->getGlyphIndex($codePoint) !== 0;
    }

    public function getTextWidth(string $text, float $fontSize): float
    {
        $width = 0;
        foreach (Utf8::codePoints($text) as $codePoint) {
            $width += $this->getGlyphWidth($this->getGlyph($codePoint));
        }

        return ($width * $fontSize) / 1000;
    }

    /**
     * Get the width of the first character of a UTF-8 string.
     */
    public function getCharWidth(string $char): int
    {
        $codePoint = Utf8::codePoints($char)[0] ?? null;

        return $codePoint === null ? 0 : $this->getGlyphWidth($this->getGlyph($codePoint));
    }

    /**
     * Get the metrics, scaled to 1/1000 em.
     *
     * Widths are listed for the code points 32 to 255 only.
     */
    public function getMetrics(): FontMetrics
    {
        return $this->metrics;
    }

    public function getAscender(): int
    {
        return $this->metrics->getAscender();
    }

    public function getDescender(): int
    {
        return $this->metrics->getDescender();
    }

    public function getLineHeight(): int
    {
        return $this->metrics->getLineHeight();
    }

    public function getCapHeight(): int
    {
        return $this->metrics->getCapHeight();
    }

    public function getXHeight(): int
    {
        return $this->metrics->getXHeight();
    }

    public function getUnderlinePosition(): int
    {
        return $this->metrics->getUnderlinePosition();
    }

    public function getUnderlineThickness(): int
    {
        return $this->metrics->getUnderlineThickness();
    }

    /**
     * Not available, because an embedded font consists of several objects.
     *
     * @throws \LogicException always; use writeTo()
     */
    public function toDictionary(): PdfDictionary
    {
        throw new \LogicException('An embedded font consists of several objects, use writeTo()');
    }

    private function getGlyph(int $codePoint): int
    {
        return $this->codes[$codePoint]['glyph'] ?? $this->file->getGlyphIndex($codePoint);
    }

    /**
     * Get the character code (CID) of a code point.
     *
     * It is the glyph index, unless another code point already has that one.
     * Such characters get a code above the last glyph, so that each code has a
     * single meaning in the ToUnicode map.
     *
     * @return array{cid: int, glyph: int}
     */
    private function assignCode(int $codePoint): array
    {
        if (isset($this->codes[$codePoint])) {
            return $this->codes[$codePoint];
        }

        $glyph = $this->file->getGlyphIndex($codePoint);
        $cid = $glyph;
        if ($glyph !== 0) {
            $this->glyphOwners[$glyph] ??= $codePoint;
            if ($this->glyphOwners[$glyph] !== $codePoint && $this->nextAlias <= 0xFFFF) {
                $cid = $this->nextAlias++;
            }
        }

        return $this->codes[$codePoint] = ['cid' => $cid, 'glyph' => $glyph];
    }

    private function getGlyphWidth(int $glyph): int
    {
        return $this->scale($this->file->getHorizontalMetrics($glyph)[0]);
    }

    /**
     * Convert font units to 1/1000 em.
     */
    private function scale(int $value): int
    {
        return (int) round($value * 1000 / $this->file->getUnitsPerEm());
    }

    private function assertEmbeddingAllowed(): void
    {
        // Older fonts may set several levels, of which the least strict counts.
        if (($this->embeddingPermissions & self::EMBEDDING_LEVEL_MASK) === self::EMBEDDING_RESTRICTED) {
            throw new FontException("The license bits of font {$this->name} forbid embedding");
        }
        if (($this->embeddingPermissions & self::EMBEDDING_BITMAP_ONLY) !== 0) {
            throw new FontException("The license bits of font {$this->name} allow embedding of bitmaps only");
        }
    }

    private function readPostScriptName(): string
    {
        $name = $this->file->getName(6) ?? $this->file->getName(4) ?? '';
        $name = substr((string) preg_replace('~[^!-\~]|[\[\](){}<>/%]~', '', $name), 0, 63);

        return $name === '' ? 'EmbeddedFont' : $name;
    }

    private function readItalicAngle(): float
    {
        if ($this->file->getTableLength('post') < 8) {
            return 0.0;
        }

        return $this->file->readSigned('post', 4) + $this->file->readUnsigned('post', 6, 2) / 65536;
    }

    private function readMetrics(): FontMetrics
    {
        $file = $this->file;
        $hasStyle = $file->getTableLength('OS/2') >= 78;
        $hasHeights = $hasStyle && $file->readUnsigned('OS/2', 0, 2) >= 2 && $file->getTableLength('OS/2') >= 90;
        $hasPostScript = $file->getTableLength('post') >= 16;

        $ascender = $file->readSigned('hhea', 4);
        $capHeight = $hasHeights ? $file->readSigned('OS/2', 88) : 0;
        $xHeight = $hasHeights ? $file->readSigned('OS/2', 86) : 0;
        if ($capHeight <= 0) {
            $capHeight = $this->getCharacterTop('H') ?? $ascender;
        }
        if ($xHeight <= 0) {
            $xHeight = $this->getCharacterTop('x') ?? intdiv($capHeight * 2, 3);
        }

        $weight = $hasStyle ? max(1, min(1000, $file->readUnsigned('OS/2', 4, 2))) : 400;
        $italicAngle = $this->readItalicAngle();
        $familyClass = $hasStyle ? $file->readUnsigned('OS/2', 30, 2) >> 8 : 0;

        // The characters are not limited to the standard Latin set.
        $flags = 0x0004;
        $flags |= $hasPostScript && $file->readUnsigned('post', 12, 4) !== 0 ? 0x0001 : 0;
        $flags |= ($familyClass >= 1 && $familyClass <= 5) || $familyClass === 7 ? 0x0002 : 0;
        $flags |= $italicAngle !== 0.0 ? 0x0040 : 0;
        $flags |= $weight >= 700 ? 0x40000 : 0;

        $widths = [];
        foreach ([...range(0x20, 0x7E), ...range(0xA0, 0xFF)] as $codePoint) {
            $widths[$codePoint] = $this->getGlyphWidth($file->getGlyphIndex($codePoint));
        }

        // TrueType fonts do not state the stem width; this follows the weight.
        $stem = (int) round(50 + ($weight / 65) ** 2);

        return new FontMetrics(
            ascender: $this->scale($ascender),
            descender: $this->scale($file->readSigned('hhea', 6)),
            lineGap: $this->scale($file->readSigned('hhea', 8)),
            capHeight: $this->scale($capHeight),
            xHeight: $this->scale($xHeight),
            unitsPerEm: 1000,
            underlinePosition: $hasPostScript ? $this->scale($file->readSigned('post', 8)) : -100,
            underlineThickness: $hasPostScript ? $this->scale($file->readSigned('post', 10)) : 50,
            stemV: $stem,
            stemH: $stem,
            italicAngle: (int) round($italicAngle),
            flags: $flags,
            defaultWidth: $this->getGlyphWidth(0),
            widths: $widths,
            bbox: [
                $this->scale($file->readSigned('head', 36)),
                $this->scale($file->readSigned('head', 38)),
                $this->scale($file->readSigned('head', 40)),
                $this->scale($file->readSigned('head', 42)),
            ],
        );
    }

    private function getCharacterTop(string $character): ?int
    {
        $glyph = $this->file->getGlyphIndex(ord($character));

        return $glyph === 0 ? null : ($this->file->getGlyphBox($glyph)[3] ?? null);
    }

    /**
     * Create the prefix that marks a subset, different for each set of glyphs.
     *
     * @param array<int, array{glyph: int, codePoint: int}> $used
     */
    private function createSubsetTag(array $used): string
    {
        $hash = md5($this->name . implode(',', array_keys($used)), true);
        $tag = '';
        for ($i = 0; $i < 6; $i++) {
            $tag .= chr(ord('A') + ord($hash[$i]) % 26);
        }

        return $tag;
    }

    /**
     * Create the /W array: runs of consecutive CIDs with their widths.
     *
     * @param array<int, array{glyph: int, codePoint: int}> $used In ascending order
     */
    private function createWidths(array $used): PdfArray
    {
        $widths = new PdfArray();
        $run = null;
        $next = -1;
        foreach ($used as $cid => $character) {
            if ($run === null || $cid !== $next) {
                $run = new PdfArray();
                $widths->push(PdfNumber::int($cid))->push($run);
            }
            $run->push(PdfNumber::int($this->getGlyphWidth($character['glyph'])));
            $next = $cid + 1;
        }

        return $widths;
    }

    /**
     * Create the glyph index for every CID up to the last used one.
     *
     * @param array<int, array{glyph: int, codePoint: int}> $used
     */
    private function createGlyphMap(array $used): string
    {
        $map = str_repeat("\0\0", max(array_keys($used)) + 1);
        foreach ($used as $cid => $character) {
            $map[$cid * 2] = chr($character['glyph'] >> 8);
            $map[$cid * 2 + 1] = chr($character['glyph'] & 0xFF);
        }

        return $map;
    }

    /**
     * Create the ToUnicode CMap.
     *
     * @param array<int, array{glyph: int, codePoint: int}> $used
     */
    private function createUnicodeMap(array $used): string
    {
        $lines = [];
        foreach ($used as $cid => $character) {
            // Missing characters all share the code of .notdef.
            $codePoint = $cid === 0 ? 0xFFFD : $character['codePoint'];
            $unicode = mb_convert_encoding((string) mb_chr($codePoint, 'UTF-8'), 'UTF-16BE', 'UTF-8');
            $lines[] = sprintf('<%04X> <%s>', $cid, strtoupper(bin2hex($unicode)));
        }

        $map = "/CIDInit /ProcSet findresource begin\n"
            . "12 dict begin\n"
            . "begincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n"
            . "/CMapType 2 def\n"
            . "1 begincodespacerange\n"
            . "<0000> <FFFF>\n"
            . "endcodespacerange\n";
        foreach (array_chunk($lines, 100) as $chunk) {
            $map .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }

        return $map
            . "endcmap\n"
            . "CMapName currentdict /CMap defineresource pop\n"
            . "end\n"
            . "end\n";
    }
}
