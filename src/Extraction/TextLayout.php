<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * Puts the words of a page into lines and the lines into reading order.
 *
 * @internal
 */
final class TextLayout
{
    /** Smallest distance between two words that counts as a space, in parts of the font size. */
    private const SPACE = 0.15;

    /** Smallest distance that separates two stretches of text, in parts of the font size. */
    public const WIDE_GAP = 1.0;

    /** Overlap of two words that shows that they do not belong together, in parts of the font size. */
    private const OVERLAP = 0.3;

    /** Number of words to look back for a copy of a word. */
    private const MAX_DUPLICATE_DISTANCE = 200;

    private const MAX_COLUMN_DEPTH = 6;
    private const MAX_COLUMN_LINES = 2000;
    private const MAX_COLUMN_SEGMENTS = 20000;
    private const COLUMN_LOOKAHEAD = 200;
    private const MAX_GUTTERS = 16;

    /**
     * Arrange the text of a page.
     *
     * @param list<TextPiece> $pieces
     * @param float|null $rowTolerance Largest difference in height within a line, in points
     * @return list<non-empty-list<TextLine>> Blocks of lines in reading order
     */
    public static function arrange(array $pieces, ?float $rowTolerance = null): array
    {
        $directions = [];
        foreach ($pieces as $piece) {
            $degrees = (int) round($piece->angle);
            $degrees = abs($degrees) < 2 ? 0 : ($degrees === -180 ? 180 : $degrees);
            $radians = deg2rad($degrees);
            $piece->start = $piece->x * cos($radians) + $piece->y * sin($radians);
            $piece->baseline = $piece->y * cos($radians) - $piece->x * sin($radians);
            $directions[$degrees][] = $piece;
        }

        // Horizontal text first, then text in other directions.
        uksort($directions, static fn(int $a, int $b): int => [abs($a), $a] <=> [abs($b), $b]);

        $blocks = [];
        foreach ($directions as $degrees => $group) {
            foreach (self::splitColumns(self::buildLines($group, $rowTolerance), 0) as $lines) {
                $block = [];
                foreach ($lines as $line) {
                    $block[] = self::createLine($line, (float) $degrees, count($blocks));
                }
                if ($block !== []) {
                    $blocks[] = $block;
                }
            }
        }

        return $blocks;
    }

    /**
     * Group words by baseline.
     *
     * @param list<TextPiece> $pieces
     * @return list<non-empty-list<TextPiece>> Lines from top to bottom, words in writing direction
     */
    private static function buildLines(array $pieces, ?float $tolerance): array
    {
        usort($pieces, static fn(TextPiece $a, TextPiece $b): int => $b->baseline <=> $a->baseline
            ?: $a->start <=> $b->start);

        $lines = [];
        $current = -1;
        $baseline = $size = 0.0;
        foreach ($pieces as $piece) {
            // Superscripts and subscripts are smaller and may be further away.
            $largest = max($size, $piece->size);
            $limit = $tolerance
                ?? (min($size, $piece->size) < 0.8 * $largest ? 0.55 * $largest : 0.3 * $largest);

            if ($current < 0 || abs($piece->baseline - $baseline) > $limit) {
                $lines[++$current] = [$piece];
                $baseline = $piece->baseline;
                $size = $piece->size;
                continue;
            }

            $lines[$current][] = $piece;
            if ($piece->size > $size * 1.05) {
                // The largest text defines the baseline of the line.
                $baseline = $piece->baseline;
                $size = $piece->size;
            }
        }

        return array_values(array_map(self::sortLine(...), $lines));
    }

