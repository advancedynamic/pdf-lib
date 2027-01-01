<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * A word, or a part of one, as it was drawn.
 *
 * @internal
 */
final class TextPiece
{
    /** Position along the writing direction, set by the layout. */
    public float $start = 0.0;

    /** Position across the writing direction, growing towards the first line. */
    public float $baseline = 0.0;

    public float $width = 0.0;

    /** Whether a space character was drawn directly before. */
    public bool $afterSpace = false;

    public function __construct(
        public string $text,
        public readonly float $x,
        public readonly float $y,
        public readonly float $size,
        public readonly float $angle,
        public readonly TextFont $font,
        public readonly int $sequence,
    ) {}

    public function end(): float
    {
        return $this->start + $this->width;
    }
}
