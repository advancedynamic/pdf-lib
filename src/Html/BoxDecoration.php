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

    /**
     * @param array{float, float, float}|null $background
     * @param array<string, array{float, array{float, float, float}}> $borders Width and color by side
     */
    public function __construct(
        public float $x,
        public float $top,
        public float $width,
        public readonly ?array $background,
        public readonly array $borders = [],
    ) {
        $this->bottom = $top;
    }
}