    /**
     * Sort the words of a line and drop text that was drawn twice to look bold.
     *
     * Words that were drawn one after the other stay together, so that texts
     * drawn over each other are not mixed.
     *
     * @param non-empty-list<TextPiece> $line
     * @return non-empty-list<TextPiece>
     */
    private static function sortLine(array $line): array
    {
        usort($line, static fn(TextPiece $a, TextPiece $b): int => $a->sequence <=> $b->sequence);
        $chains = [];
        $previous = null;
        foreach ($line as $piece) {
            $gap = $previous === null ? INF : $piece->start - $previous->end();
            if ($gap > self::WIDE_GAP * $piece->size || $gap < -self::OVERLAP * $piece->size) {
                $chains[] = [];
            }
            $chains[array_key_last($chains) ?? 0][] = $piece;
            $previous = $piece;
        }
        usort($chains, static fn(array $a, array $b): int => $a[0]->start <=> $b[0]->start);

        $result = [];
        foreach (array_merge(...$chains) as $piece) {
            $last = count($result) - 1;
            for ($i = $last; $i >= 0 && $last - $i < self::MAX_DUPLICATE_DISTANCE; $i--) {
                $other = $result[$i];
                if ($piece->start - $other->start > 0.1 * $piece->size) {
                    break;
                }
                if ($other->text === $piece->text && $other->start - $piece->start < 0.1 * $piece->size
                    && abs($other->size - $piece->size) < 0.05 * $piece->size
                    && abs($other->baseline - $piece->baseline) < 0.1 * $piece->size) {
                    continue 2;
                }
            }
            $result[] = $piece;
        }

        return $result === [] ? $line : $result;
    }

    /**
     * Find columns of running text and put them one after the other.
     *
     * Tables keep their rows: only columns whose lines are long and mostly
     * filled, as in an article, are separated.
     *
     * @param list<non-empty-list<TextPiece>> $lines
     * @return list<list<non-empty-list<TextPiece>>>
     */
    private static function splitColumns(array $lines, int $depth): array
    {
        $count = count($lines);
        if ($depth >= self::MAX_COLUMN_DEPTH || $count < 6 || $count > self::MAX_COLUMN_LINES) {
            return [$lines];
        }

        $segments = array_map(self::segments(...), $lines);
        if (array_sum(array_map('count', $segments)) > self::MAX_COLUMN_SEGMENTS) {
            return [$lines];
        }

        $blocks = [];
        $pending = [];
        for ($i = 0; $i < $count;) {
            $gutter = self::findGutter($segments, $i);
            if ($gutter === null) {
                $pending[] = $lines[$i++];
                continue;
            }

            [$last, $position] = $gutter;
            $left = $right = [];
            for (; $i <= $last; $i++) {
                $parts = [[], []];
                foreach ($lines[$i] as $piece) {
                    $parts[$piece->start < $position ? 0 : 1][] = $piece;
                }
                if ($parts[0] !== []) {
                    $left[] = $parts[0];
                }
                if ($parts[1] !== []) {
                    $right[] = $parts[1];
                }
            }

            array_push(
                $blocks,
                $pending,
                ...self::splitColumns($left, $depth + 1),
                ...self::splitColumns($right, $depth + 1),
            );
            $pending = [];
        }
        $blocks[] = $pending;

        return array_values(array_filter($blocks, static fn(array $block): bool => $block !== []));
    }

    /**
     * Find a vertical strip without text that separates two columns, starting at a line.
     *
     * @param list<list<array{float, float, int}>> $segments
     * @return array{int, float}|null Last line of the columns and a position inside the strip
     */
    private static function findGutter(array $segments, int $first): ?array
    {
        $candidates = [[-INF, INF, 0, 0]];
        $best = null;

        $end = min(count($segments), $first + self::COLUMN_LOOKAHEAD);
        for ($i = $first; $i < $end; $i++) {
            $next = [];
            foreach ($candidates as [$low, $high, $left, $right]) {
                $edge = -INF;
                $before = 0;
                foreach ([...$segments[$i], [INF, INF, 0]] as [$start, $stop]) {
                    $from = max($low, $edge);
                    $to = min($high, $start);
                    if ($to - $from > 0 && count($next) < self::MAX_GUTTERS) {
                        $next[] = [
                            $from,
                            $to,
                            $left + ($before > 0 ? 1 : 0),
                            $right + ($start < INF ? 1 : 0),
                        ];
                    }
                    if ($stop === INF || $start >= $high) {
                        break;
                    }
                    $edge = $stop;
                    $before++;
                }
            }

            $candidates = $next;
            $found = false;
            foreach ($candidates as [$low, $high, $left, $right]) {
                $found = $found || $left > 0 && $right > 0;
                if ($left >= 3 && $right >= 3 && ($best === null || $i > $best[0])) {
                    $best = [$i, ($low + $high) / 2];
                }
            }
            if ($i - $first > 20 && !$found) {
                break;
            }
        }

        if ($best === null) {
            return null;
        }

        $sides = [[], []];
        for ($i = $first; $i <= $best[0]; $i++) {
            foreach ($segments[$i] as [$start, $stop, $length]) {
                $sides[$start < $best[1] ? 0 : 1][] = [$stop - $start, $length];
            }
        }

        return self::isRunningText($sides[0]) && self::isRunningText($sides[1]) ? $best : null;
    }

