<?php

declare(strict_types=1);

namespace PdfLib\Tests\Font;

/**
 * Builds a tiny TrueType font, so that tests do not depend on installed fonts.
 *
 * It has 1000 units per em and these glyphs, all squares or made of squares:
 *
 *   0 .notdef (500)   1 space (250), also U+00A0   2 A (600)   3 acute (300)
 *   4 Aacute (600), composed of 2 and 3   5 not encoded (999)
 *   6 Cyrillic Zhe (700), also Hebrew alef
 */
final class FontBuilder
{
    public const CHARACTERS = [
        0x0020 => 1, 0x0041 => 2, 0x00A0 => 1, 0x00B4 => 3, 0x00C1 => 4, 0x0416 => 6, 0x05D0 => 6,
    ];

    /** @var array<string, string> */
    private array $tables;

    private string $signature = "\x00\x01\x00\x00";

    public function __construct()
    {
        $square = pack('nn4', 1, 0, 0, 400, 400)     // one contour, bounding box
            . pack('nn', 3, 0)                       // last point, no instructions
            . "\x01\x01\x01\x01"                     // four points on the curve
            . pack('n4', 0, 400, 0, 0x10000 - 400)   // x deltas
            . pack('n4', 0, 0, 400, 0);              // y deltas

        $this->tables = [
            'OS/2' => $this->createStyleTable(0),
            'cmap' => $this->createCharacterMap(self::CHARACTERS),
            'cvt ' => "\x00\x01\x00\x02",
            'glyf' => '',
            'head' => pack('N4', 0x00010000, 0x00010000, 0, 0x5F0F3CF5) . pack('nn', 0, 1000)
                . str_repeat("\0", 16) . pack('n4', 0, 0x10000 - 200, 1000, 800) . pack('n5', 0, 8, 2, 0, 0),
            'hhea' => pack('N', 0x00010000) . pack('n3', 800, 0x10000 - 200, 90) . str_repeat("\0", 24) . pack('n', 7),
            'hmtx' => '',
            'loca' => '',
            'maxp' => pack('Nn', 0x00010000, 7) . str_repeat("\0", 26),
            'name' => $this->createNames('Tiny(Test) Font'),
            'post' => pack('Nnnnn', 0x00030000, 0x10000 - 10, 0x8000, 0x10000 - 120, 60) . str_repeat("\0", 20),
        ];
        $this->setGlyphs([$square, '', $square, $square, self::composite([2, 3]), $square, $square]);
        $this->setWidths([500, 250, 600, 300, 600, 999, 700]);
    }

    /**
     * Create a composite glyph from other glyphs.
     *
     * @param list<int> $glyphs
     */
    public static function composite(array $glyphs): string
    {
        $glyph = pack('n5', 0xFFFF, 0, 0, 400, 400);
        foreach ($glyphs as $index => $component) {
            $hasMore = $index < count($glyphs) - 1;
            $glyph .= pack('nn', 0x0003 | ($hasMore ? 0x0020 : 0), $component) . pack('nn', 0, 100 * $index);
        }

        return $glyph;
    }

    /**
     * @param list<string> $glyphs
     */
    public function setGlyphs(array $glyphs): self
    {
        $this->tables['glyf'] = '';
        $this->tables['loca'] = pack('n', 0);
        foreach ($glyphs as $glyph) {
            $this->tables['glyf'] .= $glyph . str_repeat("\0", -strlen($glyph) & 3);
            $this->tables['loca'] .= pack('n', strlen($this->tables['glyf']) / 2);
        }

        return $this;
    }

    /**
     * @param list<int> $widths
     */
    public function setWidths(array $widths): self
    {
        $this->tables['hmtx'] = '';
        foreach ($widths as $width) {
            $this->tables['hmtx'] .= pack('nn', $width, 0);
        }

        return $this;
    }

    public function setEmbeddingPermissions(int $fsType): self
    {
        return $this->setTable('OS/2', $this->createStyleTable($fsType));
    }

    public function setSignature(string $signature): self
    {
        $this->signature = $signature;

        return $this;
    }

    public function setTable(string $tag, string $data): self
    {
        $this->tables[$tag] = $data;

        return $this;
    }

    public function getTable(string $tag): string
    {
        return $this->tables[$tag];
    }

    public function removeTable(string $tag): self
    {
        unset($this->tables[$tag]);

        return $this;
    }

    /**
     * Use a character map of format 12, which covers all of Unicode.
     *
     * @param array<int, int> $glyphs Glyphs by code point, in ascending order
     */
    public function setFullCharacterMap(array $glyphs): self
    {
        $groups = '';
        foreach ($glyphs as $codePoint => $glyph) {
            $groups .= pack('N3', $codePoint, $codePoint, $glyph);
        }

        return $this->setTable('cmap', pack('nnnnN', 0, 1, 3, 10, 12)
            . pack('nnNNN', 12, 0, 16 + strlen($groups), 0, count($glyphs)) . $groups);
    }

    public function build(): string
    {
        ksort($this->tables);
        $directory = $this->signature . pack('n4', count($this->tables), 0, 0, 0);
        $offset = 12 + 16 * count($this->tables);
        $body = '';
        foreach ($this->tables as $tag => $table) {
            $directory .= $tag . pack('N3', 0, $offset + strlen($body), strlen($table));
            $body .= $table . str_repeat("\0", -strlen($table) & 3);
        }

        return $directory . $body;
    }

    /**
     * @param array<int, int> $glyphs
     */
    private function createCharacterMap(array $glyphs): string
    {
        // One segment for each character, and the required last one. Every other
        // segment uses the glyph array instead of a delta.
        $glyphs[0xFFFF] = 0;
        $count = count($glyphs);
        $ends = $deltas = $offsets = $array = '';
        $index = 0;
        foreach ($glyphs as $codePoint => $glyph) {
            $ends .= pack('n', $codePoint);
            $usesArray = $index % 2 === 1 && $codePoint !== 0xFFFF;
            $deltas .= pack('n', $usesArray ? 0 : ($glyph - $codePoint) & 0xFFFF);
            $offsets .= pack('n', $usesArray ? ($count - $index) * 2 + strlen($array) : 0);
            $array .= $usesArray ? pack('n', $glyph) : '';
            $index++;
        }
        $map = pack('n4', $count * 2, 0, 0, 0) . $ends . "\0\0" . $ends . $deltas . $offsets . $array;

        return pack('nnnnN', 0, 1, 3, 1, 12) . pack('nnn', 4, 6 + strlen($map), 0) . $map;
    }

    private function createStyleTable(int $fsType): string
    {
        return pack('n5', 2, 500, 400, 5, $fsType) . str_repeat("\0", 20) . pack('n', 0x0200)
            . str_repeat("\0", 54) . pack('nn', 450, 650) . str_repeat("\0", 6);
    }

    private function createNames(string $postScriptName): string
    {
        $value = mb_convert_encoding($postScriptName, 'UTF-16BE', 'UTF-8');

        return pack('n3', 0, 1, 18) . pack('n6', 3, 1, 0x409, 6, strlen($value), 0) . $value;
    }
}
