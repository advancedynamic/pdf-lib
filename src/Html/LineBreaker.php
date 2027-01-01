<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Font\Font;

/**
 * Breaks styled text into lines, using the widths of the fonts.
 *
 * A word that does not fit on a line of its own is split between characters, so
 * text never leaves its box and breaking always ends.
 *
 * @internal
 */
final class LineBreaker
{
    private const TAB_WIDTH = 36.0;
    private const EPSILON = 0.001;

    /** Points inside a word where a line may end: after a hyphen and around CJK characters */
    private const BREAK_POINTS = '/(?<=[\p{L}\p{N}]-)(?=\p{L})|(?<=[\p{Han}\p{Hiragana}\p{Katakana}])(?=[\p{L}\p{N}])|(?<=[\p{L}\p{N}\p{P}])(?=[\p{Han}\p{Hiragana}\p{Katakana}])/u';

    /** @var array<int, array<string, float>> Character widths at size 1, by font */
    private array $widths = [];

    /** @var array<int, Font> Keeps the fonts alive, since the widths are stored by object ID */
    private array $fonts = [];

    /** @var array<string, true> Characters that a font lacks */
    private array $missing = [];

    private TextLine $line;
    private float $x = 0.0;
    private float $limit = 0.0;
    private bool $hasContent = false;

    /** @var list<array{TextRun, string}> */
    private array $word = [];

    /** @var list<array{TextRun, string}> */
    private array $spaces = [];

    /** @var list<TextLine> */
    private array $lines = [];

    /**
     * Break runs into lines. A line feed in the text ends a line.
     *
     * @param list<TextRun> $runs
     * @param float $indent Indent of the first line
     * @return list<TextLine>
     */
    public function break(array $runs, float $width, float $indent = 0.0): array
    {
        $this->lines = [];
        $this->word = [];
        $this->spaces = [];
        $this->limit = max($width, 1.0);
        $this->startLine();
        $this->x = min(max($indent, 0.0), $this->limit / 2);
        $open = false;

        foreach ($runs as $run) {
            foreach ($this->split($run) as $part) {
                $open = true;
                if ($part === "\n") {
                    $this->placeWord();
                    $this->line->include($run);
                    $this->finishLine();
                    $open = false;
                } elseif ($part === "\t") {
                    $this->placeWord();
                    $this->placeTab($run);
                } elseif ($part !== '' && trim($part, ' ') === '') {
                    $this->placeWord();
                    $this->addSpaces($run, $part);
                } elseif ($part === '') {
                    $this->placeWord();
                } else {
                    $this->word[] = [$run, $part];
                }
            }
        }

        $this->placeWord();
        if ($open) {
            foreach ($this->hasContent ? [] : array_slice($runs, -1) as $run) {
                $this->line->include($run);
            }
            $this->finishLine();
        }

        return $this->lines;
    }

    /**
     * Get the width of the longest word and of the longest unbroken line.
     *
     * @param list<TextRun> $runs
     * @return array{float, float}
     */
    public function measure(array $runs): array
    {
        $minimum = $maximum = $line = $spaces = $word = 0.0;

        foreach ($runs as $run) {
            foreach ($this->split($run) as $part) {
                if ($part === "\n") {
                    $line = $spaces = $word = 0.0;
                } elseif ($part === "\t") {
                    $spaces += self::TAB_WIDTH;
                    $word = 0.0;
                } elseif ($part === '') {
                    $word = 0.0;
                } elseif (trim($part, ' ') === '') {
                    $spaces += $this->getWidth($run, $part);
                    $word = 0.0;
                } else {
                    $width = $this->getWidth($run, $part);
                    $word += $run->box !== null ? $run->box->minimumWidth : $width;
                    $line += $spaces + $width;
                    $spaces = 0.0;
                    $minimum = max($minimum, $word);
                    $maximum = max($maximum, $line);
                }
            }
        }

        return [$minimum, $maximum];
    }

    /**
     * Get the width of text on one line.
     */
    public function getWidth(TextRun $run, string $text): float
    {
        if ($run->isAtomic()) {
            return $run->box !== null ? $run->box->width : $run->width;
        }

        $font = spl_object_id($run->font);
        if (!isset($this->fonts[$font])) {
            $this->widths[$font] = [];
            $this->fonts[$font] = $run->font;
        }

        $width = 0.0;
        $characters = mb_str_split($text, 1, 'UTF-8');
        foreach ($characters as $char) {
            $width += $this->widths[$font][$char] ??= $this->measureCharacter($run->font, $char);
        }

        return max(0.0, $width * $run->fontSize + count($characters) * $run->letterSpacing);
    }

