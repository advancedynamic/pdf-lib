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

    /** Distance from the left, if there are floats */
    public float $shift = 0.0;

    /** Width that is available for the line, null if it is the whole width */
    public ?float $room = null;

    /** Free space above the line */
    public float $gap = 0.0;

    /** Height of the highest box that is aligned with the top or the bottom of the line */
    private float $minimumHeight = 0.0;

    private bool $growsUp = false;

    public function getHeight(): float
    {
        return $this->ascent + $this->descent;
    }

    /**
     * Grow the line so that a run fits.
     */
    public function include(TextRun $run): void
    {
        $box = $run->box;
        if ($box !== null && !$box->isText) {
            if ($box->align === 'top' || $box->align === 'bottom') {
                if ($box->height > $this->minimumHeight) {
                    $this->minimumHeight = $box->height;
                    $this->growsUp = $box->align === 'bottom';
                }
                return;
            }
            $ascent = self::getBoxAscent($run, $box);
            $this->ascent = max($this->ascent, $ascent);
            $this->descent = max($this->descent, $box->height - $ascent);
            return;
        }

        $height = $run->fontSize * $run->lineHeight;
        $ascent = ($height - $run->fontSize) / 2 + $run->fontSize * 0.8;

        $this->ascent = max($this->ascent, $ascent + $run->rise, $run->height);
        $this->descent = max($this->descent, $height - $ascent - $run->rise);
    }

    /**
     * Make room for boxes whose place depends on the height of everything else.
     */
    public function finish(): void
    {
        $missing = $this->minimumHeight - $this->getHeight();
        if ($missing > 0) {
            if ($this->growsUp) {
                $this->ascent += $missing;
            } else {
                $this->descent += $missing;
            }
        }
    }

    /**
     * Get the distance from the top of the line to the top of a box in it.
     */
    public function getBoxTop(TextRun $run, InlineBox $box): float
    {
        if ($box->isText) {
            return $this->ascent - $box->ascent - $run->rise;
        }

        return match ($box->align) {
            'top' => 0.0,
            'bottom' => $this->getHeight() - $box->height,
            default => $this->ascent - self::getBoxAscent($run, $box),
        };
    }

    private static function getBoxAscent(TextRun $run, InlineBox $box): float
    {
        // The middle of text is half the height of an "x" above the baseline.
        return $box->align === 'middle' ? $box->height / 2 + $run->fontSize * 0.25 : $box->ascent + $run->rise;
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
