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

    private ?FloatArea $floats = null;

    // Area of the lines, while there are floats
    private float $left = 0.0;
    private float $width = 0.0;
    private float $y = 0.0;

    /** @var list<array{InlineBox, float, float}> Floats with their left and top */
    private array $placed = [];

    /** @var list<InlineBox> Floats that do not fit next to the current line */
    private array $waiting = [];

    /**
     * Break runs into lines. A line feed in the text ends a line.
     *
     * @param list<TextRun> $runs
     * @param float $indent Indent of the first line
     * @param FloatArea|null $floats Boxes around which the lines flow, with the ones in the text added
     * @param float $left Left end of the lines in the area
     * @param float $top Upper end of the lines in the area
     * @return list<TextLine>
     */
    public function break(array $runs, float $width, float $indent = 0.0, ?FloatArea $floats = null, float $left = 0.0, float $top = 0.0): array
    {
        $this->lines = [];
        $this->word = [];
        $this->spaces = [];
        $this->floats = $floats;
        $this->placed = $this->waiting = [];
        $this->width = $this->limit = max($width, 1.0);
        $this->left = $left;
        $this->y = $top;
        $this->startLine();
        $this->x = min(max($indent, 0.0), $this->limit / 2);
        $open = false;

        foreach ($runs as $run) {
            if ($run->box?->float !== null) {
                $this->placeWord();
                $this->addFloat($run->box);
                continue;
            }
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
                    if ($run->isUnbroken && $this->word !== []) {
                        $this->word[] = [$run, $part];
                        continue;
                    }
                    $this->placeWord();
                    $this->addSpaces($run, $part);
                } elseif ($part === '') {
                    if (!$run->isUnbroken) {
                        $this->placeWord();
                    }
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
        $this->placeWaiting();

        return $this->lines;
    }

    /**
     * Get the floats in the text of the last call of break().
     *
     * @return list<array{InlineBox, float, float}> Boxes with their left and top
     */
    public function getFloats(): array
    {
        return $this->placed;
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
                    $word = $run->isUnbroken ? $word : 0.0;
                } elseif (trim($part, ' ') === '') {
                    $width = $this->getWidth($run, $part);
                    $spaces += $width;
                    $word = $run->isUnbroken && $word > 0 ? $word + $width : 0.0;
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

        // Only text that is not broken can have spaces here. The last ones may be at the end of the line.
        $after = [];
        while (count($word) > 1 && trim($word[count($word) - 1][1], ' ') === '') {
            $after[] = array_pop($word);
        }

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
        if (!$this->hasContent) {
            $this->moveBelowFloats($spaceWidth + $width);
        }

        foreach ($this->spaces as [$run, $text]) {
            $this->append($run, $text);
        }
        $this->spaces = [];

        if ($this->x + $width <= $this->limit + self::EPSILON) {
            foreach ($word as [$run, $text]) {
                $this->append($run, $text);
            }
            $this->spaces = array_reverse($after);
            return;
        }

        if (in_array('', array_map(static fn(array $part): string => trim($part[1], ' '), $word), true)) {
            // Text that may not be broken is broken like other text, rather than cut off.
            foreach ($word as [$run, $text]) {
                if (trim($text, ' ') === '') {
                    $this->placeWord();
                    $this->spaces[] = [$run, $text];
                } else {
                    $this->word[] = [$run, $text];
                }
            }
            $this->placeWord();
        } else {
            foreach ($word as [$run, $text]) {
                foreach ($run->isAtomic() ? [$text] : mb_str_split($text, 1, 'UTF-8') as $char) {
                    if ($this->hasContent && $this->x + $this->getWidth($run, $char) > $this->limit + self::EPSILON) {
                        $this->finishLine();
                    }
                    $this->append($run, $char);
                }
            }
        }
        $this->spaces = array_reverse($after);
    }

    /**
     * Place a float next to the current line, or below it if there is no room.
     */
    private function addFloat(InlineBox $box): void
    {
        if ($this->waiting !== [] || ($this->hasContent && $this->x + $box->width > $this->limit + self::EPSILON)) {
            $this->waiting[] = $box;
            return;
        }

        $this->placeFloat($box);
        $this->findRoom();
    }

    private function placeWaiting(): void
    {
        $waiting = $this->waiting;
        $this->waiting = [];
        foreach ($waiting as $box) {
            $this->placeFloat($box);
        }
    }

    private function placeFloat(InlineBox $box): void
    {
        if ($this->floats === null) {
            return;
        }
        $this->placed[] = [
            $box,
            ...$this->floats->place($box->float === 'left', $box->width, $box->height, $this->y, $this->left, $this->left + $this->width),
        ];
    }

    /**
     * Move an empty line down until there is enough room next to the floats.
     */
    private function moveBelowFloats(float $width): void
    {
        while ($this->limit < $this->width && $this->x + $width > $this->limit + self::EPSILON) {
            $next = $this->floats?->getNext($this->y);
            if ($next === null) {
                break;
            }
            $this->line->gap += $next - $this->y;
            $this->y = $next;
            $this->findRoom();
        }
    }

    private function findRoom(): void
    {
        if ($this->floats === null || $this->floats->isEmpty()) {
            return;
        }
        [$left, $right] = $this->floats->getRoom($this->y, $this->left, $this->left + $this->width);
        $this->line->shift = $left - $this->left;
        $this->line->room = $this->limit = $right - $left;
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
        $this->limit = $this->width;
        $this->hasContent = false;
        $this->findRoom();
    }

    private function finishLine(): void
    {
        $this->line->finish();
        $this->lines[] = $this->line;
        $this->spaces = [];
        $this->y += $this->line->getHeight();
        $this->placeWaiting();
        $this->startLine();
    }
}
