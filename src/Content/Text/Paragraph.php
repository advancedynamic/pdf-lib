<?php

declare(strict_types=1);

namespace PdfLib\Content\Text;

use PdfLib\Content\ContentStream;

/**
 * Multi-line text paragraph with word wrapping.
 */
final class Paragraph
{
    private string $text;
    private TextStyle $style;
    private float $x = 0;
    private float $y = 0;
    private float $maxWidth = 0;
    private string $align = self::ALIGN_LEFT;
    private float $firstLineIndent = 0;
    private float $paragraphSpacing = 0;

    public const ALIGN_LEFT = 'left';
    public const ALIGN_CENTER = 'center';
    public const ALIGN_RIGHT = 'right';
    public const ALIGN_JUSTIFY = 'justify';

    public function __construct(string $text, ?TextStyle $style = null)
    {
        $this->text = $text;
        $this->style = $style ?? new TextStyle();
    }

    /**
     * Create a new paragraph.
     */
    public static function create(string $text, ?TextStyle $style = null): self
    {
        return new self($text, $style);
    }

    // Getters

    public function getText(): string
    {
        return $this->text;
    }

    public function getStyle(): TextStyle
    {
        return $this->style;
    }

    public function getX(): float
    {
        return $this->x;
    }

    public function getY(): float
    {
        return $this->y;
    }

    public function getMaxWidth(): float
    {
        return $this->maxWidth;
    }

    public function getAlign(): string
    {
        return $this->align;
    }

    public function getFirstLineIndent(): float
    {
        return $this->firstLineIndent;
    }

    public function getParagraphSpacing(): float
    {
        return $this->paragraphSpacing;
    }

    // Fluent setters

    public function setText(string $text): self
    {
        $this->text = $text;
        return $this;
    }

    public function setStyle(TextStyle $style): self
    {
        $this->style = $style;
        return $this;
    }

    public function setPosition(float $x, float $y): self
    {
        $this->x = $x;
        $this->y = $y;
        return $this;
    }

    public function setMaxWidth(float $width): self
    {
        $this->maxWidth = $width;
        return $this;
    }

    public function setAlign(string $align): self
    {
        $this->align = $align;
        return $this;
    }

    public function setFirstLineIndent(float $indent): self
    {
        $this->firstLineIndent = $indent;
        return $this;
    }

    public function setParagraphSpacing(float $spacing): self
    {
        $this->paragraphSpacing = $spacing;
        return $this;
    }

    /**
     * Get the wrapped lines of text.
     *
     * Without a maximum width the text is split at line breaks only. A word
     * wider than the line is broken between characters.
     *
     * @return array<int, string>
     *
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public function getLines(): array
    {
        return array_column($this->wrapText(), 'text');
    }

    /**
     * Calculate the total height of the paragraph.
     */
    public function getHeight(): float
    {
        return $this->style->getFontSize() + (count($this->getLines()) - 1) * $this->style->getLeading();
    }

    /**
     * Render the paragraph to a content stream.
     */
    public function render(ContentStream $stream): void
    {
        $style = $this->style;
        $wrapper = new TextWrapper($style);
        $y = $this->y;

        foreach ($this->wrapText() as $index => ['text' => $line, 'endsParagraph' => $endsParagraph]) {
            if ($line !== '') {
                $lineWidth = $style->getTextWidth($line);
                $indent = $index === 0 ? $this->firstLineIndent : 0.0;
                $isJustified = $this->align === self::ALIGN_JUSTIFY && !$endsParagraph;

                $x = match ($this->align) {
                    self::ALIGN_CENTER => $this->x + ($this->maxWidth - $lineWidth) / 2,
                    self::ALIGN_RIGHT => $this->x + $this->maxWidth - $lineWidth,
                    default => $this->x + $indent,
                };

                TextBlock::create($line, $isJustified ? $wrapper->justify($line, $this->maxWidth - $indent) : $style)
                    ->setPosition($x, $y)
                    ->render($stream);
            }

            $y -= $style->getLeading();
        }
    }

    /**
     * @return list<array{text: string, endsParagraph: bool}>
     */
    private function wrapText(): array
    {
        return (new TextWrapper($this->style))->wrap($this->text, $this->maxWidth, $this->firstLineIndent);
    }
}