    /**
     * Get the characters that the fonts could not show so far.
     *
     * @return list<string>
     */
    public function getMissingCharacters(): array
    {
        return array_map(strval(...), array_keys($this->missing));
    }

    private function measureCharacter(Font $font, string $char): float
    {
        if (!$font->hasCharacter($char)) {
            $this->missing[$char] = true;
        }

        return $font->getTextWidth($char, 1000.0) / 1000;
    }

    /**
     * Split a run into words, groups of spaces, tabs and line feeds.
     *
     * An empty string marks a place inside a word where the line may end.
     *
     * @return list<string>
     */
    private function split(TextRun $run): array
    {
        if ($run->isAtomic()) {
            return ['', "\u{FFFC}", ''];
        }

        $parts = preg_split('/( +|\n|\t)/', $run->text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $result = [];

        foreach ($parts === false ? [] : $parts as $part) {
            if (preg_match('/-|[^\x00-\x{FF}]/u', $part) !== 1) {
                $result[] = $part;
                continue;
            }
            foreach (preg_split(self::BREAK_POINTS, $part) ?: [$part] as $index => $piece) {
                if ($index > 0) {
                    $result[] = '';
                }
                $result[] = $piece;
            }
        }

        return $result;
    }

    private function addSpaces(TextRun $run, string $spaces): void
    {
        if ($run->preserve) {
            $this->spaces[] = [$run, $spaces];
        } elseif ($this->hasContent && $this->spaces === []) {
            $this->spaces[] = [$run, ' '];
        }
    }

    private function placeWord(): void
    {
        if ($this->word === []) {
            return;
        }

        $word = $this->word;
        $this->word = [];

        $width = 0.0;
        foreach ($word as [$run, $text]) {
            $width += $this->getWidth($run, $text);
        }
        $spaceWidth = 0.0;
        foreach ($this->spaces as [$run, $text]) {
            $spaceWidth += $this->getWidth($run, $text);
        }

        if ($this->hasContent && $this->x + $spaceWidth + $width > $this->limit + self::EPSILON) {
            $this->finishLine();
            $spaceWidth = 0.0;
        }

        foreach ($this->spaces as [$run, $text]) {
            $this->append($run, $text);
        }
        $this->spaces = [];

        if ($this->x + $width <= $this->limit + self::EPSILON) {
            foreach ($word as [$run, $text]) {
                $this->append($run, $text);
            }
            return;
        }

        foreach ($word as [$run, $text]) {
            foreach ($run->isAtomic() ? [$text] : mb_str_split($text, 1, 'UTF-8') as $char) {
                if ($this->hasContent && $this->x + $this->getWidth($run, $char) > $this->limit + self::EPSILON) {
                    $this->finishLine();
                }
                $this->append($run, $char);
            }
        }
    }

    private function placeTab(TextRun $run): void
    {
        foreach ($this->spaces as [$spaceRun, $text]) {
            $this->append($spaceRun, $text);
        }
        $this->spaces = [];

        $x = (floor($this->x / self::TAB_WIDTH + self::EPSILON) + 1) * self::TAB_WIDTH;
        if ($x > $this->limit) {
            $this->finishLine();
            return;
        }

        $this->x = $x;
        $this->hasContent = true;
        $this->line->include($run);
    }

    private function append(TextRun $run, string $text): void
    {
        $width = $this->getWidth($run, $text);
        $last = array_key_last($this->line->segments);

        if (
            $last !== null
            && $this->line->segments[$last]['run'] === $run
            && abs($this->line->segments[$last]['x'] + $this->line->segments[$last]['width'] - $this->x) < self::EPSILON
        ) {
            $this->line->segments[$last]['text'] .= $text;
            $this->line->segments[$last]['width'] += $width;
        } else {
            $this->line->segments[] = ['run' => $run, 'text' => $text, 'x' => $this->x, 'width' => $width];
            $this->line->include($run);
        }

        $this->x += $width;
        $this->line->width = $this->x;
        $this->hasContent = true;
    }

    private function startLine(): void
    {
        $this->line = new TextLine();
        $this->x = 0.0;
        $this->hasContent = false;
    }

    private function finishLine(): void
    {
        $this->line->finish();
        $this->lines[] = $this->line;
        $this->spaces = [];
        $this->startLine();
    }
}
