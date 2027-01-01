<?php

declare(strict_types=1);

namespace PdfLib\Content\Text;

/**
 * Breaks text into lines that fit a width.
 *
 * @internal
 */
final class TextWrapper
{
    /** Widths are sums of floats, so text of exactly the width must fit. */
    private const TOLERANCE = 0.001;

    public function __construct(private readonly TextStyle $style) {}

    /**
     * Break UTF-8 text at line breaks and, if a width is given, between words.
     *
     * Runs of spaces and tabs become one space; a non-breaking space does not
     * allow a break. A word wider than the line is broken between characters.
     * Each line gets at least one character, whatever the width is.
     *
     * @param float $maxWidth Maximum width, 0 or less to break at line breaks only
     * @param float $firstLineIndent Width that is not available on the first line
     *
     * @return list<array{text: string, endsParagraph: bool}>
     *
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public function wrap(string $text, float $maxWidth, float $firstLineIndent = 0.0): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('Text is not valid UTF-8');
        }

        $lines = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $paragraph) {
            if ($maxWidth <= 0) {
                $lines[] = ['text' => $paragraph, 'endsParagraph' => true];
                continue;
            }

            $firstWidth = $lines === [] ? $maxWidth - $firstLineIndent : $maxWidth;
            $paragraphLines = $this->wrapParagraph($paragraph, $firstWidth, $maxWidth);
            $last = count($paragraphLines) - 1;
            foreach ($paragraphLines as $index => $line) {
                $lines[] = ['text' => $line, 'endsParagraph' => $index === $last];
            }
        }

        return $lines;
    }

    /**
     * Get a style whose word spacing stretches a line to a width.
     *
     * A line without spaces, or one that is too wide already, is not changed.
     */
    public function justify(string $line, float $width): TextStyle
    {
        $gaps = substr_count($line, ' ');
        $scale = $this->style->getHorizontalScaling() / 100;
        $free = $width - $this->style->getTextWidth($line);

        return $gaps === 0 || $free <= 0 || $scale <= 0
            ? $this->style
            : $this->style->withWordSpacing($this->style->getWordSpacing() + $free / $gaps / $scale);
    }

    /**
     * @return non-empty-list<string>
     */
    private function wrapParagraph(string $paragraph, float $width, float $nextWidth): array
    {
        // Only ASCII bytes: \s may match a part of a UTF-8 character.
        $words = preg_split('/[ \t\f\x0B]+/', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $gap = $this->getAdvance(' ');

        $lines = [];
        $line = '';
        $lineAdvance = 0.0;
        foreach ($words as $word) {
            $advance = $this->getAdvance($word);
            if ($line !== '') {
                if ($this->fits($lineAdvance + $gap + $advance, $width)) {
                    $line .= " $word";
                    $lineAdvance += $gap + $advance;
                    continue;
                }
                $lines[] = $line;
                $width = $nextWidth;
            }

            $line = $word;
            $lineAdvance = $advance;
            if (!$this->fits($advance, $width)) {
                $parts = $this->breakWord($word, $width, $nextWidth);
                $line = (string) array_pop($parts);
                $lineAdvance = $this->getAdvance($line);
                if ($parts !== []) {
                    array_push($lines, ...$parts);
                    $width = $nextWidth;
                }
            }
        }
        $lines[] = $line;

        return $lines;
    }

    /**
     * Break a word into parts that fit, at least one character each.
     *
     * @return non-empty-list<string>
     */
    private function breakWord(string $word, float $width, float $nextWidth): array
    {
        // Keeps combining marks with their base character.
        preg_match_all('/\X/u', $word, $matches);

        $parts = [];
        $part = '';
        $partAdvance = 0.0;
        foreach ($matches[0] as $character) {
            $advance = $this->getAdvance($character);
            if ($part !== '' && !$this->fits($partAdvance + $advance, $width)) {
                $parts[] = $part;
                $part = '';
                $partAdvance = 0.0;
                $width = $nextWidth;
            }
            $part .= $character;
            $partAdvance += $advance;
        }
        $parts[] = $part;

        return $parts;
    }

    /**
     * Get the distance from the start of a text to that of the following text.
     */
    private function getAdvance(string $text): float
    {
        return $text === '' ? 0.0 : $this->style->getTextWidth($text) + $this->getCharacterGap();
    }

    private function fits(float $advance, float $width): bool
    {
        return $advance - $this->getCharacterGap() <= $width + self::TOLERANCE;
    }

    private function getCharacterGap(): float
    {
        return $this->style->getCharacterSpacing() * $this->style->getHorizontalScaling() / 100;
    }
}
