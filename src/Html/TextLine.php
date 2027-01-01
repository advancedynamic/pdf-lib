<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * One line of text made by LineBreaker.
 *
 * @internal
 */
final class TextLine
{
    /** @var list<array{run: TextRun, text: string, x: float, width: float}> */
    public array $segments = [];

    /** Width without spaces at the end */
    public float $width = 0.0;

    /** Distance from the top to the baseline */
    public float $ascent = 0.0;

    /** Distance from the baseline to the bottom */
    public float $descent = 0.0;

    public function getHeight(): float
    {
        return $this->ascent + $this->descent;
    }

    /**
     * Grow the line so that a run fits.
     */
    public function include(TextRun $run): void
    {
        $height = $run->fontSize * $run->lineHeight;
        $ascent = ($height - $run->fontSize) / 2 + $run->fontSize * 0.8;

        $this->ascent = max($this->ascent, $ascent + $run->rise, $run->height);
        $this->descent = max($this->descent, $height - $ascent - $run->rise);
    }

    /**
     * Get the offset that aligns the line in a box.
     */
    public function getOffset(float $boxWidth, string $align): float
    {
        return match ($align) {
            'right', 'end' => max(0.0, $boxWidth - $this->width),
            'center' => max(0.0, ($boxWidth - $this->width) / 2),
            default => 0.0,
        };
    }

    public function getText(): string
    {
        return implode('', array_column($this->segments, 'text'));
    }
}
