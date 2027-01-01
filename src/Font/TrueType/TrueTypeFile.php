<?php

declare(strict_types=1);

namespace PdfLib\Font\TrueType;

use PdfLib\Font\FontException;

/**
 * Reads the tables of a TrueType font file.
 *
 * The file is untrusted: every read is checked against the bounds of its table.
 * Tables are read on demand, so the size of a table does not turn into memory.
 *
 * @internal
 */
final class TrueTypeFile
{
    public const MAX_FILE_SIZE = 64 * 1024 * 1024;
    private const MAX_COMPONENT_DEPTH = 32;

    private const COMPONENT_ARGS_ARE_WORDS = 0x0001;
    private const COMPONENT_HAS_SCALE = 0x0008;
    private const COMPONENT_MORE = 0x0020;
    private const COMPONENT_HAS_XY_SCALE = 0x0040;
    private const COMPONENT_HAS_MATRIX = 0x0080;

    /** @var array<string, array{int, int}> Offset and length by tag */
    private array $tables = [];

    private readonly int $unitsPerEm;
    private readonly int $glyphCount;
    private readonly int $metricCount;
    private readonly bool $hasLongOffsets;

    /** @var array{format: int, offset: int, isSymbol: bool}|null Found at the first use */
    private ?array $characterMap = null;