    /**
     * @param list<array{float, int}> $segments Width and number of characters
     */
    private static function isRunningText(array $segments): bool
    {
        $count = count($segments);
        if ($count < 3) {
            return false;
        }

        $widths = array_column($segments, 0);
        sort($widths);

        return array_sum(array_column($segments, 1)) / $count >= 15
            && $widths[intdiv($count, 2)] >= 0.6 * $widths[$count - 1];
    }

    /**
     * Get the stretches of a line between wide gaps.
     *
     * @param non-empty-list<TextPiece> $line
     * @return list<array{float, float, int}> Start, end and number of bytes
     */
    private static function segments(array $line): array
    {
        $segments = [];
        $current = null;
        foreach ($line as $piece) {
            if ($current !== null && $piece->start - $current[1] < self::WIDE_GAP * $piece->size) {
                $current = [
                    $current[0],
                    max($current[1], $piece->end()),
                    $current[2] + strlen($piece->text) + 1,
                ];
                continue;
            }
            if ($current !== null) {
                $segments[] = $current;
            }
            $current = [$piece->start, $piece->end(), strlen($piece->text)];
        }
        if ($current !== null) {
            $segments[] = $current;
        }

        return $segments;
    }

    /**
     * @param non-empty-list<TextPiece> $pieces
     */
    private static function createLine(array $pieces, float $angle, int $block): TextLine
    {
        $runs = [];
        $group = [];
        $previous = null;
        $spaceBefore = false;
        $nextSpace = false;
        $text = '';
        $end = $right = -INF;
        $size = 0.0;

        foreach ($pieces as $piece) {
            $size = max($size, $piece->size);
            if ($previous !== null) {
                $gap = $piece->start - $end;
                $smaller = min($piece->size, $previous->size);
                $nextSpace = $gap > self::SPACE * $smaller || $gap < -self::OVERLAP * $smaller
                    || $piece->afterSpace && $piece->sequence === $previous->sequence + 1;
                if ($gap >= self::WIDE_GAP * $smaller || $gap < -self::OVERLAP * $smaller || $piece->font !== $previous->font
                    || abs($piece->size - $previous->size) > 0.02 * $piece->size
                    || abs($piece->baseline - $previous->baseline) > 0.1 * $piece->size) {
                    $runs[] = self::createRun($group, $text, $angle, $spaceBefore);
                    $group = [];
                    $text = '';
                    $spaceBefore = $nextSpace;
                }
            }

            $text .= ($text !== '' && $nextSpace ? ' ' : '') . $piece->text;
            $group[] = $piece;
            $end = $piece->end();
            $right = max($right, $end);
            $previous = $piece;
        }
        $runs[] = self::createRun($group, $text, $angle, $spaceBefore);

        // The largest text gives the baseline.
        $main = $pieces[0];
        foreach ($pieces as $piece) {
            if ($piece->size > $main->size * 1.05) {
                $main = $piece;
            }
        }

        return new TextLine(
            $runs,
            $pieces[0]->x,
            $angle === 0.0 ? $main->y : $pieces[0]->y,
            $right - $pieces[0]->start,
            $size,
            $angle,
            $block,
        );
    }

    /**
     * @param list<TextPiece> $group
     */
    private static function createRun(array $group, string $text, float $angle, bool $spaceBefore): PositionedText
    {
        $first = $group[0];
        $end = $first->end();
        foreach ($group as $piece) {
            $end = max($end, $piece->end());
        }

        return new PositionedText(
            $text,
            $first->x,
            $first->y,
            $end - $first->start,
            $first->size,
            $first->font->getName(),
            $first->font->isBold(),
            $first->font->isItalic(),
            $angle,
            $spaceBefore,
        );
    }
}
