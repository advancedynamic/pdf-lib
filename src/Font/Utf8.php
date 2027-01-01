<?php

declare(strict_types=1);

namespace PdfLib\Font;

/**
 * Splits UTF-8 text into the characters that fonts encode and measure.
 *
 * Encoding, measuring and word spacing must agree on the characters of a text,
 * so all of them start with normalize().
 *
 * @internal
 */
final class Utf8
{
    /**
     * Validate text and replace tabs and line breaks with spaces.
     *
     * These control characters have no glyph; CR LF becomes a single space.
     *
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public static function normalize(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('Text is not valid UTF-8');
        }

        return strpbrk($text, "\t\n\v\f\r") === false
            ? $text
            : strtr($text, ["\r\n" => ' ', "\t" => ' ', "\n" => ' ', "\v" => ' ', "\f" => ' ', "\r" => ' ']);
    }

    /**
     * Get the Unicode code points of a text after normalize().
     *
     * @return list<int>
     *
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public static function codePoints(string $text): array
    {
        $codePoints = [];
        foreach (mb_str_split(self::normalize($text), 1, 'UTF-8') as $character) {
            $codePoints[] = mb_ord($character, 'UTF-8');
        }

        return $codePoints;
    }
}
