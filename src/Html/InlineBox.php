<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * A block that is placed in a line like a word, for "display: inline-block".
 *
 * @internal
 */
final class InlineBox
{
    /**
     * @param float $minimumWidth Narrowest width, to measure the content around it
     * @param float $width Width with margins
     * @param float $height Height with margins
     * @param float $ascent Distance from the top to the line on which the box stands
     * @param string $align Value of vertical-align
     * @param Canvas|null $canvas Content, null if the box is only measured
     * @param bool $isText Whether the line is only as high as its text
     * @param string|null $float Side of the lines on which the box stands, "left" or "right", null if it is a part of a line
     */
    public function __construct(
        public readonly float $minimumWidth,
        public readonly float $width,
        public readonly float $height = 0.0,
        public readonly float $ascent = 0.0,
        public readonly string $align = 'baseline',
        public readonly ?Canvas $canvas = null,
        public readonly bool $isText = false,
        public readonly ?string $float = null,
    ) {}
}
