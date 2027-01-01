<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Background and borders of a box on a Canvas.
 *
 * @internal
 */
final class BoxDecoration
{
    public float $bottom;

    public float $opacity = 1.0;

    /** @var array{float, float, float, float, float, float}|null Transformation around the upper left corner */
    public ?array $transform = null;

    /** @var array<string, float> Width of the borders that the box next to this one draws, by side */
    public array $shared = [];

    /** Whether the dashes of borders in the same place have to match, as in a table */
    public bool $alignsDashes = false;

    /**
     * @param array{0: float, 1: float, 2: float, 3?: float}|null $background
     * @param array<string, array{0: float, 1: array{0: float, 1: float, 2: float, 3?: float}, 2?: string}> $borders Width, color and "dashed" or "dotted" by side
     * @param list<array{float, bool}> $radii Radius of the corners from the upper left, clockwise, and whether it is a part of the size
     */
    public function __construct(
        public float $x,
        public float $top,
        public float $width,
        public readonly ?array $background,
        public readonly array $borders = [],
        public readonly array $radii = [],
    ) {
        $this->bottom = $top;
    }

    /**
     * Get the radii for a height, small enough to fit.
     *
     * @return list<float>
     */
    public function getRadii(float $height): array
    {
        $radii = [];
        foreach ($this->radii as [$radius, $isPart]) {
            $radii[] = $isPart ? $radius * min($this->width, $height) : $radius;
        }
        if (count($radii) !== 4 || array_sum($radii) <= 0) {
            return [];
        }
        $scale = min(
            1.0,
            $this->width / max(0.001, $radii[0] + $radii[1], $radii[2] + $radii[3]),
            $height / max(0.001, $radii[0] + $radii[3], $radii[1] + $radii[2]),
        );

        return array_map(static fn(float $radius): float => $radius * $scale, $radii);
    }
}
