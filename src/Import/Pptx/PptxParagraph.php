<?php

declare(strict_types=1);

namespace PdfLib\Import\Pptx;

use PdfLib\Html\TextRun;

/**
 * A paragraph in a shape.
 *
 * @internal
 */
final class PptxParagraph
{
    /** @var list<TextRun> */
    public array $runs = [];

    public ?TextRun $marker = null;
    public string $align = 'left';
    public float $marginLeft = 0.0;
    public float $indent = 0.0;
    public float $spaceBefore = 0.0;
    public float $spaceAfter = 0.0;
}
