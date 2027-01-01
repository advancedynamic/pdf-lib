<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * A line of text, made of stretches in writing direction.
 */
final class TextLine
{
    /**
     * @param non-empty-list<PositionedText> $runs
     * @param float $x Start of the line
     * @param float $y Height of the baseline
     * @param float $width Length along the baseline
     * @param float $fontSize Size of the largest text
     * @param float $angle Writing direction in degrees, counter-clockwise
     * @param int $block Number of the text block on the page; each column of an article is
     *     a block of its own
     */
    public function __construct(
        public readonly array $runs,
        public readonly float $x,
        public readonly float $y,
        public readonly float $width,
        public readonly float $fontSize,
        public readonly float $angle = 0.0,
        public readonly int $block = 0,
    ) {}

    /**
     * Get the text, with a single space between separate stretches.
     */
    public function getText(): string
    {
        return self::join($this->runs);
    }

    /**
     * Join stretches of text that follow each other.
     *
     * @param array<PositionedText> $runs
     */
    public static function join(array $runs): string
    {
        $text = '';
        foreach ($runs as $run) {
            $text .= ($text !== '' && $run->spaceBefore ? ' ' : '') . $run->text;
        }

        return $text;
    }
}