    /**
     * @throws FontException if the font is damaged or not supported
     */
    public function __construct(private readonly string $data)
    {
        if (strlen($data) > self::MAX_FILE_SIZE) {
            throw new FontException('Font file is larger than ' . (self::MAX_FILE_SIZE >> 20) . ' MB');
        }

        $this->readTableDirectory();
        foreach (['glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp'] as $tag) {
            if (!$this->hasTable($tag)) {
                throw new FontException("Font has no \"$tag\" table");
            }
        }

        if ($this->readUnsigned('head', 12, 4) !== 0x5F0F3CF5) {
            throw new FontException('Font has an invalid "head" table');
        }

        $this->unitsPerEm = $this->readUnsigned('head', 18, 2);
        if ($this->unitsPerEm < 16 || $this->unitsPerEm > 16384) {
            throw new FontException("Font has an invalid number of units per em: {$this->unitsPerEm}");
        }

        $offsetFormat = $this->readUnsigned('head', 50, 2);
        if ($offsetFormat > 1) {
            throw new FontException("Font has an unknown glyph offset format: $offsetFormat");
        }
        $this->hasLongOffsets = $offsetFormat === 1;

        $this->glyphCount = $this->readUnsigned('maxp', 4, 2);
        if ($this->glyphCount === 0) {
            throw new FontException('Font has no glyphs');
        }
        if ($this->getTableLength('loca') < ($this->glyphCount + 1) * ($this->hasLongOffsets ? 4 : 2)) {
            throw new FontException('Font table "loca" is too short');
        }

        $this->metricCount = $this->readUnsigned('hhea', 34, 2);
        if (
            $this->metricCount === 0
            || $this->metricCount > $this->glyphCount
            || $this->getTableLength('hmtx') < $this->metricCount * 4
        ) {
            throw new FontException('Font has invalid horizontal metrics');
        }
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function hasTable(string $tag): bool
    {
        return isset($this->tables[$tag]);
    }

    public function getTableLength(string $tag): int
    {
        return $this->tables[$tag][1] ?? 0;
    }

    /**
     * Get the bytes of a table, or an empty string if it does not exist.
     */
    public function getTable(string $tag): string
    {
        return $this->hasTable($tag) ? substr($this->data, ...$this->tables[$tag]) : '';
    }

    public function getUnitsPerEm(): int
    {
        return $this->unitsPerEm;
    }

    public function getGlyphCount(): int
    {
        return $this->glyphCount;
    }

    /**
     * Read a big-endian unsigned integer from a table.
     *
     * @param int $size Number of bytes, 1, 2 or 4
     *
     * @throws FontException if the table does not exist or is too short
     */
    public function readUnsigned(string $tag, int $offset, int $size): int
    {
        [$start, $length] = $this->tables[$tag] ?? [0, 0];
        if ($offset < 0 || $offset + $size > $length) {
            throw new FontException("Font table \"$tag\" is too short");
        }

        return $this->unpackAt($start + $offset, $size);
    }

    /**
     * Read a big-endian signed 16-bit integer from a table.
     *
     * @throws FontException if the table does not exist or is too short
     */
    public function readSigned(string $tag, int $offset): int
    {
        $value = $this->readUnsigned($tag, $offset, 2);

        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    /**
     * Get the glyph of a Unicode character, 0 if there is none.
     *
     * @throws FontException if the font has no usable character map
     */
    public function getGlyphIndex(int $codePoint): int
    {
        $map = $this->characterMap ??= $this->findCharacterMap();
        $glyph = $this->lookUpGlyph($map, $codePoint);
        if ($glyph === 0 && $map['isSymbol'] && $codePoint <= 0xFF) {
            // Symbol fonts place their characters in a private use area.
            $glyph = $this->lookUpGlyph($map, 0xF000 + $codePoint);
        }

        return $glyph < $this->glyphCount ? $glyph : 0;
    }

    /**
     * Get advance width and left side bearing in font units.
     *
     * @return array{int, int}
     */
    public function getHorizontalMetrics(int $glyph): array
    {
        $this->assertGlyph($glyph);
        if ($glyph < $this->metricCount) {
            return [$this->readUnsigned('hmtx', $glyph * 4, 2), $this->readSigned('hmtx', $glyph * 4 + 2)];
        }

        // Later glyphs repeat the last advance width; some fonts lack bearings.
        $offset = $this->metricCount * 4 + ($glyph - $this->metricCount) * 2;

        return [
            $this->readUnsigned('hmtx', ($this->metricCount - 1) * 4, 2),
            $offset + 2 <= $this->getTableLength('hmtx') ? $this->readSigned('hmtx', $offset) : 0,
        ];
    }

    /**
     * Get the outline of a glyph. It is empty for glyphs such as the space.
     */
    public function getGlyph(int $glyph): string
    {
        [$start, $end] = $this->getGlyphRange($glyph);

        return substr($this->data, $this->tables['glyf'][0] + $start, $end - $start);
    }

    /**
     * Get the bounding box of a glyph in font units.
     *
     * @return array{int, int, int, int}|null Null if the glyph is empty
     */
    public function getGlyphBox(int $glyph): ?array
    {
        [$start, $end] = $this->getGlyphRange($glyph);
        if ($end - $start < 10) {
            return null;
        }

        return [
            $this->readSigned('glyf', $start + 2),
            $this->readSigned('glyf', $start + 4),
            $this->readSigned('glyf', $start + 6),
            $this->readSigned('glyf', $start + 8),
        ];
    }

    /**
     * Add the glyphs that composite glyphs consist of.
     *
     * @param list<int> $glyphs
     *
     * @return list<int> All glyphs without duplicates, in ascending order
     *
     * @throws FontException if a glyph is damaged or contains itself
     */
    public function addComponents(array $glyphs): array
    {
        $states = [];
        foreach ($glyphs as $glyph) {
            $this->visitGlyph($glyph, $states, 0);
        }
        ksort($states);

        return array_keys($states);
    }

    /**
     * Get an entry of the naming table as UTF-8.
     */
    public function getName(int $nameId): ?string
    {
        if (!$this->hasTable('name')) {
            return null;
        }

        $count = $this->readUnsigned('name', 2, 2);
        $strings = $this->readUnsigned('name', 4, 2);
        $result = null;
        for ($i = 0; $i < $count; $i++) {
            $record = 6 + $i * 12;
            if ($this->readUnsigned('name', $record + 6, 2) !== $nameId) {
                continue;
            }

            $platform = $this->readUnsigned('name', $record, 2);
            $length = $this->readUnsigned('name', $record + 8, 2);
            $offset = $strings + $this->readUnsigned('name', $record + 10, 2);
            if ($length === 0 || $offset + $length > $this->getTableLength('name')) {
                continue;
            }

            $value = substr($this->data, $this->tables['name'][0] + $offset, $length);
            if ($platform === 3 || $platform === 0) {
                return mb_convert_encoding($value, 'UTF-8', 'UTF-16BE');
            }
            if ($platform === 1 && preg_match('/^[ -~]+$/D', $value) === 1) {
                $result ??= $value;
            }
        }

        return $result;
    }

    private function readTableDirectory(): void
    {
        $signature = substr($this->data, 0, 4);
        if ($signature === 'OTTO') {
            throw new FontException('OpenType fonts with CFF outlines are not supported, use a TrueType version');
        }
        if ($signature === 'ttcf') {
            throw new FontException('Font collections (TTC) are not supported, extract a single font first');
        }
        if ($signature === 'wOFF' || $signature === 'wOF2') {
            throw new FontException('Web fonts (WOFF) are not supported, convert the font to TTF first');
        }
        if (($signature !== "\x00\x01\x00\x00" && $signature !== 'true') || strlen($this->data) < 12) {
            throw new FontException('File is not a TrueType font');
        }

        $count = $this->unpackAt(4, 2);
        if (strlen($this->data) < 12 + $count * 16) {
            throw new FontException('Font table directory is truncated');
        }

        for ($i = 0; $i < $count; $i++) {
            $entry = 12 + $i * 16;
            $tag = substr($this->data, $entry, 4);
            $offset = $this->unpackAt($entry + 8, 4);
            $length = $this->unpackAt($entry + 12, 4);
            if ($offset + $length > strlen($this->data)) {
                throw new FontException('Font table "' . addcslashes($tag, "\0..\37\177..\377") . '" exceeds the file');
            }
            if (isset($this->tables[$tag])) {
                throw new FontException('Font table "' . addcslashes($tag, "\0..\37\177..\377") . '" exists twice');
            }
            $this->tables[$tag] = [$offset, $length];
        }
    }

    /**
     * Choose the best Unicode character map.
     *
     * @return array{format: int, offset: int, isSymbol: bool}
     */
    private function findCharacterMap(): array
    {
        if (!$this->hasTable('cmap')) {
            throw new FontException('Font has no "cmap" table');
        }

        $best = null;
        $bestPriority = 0;
        $count = $this->readUnsigned('cmap', 2, 2);
        for ($i = 0; $i < $count; $i++) {
            $platform = $this->readUnsigned('cmap', 4 + $i * 8, 2);
            $encoding = $this->readUnsigned('cmap', 6 + $i * 8, 2);
            $offset = $this->readUnsigned('cmap', 8 + $i * 8, 4);
            if ($offset + 2 > $this->getTableLength('cmap')) {
                continue;
            }
            $format = $this->readUnsigned('cmap', $offset, 2);

            $priority = match (true) {
                $format === 12 && ($platform === 3 && $encoding === 10 || $platform === 0) => 4,
                $format === 4 && $platform === 3 && $encoding === 1 => 3,
                $format === 4 && $platform === 0 => 2,
                $format === 4 && $platform === 3 && $encoding === 0 => 1,
                default => 0,
            };
            if ($priority > $bestPriority) {
                $best = ['format' => $format, 'offset' => $offset, 'isSymbol' => $priority === 1];
                $bestPriority = $priority;
            }
        }

        return $best ?? throw new FontException('Font has no supported Unicode character map');
    }

    /**
     * @param array{format: int, offset: int, isSymbol: bool} $map
     */
    private function lookUpGlyph(array $map, int $codePoint): int
    {
        return $map['format'] === 12
            ? $this->lookUpInGroups($map['offset'], $codePoint)
            : $this->lookUpInSegments($map['offset'], $codePoint);
    }

    /**
     * Find a glyph in a character map of format 4.
     *
     * @param int $map Offset of the map in the table
     */
    private function lookUpInSegments(int $map, int $codePoint): int
    {
        if ($codePoint > 0xFFFF) {
            return 0;
        }

        $size = $this->readUnsigned('cmap', $map + 6, 2) & ~1;
        $endCodes = $map + 14;
        $segment = $this->search(
            $size >> 1,
            fn(int $index): int => $this->readUnsigned('cmap', $endCodes + $index * 2, 2),
            $codePoint,
        );
        if ($segment === null) {
            return 0;
        }

        $startCodes = $endCodes + $size + 2;
        $start = $this->readUnsigned('cmap', $startCodes + $segment * 2, 2);
        if ($codePoint < $start) {
            return 0;
        }

        $delta = $this->readUnsigned('cmap', $startCodes + $size + $segment * 2, 2);
        $rangeEntry = $startCodes + 2 * $size + $segment * 2;
        $rangeOffset = $this->readUnsigned('cmap', $rangeEntry, 2);
        if ($rangeOffset === 0) {
            return ($codePoint + $delta) & 0xFFFF;
        }

        $glyphEntry = $rangeEntry + $rangeOffset + ($codePoint - $start) * 2;
        if ($rangeOffset === 0xFFFF || $glyphEntry + 2 > $this->getTableLength('cmap')) {
            return 0;
        }
        $glyph = $this->readUnsigned('cmap', $glyphEntry, 2);

        return $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
    }

    /**
     * Find a glyph in a character map of format 12.
     *
     * @param int $map Offset of the map in the table
     */
    private function lookUpInGroups(int $map, int $codePoint): int
    {
        $count = $this->readUnsigned('cmap', $map + 12, 4);
        if ($count > intdiv($this->getTableLength('cmap'), 12)) {
            throw new FontException('Font table "cmap" is too short');
        }

        $group = $this->search(
            $count,
            fn(int $index): int => $this->readUnsigned('cmap', $map + 20 + $index * 12, 4),
            $codePoint,
        );
        if ($group === null) {
            return 0;
        }

        $start = $this->readUnsigned('cmap', $map + 16 + $group * 12, 4);

        return $codePoint < $start
            ? 0
            : $this->readUnsigned('cmap', $map + 24 + $group * 12, 4) + $codePoint - $start;
    }

    /**
     * Find the first entry whose end is not below a value.
     *
     * @param callable(int): int $getEnd
     */
    private function search(int $count, callable $getEnd, int $value): ?int
    {
        $low = 0;
        $high = $count;
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($getEnd($middle) < $value) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low < $count ? $low : null;
    }

    /**
     * Get start and end of a glyph in the "glyf" table.
     *
     * @return array{int, int}
     */
    private function getGlyphRange(int $glyph): array
    {
        $this->assertGlyph($glyph);
        if ($this->hasLongOffsets) {
            $start = $this->readUnsigned('loca', $glyph * 4, 4);
            $end = $this->readUnsigned('loca', $glyph * 4 + 4, 4);
        } else {
            $start = $this->readUnsigned('loca', $glyph * 2, 2) * 2;
            $end = $this->readUnsigned('loca', $glyph * 2 + 2, 2) * 2;
        }

        if ($start > $end || $end > $this->getTableLength('glyf')) {
            throw new FontException("Font has an invalid outline for glyph $glyph");
        }

        return [$start, $end];
    }

    /**
     * @param array<int, bool> $states False while a glyph is being visited, then true
     */
    private function visitGlyph(int $glyph, array &$states, int $depth): void
    {
        if (isset($states[$glyph])) {
            if (!$states[$glyph]) {
                throw new FontException("Glyph $glyph contains itself");
            }
            return;
        }
        if ($depth > self::MAX_COMPONENT_DEPTH) {
            throw new FontException('Composite glyphs are nested too deeply');
        }

        $states[$glyph] = false;
        foreach ($this->getComponents($glyph) as $component) {
            $this->visitGlyph($component, $states, $depth + 1);
        }
        $states[$glyph] = true;
    }

    /**
     * Get the glyphs that a glyph refers to directly.
     *
     * @return list<int>
     */
    private function getComponents(int $glyph): array
    {
        [$start, $end] = $this->getGlyphRange($glyph);
        if ($end - $start < 10 || $this->readSigned('glyf', $start) >= 0) {
            return [];
        }

        $components = [];
        $position = $start + 10;
        do {
            if ($position + 4 > $end) {
                throw new FontException("Composite glyph $glyph is truncated");
            }
            $flags = $this->readUnsigned('glyf', $position, 2);
            $component = $this->readUnsigned('glyf', $position + 2, 2);
            $this->assertGlyph($component);
            $components[$component] = $component;

            $position += 4 + (($flags & self::COMPONENT_ARGS_ARE_WORDS) !== 0 ? 4 : 2);
            $position += match (true) {
                ($flags & self::COMPONENT_HAS_SCALE) !== 0 => 2,
                ($flags & self::COMPONENT_HAS_XY_SCALE) !== 0 => 4,
                ($flags & self::COMPONENT_HAS_MATRIX) !== 0 => 8,
                default => 0,
            };
        } while (($flags & self::COMPONENT_MORE) !== 0);

        if ($position > $end) {
            throw new FontException("Composite glyph $glyph is truncated");
        }

        return array_values($components);
    }

    private function assertGlyph(int $glyph): void
    {
        if ($glyph < 0 || $glyph >= $this->glyphCount) {
            throw new FontException("Font has no glyph $glyph");
        }
    }

    /**
     * Read an unsigned integer at a position that was checked before.
     */
    private function unpackAt(int $position, int $size): int
    {
        $value = 0;
        for ($i = 0; $i < $size; $i++) {
            $value = ($value << 8) | ord($this->data[$position + $i]);
        }

        return $value;
    }
}
