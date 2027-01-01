<?php

declare(strict_types=1);

namespace PdfLib\Font;

/**
 * Maps Unicode text to the one-byte character codes of the standard 14 fonts.
 *
 * @internal
 */
final class SingleByteEncoding
{
    /**
     * WinAnsiEncoding where it differs from Latin-1.
     */
    private const WIN_ANSI_CODES = [
        0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84,
        0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87, 0x02C6 => 0x88,
        0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C,
        0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93,
        0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97,
        0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B,
        0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F,
    ];

    /**
     * @param array<int, int> $codes Character codes by code point
     * @param array<int, int>|null $builtInCodes Codes that ASCII characters may
     *                                           address directly, as array keys
     */
    private function __construct(
        private readonly array $codes,
        private readonly int $replacement,
        private readonly ?array $builtInCodes = null,
    ) {}

    public static function winAnsi(): self
    {
        static $encoding = null;
        if (!$encoding instanceof self) {
            $latin = [...range(0x20, 0x7E), ...range(0xA0, 0xFF)];
            $encoding = new self(array_combine($latin, $latin) + self::WIN_ANSI_CODES, ord('?'));
        }

        return $encoding;
    }

    /**
     * Built-in encoding of the Symbol font.
     *
     * ASCII characters that the font does not contain select the glyph at the
     * same code, so "a" shows alpha.
     */
    public static function symbol(): self
    {
        return new self(StandardFontData::SYMBOL_CODES, ord('?'), StandardFontData::SYMBOL_WIDTHS);
    }

    /**
     * Built-in encoding of the ZapfDingbats font.
     *
     * ASCII characters select the glyph at the same code, so "4" shows a check
     * mark.
     */
    public static function zapfDingbats(): self
    {
        return new self(StandardFontData::ZAPF_DINGBATS_CODES, 0x6E, StandardFontData::ZAPF_DINGBATS_WIDTHS);
    }

    /**
     * Get the character code, or null if the encoding lacks the character.
     */
    public function getCode(int $codePoint): ?int
    {
        return $this->codes[$codePoint]
            ?? ($codePoint < 0x7F && isset($this->builtInCodes[$codePoint]) ? $codePoint : null);
    }

    /**
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public function encode(string $utf8): string
    {
        // Printable ASCII is the same in WinAnsiEncoding.
        if (preg_match('/^[ -~]*$/D', $utf8) === 1 && $this->builtInCodes === null) {
            return $utf8;
        }

        $encoded = '';
        foreach (Utf8::codePoints($utf8) as $codePoint) {
            $encoded .= chr($this->getCode($codePoint) ?? $this->replacement);
        }

        return $encoded;
    }
}
