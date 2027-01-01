<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Places the boxes with "float" of one area, and finds the room that they leave for lines.
 *
 * Y increases downwards. Calls for lines must come from top to bottom.
 *
 * @internal
 */
final class FloatArea
{
    private const EPSILON = 0.001;
    private const MAX_STEPS = 50_000_000;

    /** @var list<array{bool, float, float, float}> Whether it is on the left, left, right and bottom, for lines */
    private array $boxes = [];

    /** @var list<array{bool, float, float, float}> The ones next to which another box can be placed */
    private array $recent = [];

    /** @var array{left: float, right: float} Lower end of all boxes by side */
    private array $bottoms = ['left' => -INF, 'right' => -INF];

    /** No box may be above one that comes before it. */
    private float $lastTop = -INF;

    private int $steps = 0;

    /**
     * Check if there is nothing to flow around.
     */
    public function isEmpty(): bool
    {
        return $this->boxes === [];
    }

    /**
     * Get the left and right end of the room at a height.
     *
     * @return array{float, float}
     */
    public function getRoom(float $y, float $left, float $right): array
    {
        $this->boxes = $this->removeAbove($this->boxes, $y);

        return self::findRoom($this->boxes, $left, $right);
    }

    /**
     * Get the next height at which there is more room, null if there is none.
     */
    public function getNext(float $y): ?float
    {
        $this->boxes = $this->removeAbove($this->boxes, $y);

        return $this->boxes === [] ? null : min(array_column($this->boxes, 3));
    }

    /**
     * Place a box as high as possible.
     *
     * @return array{float, float} Left and top
     */
    public function place(bool $isLeft, float $width, float $height, float $y, float $left, float $right): array
    {
        $top = max($y, $this->lastTop);
        while (true) {
            $this->recent = $this->removeAbove($this->recent, $top);
            [$start, $end] = self::findRoom($this->recent, $left, $right);
            if ($this->recent === [] || $end - $start >= $width - self::EPSILON) {
                break;
            }
            $top = min(array_column($this->recent, 3));
        }

        $x = $isLeft ? $start : max($start, $end - $width);
        $this->lastTop = $top;
        if ($width > self::EPSILON && $height > self::EPSILON) {
            $this->boxes[] = $this->recent[] = [$isLeft, $x, $x + $width, $top + $height];
            $side = $isLeft ? 'left' : 'right';
            $this->bottoms[$side] = max($this->bottoms[$side], $top + $height);
        }

        return [$x, $top];
    }

    /**
     * Get the height below the boxes on a side.
     *
     * @param string $side Value of "clear"
     */
    public function getBottom(string $side): float
    {
        return match ($side) {
            'left' => $this->bottoms['left'],
            'right' => $this->bottoms['right'],
            'both' => max($this->bottoms),
            default => -INF,
        };
    }

    /**
     * @param list<array{bool, float, float, float}> $boxes
     * @return list<array{bool, float, float, float}>
     */
    private function removeAbove(array $boxes, float $y): array
    {
        $this->steps += count($boxes);
        if ($this->steps > self::MAX_STEPS) {
            throw new ConversionException('There are too many boxes with "float" next to each other');
        }
        foreach ($boxes as [, , , $bottom]) {
            if ($bottom <= $y + self::EPSILON) {
                return array_values(array_filter($boxes, static fn(array $box): bool => $box[3] > $y + self::EPSILON));
            }
        }

        return $boxes;
    }

    /**
     * @param list<array{bool, float, float, float}> $boxes
     * @return array{float, float}
     */
    private static function findRoom(array $boxes, float $left, float $right): array
    {
        [$start, $end] = [$left, $right];
        foreach ($boxes as [$isLeft, $boxLeft, $boxRight]) {
            if ($boxLeft >= $right - self::EPSILON || $boxRight <= $left + self::EPSILON) {
                continue;
            }
            if ($isLeft) {
                $start = max($start, $boxRight);
            } else {
                $end = min($end, $boxLeft);
            }
        }

        return [$start, max($start, $end)];
    }
}
