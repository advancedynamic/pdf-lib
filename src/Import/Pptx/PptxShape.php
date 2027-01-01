<?php

declare(strict_types=1);

namespace PdfLib\Import\Pptx;

use PdfLib\Content\Image\Image;

/**
 * A shape on a slide. Lengths are in points, measured from the upper left corner.
 *
 * @internal
 */
final class PptxShape
{
    public const RECTANGLE = 'rectangle';
    public const ELLIPSE = 'ellipse';
    public const LINE = 'line';

    /** @var list<PptxParagraph> */
    public array $paragraphs = [];

    public string $geometry = self::RECTANGLE;

    /** @var array{float, float, float}|null */
    public ?array $fill = null;

    /** @var array{float, float, float}|null */
    public ?array $stroke = null;

    public float $strokeWidth = 0.75;

    /** Whether a line goes from the lower left to the upper right */
    public bool $isRising = false;

    public ?Image $image = null;

    /** Vertical position of the text: "t", "ctr" or "b" */
    public string $anchor = 't';

    /** Whether the text as a whole is centered between the sides */
    public bool $isCentered = false;

    /** Whether long lines are broken at the width of the shape */
    public bool $wraps = true;

    /** @var array{float, float, float, float} Left, top, right and bottom distance of the text */
    public array $insets = [7.2, 3.6, 7.2, 3.6];

    public function __construct(
        public float $x,
        public float $y,
        public float $width,
        public float $height,
    ) {}
}
