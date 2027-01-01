<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * A stretch of text on one line, drawn in one font and size.
 *
 * Coordinates are points on the page as displayed, with the origin at the
 * bottom left. On a page without /Rotate they are the coordinates of the page
 * itself, so they can be used to draw on it.
 */
final class PositionedText
{
    /**
     * @param string $text UTF-8 text; U+FFFD stands for characters the document does not identify
     * @param float $x Start of the baseline
     * @param float $y Height of the baseline
     * @param float $width Length along the baseline
     * @param float $fontSize Visible size in points, after all transformations
     * @param string $fontName PostScript name without a subset prefix
     * @param float $angle Writing direction in degrees, counter-clockwise; 0 for horizontal text
     * @param bool $spaceBefore Whether white space separates it from the previous text on the line
     */
    public function __construct(
        public readonly string $text,
        public readonly float $x,
        public readonly float $y,
        public readonly float $width,
        public readonly float $fontSize,
        public readonly string $fontName = '',
        public readonly bool $bold = false,
        public readonly bool $italic = false,
        public readonly float $angle = 0.0,
        public readonly bool $spaceBefore = false,
    ) {}
}
