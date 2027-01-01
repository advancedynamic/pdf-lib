<?php

declare(strict_types=1);

namespace PdfLib\Font\TrueType;

/**
 * Builds a font program that contains only some glyphs of a font.
 *
 * Glyphs keep their indexes: outlines of glyphs that are not needed are left
 * empty and the glyphs after the last needed one are cut off. Composite glyphs
 * therefore stay valid without changes.
 *
 * @internal
 */
final class TrueTypeSubsetter
{
    private const CHECKSUM_MAGIC = 0xB1B0AFBA;

    public function __construct(private readonly TrueTypeFile $font) {}

    /**
     * Create the font program, with the tables that PDF requires.
     *
     * @param list<int> $glyphs Glyph indexes; .notdef and the components of
     *                          composite glyphs are added
     */
    public function createSubset(array $glyphs): string
    {
        $glyphs = $this->font->addComponents([0, ...$glyphs]);
        $glyphCount = max($glyphs) + 1;
        $isUsed = array_fill_keys($glyphs, true);

        $outlines = '';
        $offsets = '';
        $metrics = '';
        for ($glyph = 0; $glyph < $glyphCount; $glyph++) {
            $offsets .= pack('N', strlen($outlines));
            if (!isset($isUsed[$glyph])) {
                $metrics .= "\0\0\0\0";
                continue;
            }

            $outlines .= $this->pad($this->font->getGlyph($glyph));
            [$advance, $bearing] = $this->font->getHorizontalMetrics($glyph);
            $metrics .= pack('nn', $advance, $bearing & 0xFFFF);
        }
        $offsets .= pack('N', strlen($outlines));

        $head = $this->font->getTable('head');
        $head = substr_replace($head, "\0\0\0\0", 8, 4);

        return $this->assemble([
            'cvt ' => $this->font->getTable('cvt '),
            'fpgm' => $this->font->getTable('fpgm'),
            'glyf' => $outlines,
            'head' => substr_replace($head, pack('n', 1), 50, 2),
            'hhea' => substr_replace($this->font->getTable('hhea'), pack('n', $glyphCount), 34, 2),
            'hmtx' => $metrics,
            'loca' => $offsets,
            'maxp' => substr_replace($this->font->getTable('maxp'), pack('n', $glyphCount), 4, 2),
            'prep' => $this->font->getTable('prep'),
        ]);
    }

    /**
     * @param array<string, string> $tables In ascending order of their tags
     */
    private function assemble(array $tables): string
    {
        // Instructions are optional, outlines are empty if only .notdef is.
        $tables = array_filter($tables, static fn(string $table, string $tag): bool => $table !== '' || $tag === 'glyf', ARRAY_FILTER_USE_BOTH);

        $count = count($tables);
        $power = (int) floor(log($count, 2));
        $directory = pack('Nnnnn', 0x00010000, $count, 16 << $power, $power, ($count - (1 << $power)) * 16);
        $offset = 12 + 16 * $count;
        $body = '';
        $headOffset = 0;
        foreach ($tables as $tag => $table) {
            $directory .= $tag . pack('NNN', $this->getChecksum($table), $offset + strlen($body), strlen($table));
            if ($tag === 'head') {
                $headOffset = $offset + strlen($body);
            }
            $body .= $this->pad($table);
        }

        $font = $directory . $body;
        $adjustment = (self::CHECKSUM_MAGIC - $this->getChecksum($font)) & 0xFFFFFFFF;

        return substr_replace($font, pack('N', $adjustment), $headOffset + 8, 4);
    }

    /**
     * Add up the 32-bit words of a table.
     */
    private function getChecksum(string $data): int
    {
        $sum = 0;
        foreach (str_split($this->pad($data), 65536) as $chunk) {
            foreach (unpack('N*', $chunk) ?: [] as $word) {
                $sum += is_int($word) ? $word : 0;
            }
            $sum &= 0xFFFFFFFF;
        }

        return $sum;
    }

    private function pad(string $data): string
    {
        return $data . str_repeat("\0", -strlen($data) & 3);
    }
}
