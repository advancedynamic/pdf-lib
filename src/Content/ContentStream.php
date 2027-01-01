<?php

declare(strict_types=1);

namespace PdfLib\Content;

use PdfLib\Color\Color;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Font\Font;
use PdfLib\Font\SingleByteEncoding;
use PdfLib\Font\Type1Font;
use PdfLib\Font\Utf8;

/**
 * PDF content stream builder.
 *
 * Builds PDF content stream operators for graphics, text, and images.
 * All coordinates use PDF coordinate system (origin at bottom-left).
 *
 * Text arguments are UTF-8. They are encoded for the font that setFont()
 * selected, which must come from registerFont(); for other font names,
 * WinAnsiEncoding is assumed. Operators added with raw() are not interpreted.
 */
final class ContentStream
{
    /** @var array<int, string> */
    private array $operations = [];

    /** @var array<string, Font> */
    private array $fonts = [];

    /** @var array<string, mixed> */
    private array $images = [];

    private int $fontIndex = 0;
    private int $imageIndex = 0;

    /** @var array{font: Font|null, fontSize: float, wordSpacing: float} */
    private array $textState = ['font' => null, 'fontSize' => 0.0, 'wordSpacing' => 0.0];

    /** @var list<array{font: Font|null, fontSize: float, wordSpacing: float}> */
    private array $savedTextStates = [];

    /**
     * Get the content stream string.
     */
    public function toString(): string
    {
        return implode("\n", $this->operations);
    }

    /**
     * Get the content stream as bytes.
     */
    public function getBytes(): string
    {
        return $this->toString();
    }

    /**
     * Get registered fonts.
     *
     * @return array<string, Font>
     */
    public function getFonts(): array
    {
        return $this->fonts;
    }

    /**
     * Get registered images.
     *
     * @return array<string, mixed>
     */
    public function getImages(): array
    {
        return $this->images;
    }

    /**
     * Register a font and get its resource name.
     *
     * Standard fonts are shared by name. Every instance of an embeddable font
     * has its own name, because each records its own glyphs.
     */
    public function registerFont(Font $font): string
    {
        foreach ($this->fonts as $resourceName => $registeredFont) {
            if (
                $registeredFont === $font
                || (!$font instanceof EmbeddableFont
                    && !$registeredFont instanceof EmbeddableFont
                    && $registeredFont->getName() === $font->getName())
            ) {
                return $resourceName;
            }
        }

        $resourceName = 'F' . (++$this->fontIndex);
        $this->fonts[$resourceName] = $font;

        return $resourceName;
    }

    /**
     * Register an image and get its resource name.
     *
     * @param mixed $image Image data
     */
    public function registerImage(mixed $image): string
    {
        $resourceName = 'Im' . (++$this->imageIndex);
        $this->images[$resourceName] = $image;
        return $resourceName;
    }

    // Graphics State Operators

    /**
     * Save graphics state (q).
     */
    public function saveState(): self
    {
        $this->operations[] = 'q';
        $this->savedTextStates[] = $this->textState;
        return $this;
    }

    /**
     * Restore graphics state (Q).
     */
    public function restoreState(): self
    {
        $this->operations[] = 'Q';
        $this->textState = array_pop($this->savedTextStates) ?? $this->textState;
        return $this;
    }

    /**
     * Set current transformation matrix (cm).
     */
    public function transform(float $a, float $b, float $c, float $d, float $e, float $f): self
    {
        $this->operations[] = $this->format($a, $b, $c, $d, $e, $f) . ' cm';
        return $this;
    }

    /**
     * Apply translation.
     */
    public function translate(float $x, float $y): self
    {
        return $this->transform(1, 0, 0, 1, $x, $y);
    }

    /**
     * Apply scaling.
     */
    public function scale(float $sx, float $sy): self
    {
        return $this->transform($sx, 0, 0, $sy, 0, 0);
    }

    /**
     * Apply rotation (degrees).
     */
    public function rotate(float $angle): self
    {
        $rad = deg2rad($angle);
        $cos = cos($rad);
        $sin = sin($rad);
        return $this->transform($cos, $sin, -$sin, $cos, 0, 0);
    }

    /**
     * Set line width (w).
     */
    public function setLineWidth(float $width): self
    {
        $this->operations[] = $this->format($width) . ' w';
        return $this;
    }

    /**
     * Set line cap style (J).
     * 0 = butt, 1 = round, 2 = square
     */
    public function setLineCap(int $style): self
    {
        $this->operations[] = "$style J";
        return $this;
    }

    /**
     * Set line join style (j).
     * 0 = miter, 1 = round, 2 = bevel
     */
    public function setLineJoin(int $style): self
    {
        $this->operations[] = "$style j";
        return $this;
    }

    /**
     * Set miter limit (M).
     */
    public function setMiterLimit(float $limit): self
    {
        $this->operations[] = $this->format($limit) . ' M';
        return $this;
    }

    /**
     * Set dash pattern (d).
     *
     * @param array<int, float> $pattern Dash pattern
     * @param float $phase Phase offset
     */
    public function setDashPattern(array $pattern, float $phase = 0): self
    {
        $this->operations[] = '[' . $this->format(...array_values($pattern)) . '] ' . $this->format($phase) . ' d';
        return $this;
    }

    /**
     * Set solid line (no dash).
     */
    public function setSolidLine(): self
    {
        $this->operations[] = '[] 0 d';
        return $this;
    }

    // Color Operators

    /**
     * Set stroke color.
     */
    public function setStrokeColor(Color $color): self
    {
        $this->operations[] = $color->getStrokeOperator();
        return $this;
    }

    /**
     * Set fill color.
     */
    public function setFillColor(Color $color): self
    {
        $this->operations[] = $color->getFillOperator();
        return $this;
    }

    // Path Construction Operators

    /**
     * Move to point (m).
     */
    public function moveTo(float $x, float $y): self
    {
        $this->operations[] = $this->format($x, $y) . ' m';
        return $this;
    }

    /**
     * Line to point (l).
     */
    public function lineTo(float $x, float $y): self
    {
        $this->operations[] = $this->format($x, $y) . ' l';
        return $this;
    }

    /**
     * Cubic Bezier curve (c).
     */
    public function curveTo(
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        float $x3,
        float $y3
    ): self {
        $this->operations[] = $this->format($x1, $y1, $x2, $y2, $x3, $y3) . ' c';
        return $this;
    }

    /**
     * Cubic Bezier curve with first control point on current point (v).
     */
    public function curveToV(float $x2, float $y2, float $x3, float $y3): self
    {
        $this->operations[] = $this->format($x2, $y2, $x3, $y3) . ' v';
        return $this;
    }

    /**
     * Cubic Bezier curve with second control point on end point (y).
     */
    public function curveToY(float $x1, float $y1, float $x3, float $y3): self
    {
        $this->operations[] = $this->format($x1, $y1, $x3, $y3) . ' y';
        return $this;
    }

    /**
     * Close subpath (h).
     */
    public function closePath(): self
    {
        $this->operations[] = 'h';
        return $this;
    }

    /**
     * Rectangle (re).
     */
    public function rectangle(float $x, float $y, float $width, float $height): self
    {
        $this->operations[] = $this->format($x, $y, $width, $height) . ' re';
        return $this;
    }

    // Path Painting Operators

    /**
     * Stroke path (S).
     */
    public function stroke(): self
    {
        $this->operations[] = 'S';
        return $this;
    }

    /**
     * Close and stroke path (s).
     */
    public function closeAndStroke(): self
    {
        $this->operations[] = 's';
        return $this;
    }

    /**
     * Fill path using nonzero winding rule (f).
     */
    public function fill(): self
    {
        $this->operations[] = 'f';
        return $this;
    }

    /**
     * Fill path using even-odd rule (f*).
     */
    public function fillEvenOdd(): self
    {
        $this->operations[] = 'f*';
        return $this;
    }

    /**
     * Fill and stroke path using nonzero winding rule (B).
     */
    public function fillAndStroke(): self
    {
        $this->operations[] = 'B';
        return $this;
    }

    /**
     * Fill and stroke path using even-odd rule (B*).
     */
    public function fillAndStrokeEvenOdd(): self
    {
        $this->operations[] = 'B*';
        return $this;
    }

    /**
     * Close, fill, and stroke path (b).
     */
    public function closeFillAndStroke(): self
    {
        $this->operations[] = 'b';
        return $this;
    }

    /**
     * End path without filling or stroking (n).
     */
    public function endPath(): self
    {
        $this->operations[] = 'n';
        return $this;
    }

    // Clipping Path Operators

    /**
     * Set clipping path using nonzero winding rule (W).
     */
    public function clip(): self
    {
        $this->operations[] = 'W';
        return $this;
    }

    /**
     * Set clipping path using even-odd rule (W*).
     */
    public function clipEvenOdd(): self
    {
        $this->operations[] = 'W*';
        return $this;
    }

    // Text Operators

    /**
     * Begin text object (BT).
     */
    public function beginText(): self
    {
        $this->operations[] = 'BT';
        return $this;
    }

    /**
     * End text object (ET).
     */
    public function endText(): self
    {
        $this->operations[] = 'ET';
        return $this;
    }

    /**
     * Set text font and size (Tf).
     */
    public function setFont(string $fontName, float $size): self
    {
        $this->operations[] = $this->formatName($fontName) . ' ' . $this->format($size) . ' Tf';
        $this->textState['font'] = $this->fonts[$fontName] ?? null;
        $this->textState['fontSize'] = $size;
        return $this;
    }

    /**
     * Set text matrix (Tm).
     */
    public function setTextMatrix(float $a, float $b, float $c, float $d, float $e, float $f): self
    {
        $this->operations[] = $this->format($a, $b, $c, $d, $e, $f) . ' Tm';
        return $this;
    }

    /**
     * Move text position (Td).
     */
    public function moveTextPosition(float $tx, float $ty): self
    {
        $this->operations[] = $this->format($tx, $ty) . ' Td';
        return $this;
    }

    /**
     * Move text position and set leading (TD).
     */
    public function moveTextPositionWithLeading(float $tx, float $ty): self
    {
        $this->operations[] = $this->format($tx, $ty) . ' TD';
        return $this;
    }

    /**
     * Move to start of next line (T*).
     */
    public function nextLine(): self
    {
        $this->operations[] = 'T*';
        return $this;
    }

    /**
     * Set character spacing (Tc).
     */
    public function setCharacterSpacing(float $spacing): self
    {
        $this->operations[] = $this->format($spacing) . ' Tc';
        return $this;
    }

    /**
     * Set word spacing (Tw).
     *
     * The operator has no effect on fonts with two-byte codes, so text in an
     * embeddable font is spaced with TJ adjustments instead.
     */
    public function setWordSpacing(float $spacing): self
    {
        $this->operations[] = $this->format($spacing) . ' Tw';
        $this->textState['wordSpacing'] = $spacing;
        return $this;
    }

    /**
     * Set horizontal scaling (Tz).
     */
    public function setHorizontalScaling(float $scale): self
    {
        $this->operations[] = $this->format($scale) . ' Tz';
        return $this;
    }

    /**
     * Set text leading (TL).
     */
    public function setTextLeading(float $leading): self
    {
        $this->operations[] = $this->format($leading) . ' TL';
        return $this;
    }

    /**
     * Set text rise (Ts).
     */
    public function setTextRise(float $rise): self
    {
        $this->operations[] = $this->format($rise) . ' Ts';
        return $this;
    }

    /**
     * Set text rendering mode (Tr).
     * 0=fill, 1=stroke, 2=fill+stroke, 3=invisible, 4-7=clip variants
     */
    public function setTextRenderingMode(int $mode): self
    {
        $this->operations[] = "$mode Tr";
        return $this;
    }

    /**
     * Show text string (Tj).
     *
     * @param string $text UTF-8 text
     *
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public function showText(string $text): self
    {
        $this->operations[] = $this->needsWordSpacing($text)
            ? '[' . $this->encodeWords($text) . '] TJ'
            : $this->encodeText($text) . ' Tj';
        return $this;
    }

    /**
     * Show text with individual character positioning (TJ).
     *
     * @param array<int, string|int|float> $array UTF-8 strings and position
     *                                            adjustments in 1/1000 em
     *
     * @throws \InvalidArgumentException if a string is not valid UTF-8
     */
    public function showTextWithPositioning(array $array): self
    {
        $parts = [];
        foreach ($array as $item) {
            $parts[] = match (true) {
                !is_string($item) => $this->format($item),
                $this->needsWordSpacing($item) => $this->encodeWords($item),
                default => $this->encodeText($item),
            };
        }
        $this->operations[] = '[' . implode(' ', $parts) . '] TJ';
        return $this;
    }

    /**
     * Show text on next line (').
     *
     * @param string $text UTF-8 text
     *
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public function showTextOnNextLine(string $text): self
    {
        if ($this->needsWordSpacing($text)) {
            return $this->nextLine()->showText($text);
        }

        $this->operations[] = $this->encodeText($text) . " '";
        return $this;
    }

    // XObject (Image) Operators

    /**
     * Draw XObject (Do).
     */
    public function drawXObject(string $name): self
    {
        $this->operations[] = $this->formatName($name) . ' Do';
        return $this;
    }

    /**
     * Draw image at position with size.
     */
    public function drawImage(string $name, float $x, float $y, float $width, float $height): self
    {
        $this->saveState();
        $this->transform($width, 0, 0, $height, $x, $y);
        $this->drawXObject($name);
        $this->restoreState();
        return $this;
    }

    // Convenience methods

    /**
     * Draw a line.
     */
    public function line(float $x1, float $y1, float $x2, float $y2): self
    {
        return $this->moveTo($x1, $y1)->lineTo($x2, $y2)->stroke();
    }

    /**
     * Draw a stroked rectangle.
     */
    public function strokeRect(float $x, float $y, float $width, float $height): self
    {
        return $this->rectangle($x, $y, $width, $height)->stroke();
    }

    /**
     * Draw a filled rectangle.
     */
    public function fillRect(float $x, float $y, float $width, float $height): self
    {
        return $this->rectangle($x, $y, $width, $height)->fill();
    }

    /**
     * Draw an ellipse (approximated with Bezier curves).
     */
    public function ellipse(float $cx, float $cy, float $rx, float $ry): self
    {
        $kappa = 0.5522847498; // 4 * (sqrt(2) - 1) / 3

        $ox = $rx * $kappa;
        $oy = $ry * $kappa;

        $this->moveTo($cx - $rx, $cy);
        $this->curveTo($cx - $rx, $cy + $oy, $cx - $ox, $cy + $ry, $cx, $cy + $ry);
        $this->curveTo($cx + $ox, $cy + $ry, $cx + $rx, $cy + $oy, $cx + $rx, $cy);
        $this->curveTo($cx + $rx, $cy - $oy, $cx + $ox, $cy - $ry, $cx, $cy - $ry);
        $this->curveTo($cx - $ox, $cy - $ry, $cx - $rx, $cy - $oy, $cx - $rx, $cy);

        return $this;
    }

    /**
     * Draw a circle.
     */
    public function circle(float $cx, float $cy, float $radius): self
    {
        return $this->ellipse($cx, $cy, $radius, $radius);
    }

    /**
     * Draw text at a position.
     */
    public function text(string $text, float $x, float $y): self
    {
        return $this
            ->beginText()
            ->setTextMatrix(1, 0, 0, 1, $x, $y)
            ->showText($text)
            ->endText();
    }

    /**
     * Add raw content.
     */
    public function raw(string $content): self
    {
        $this->operations[] = $content;
        return $this;
    }

    /**
     * Encode text for the current font, as a PDF string with delimiters.
     */
    private function encodeText(string $text): string
    {
        $font = $this->textState['font'];
        if ($font instanceof EmbeddableFont) {
            return '<' . bin2hex($font->encodeText($text)) . '>';
        }

        $encoded = $font instanceof Type1Font
            ? $font->encodeText($text)
            : SingleByteEncoding::winAnsi()->encode($text);

        return '(' . $this->escapeString($encoded) . ')';
    }

    private function needsWordSpacing(string $text): bool
    {
        return $this->textState['font'] instanceof EmbeddableFont
            && $this->textState['wordSpacing'] !== 0.0
            && $this->textState['fontSize'] !== 0.0
            && str_contains(Utf8::normalize($text), ' ');
    }

    /**
     * Encode text as elements of a TJ array with word spacing after each space.
     */
    private function encodeWords(string $text): string
    {
        $words = explode(' ', Utf8::normalize($text));
        $last = (string) array_pop($words);
        $adjustment = $this->format(-1000 * $this->textState['wordSpacing'] / $this->textState['fontSize']);

        $parts = [];
        foreach ($words as $word) {
            $parts[] = $this->encodeText("$word ");
            $parts[] = $adjustment;
        }
        if ($last !== '') {
            $parts[] = $this->encodeText($last);
        }

        return implode(' ', $parts);
    }

    /**
     * Format numbers independently of the locale, separated by spaces.
     */
    private function format(int|float ...$numbers): string
    {
        $formatted = [];
        foreach ($numbers as $number) {
            if (!is_finite($number)) {
                throw new \InvalidArgumentException('Content streams cannot contain infinite numbers or NaN');
            }
            $formatted[] = sprintf('%.4F', $number);
        }

        return implode(' ', $formatted);
    }

    private function formatName(string $name): string
    {
        return '/' . preg_replace_callback(
            '~[^!-\~]|[#%()/<>\[\]{}]~',
            static fn(array $match): string => sprintf('#%02X', ord($match[0])),
            $name,
        );
    }

    /**
     * Escape special characters in a PDF string.
     */
    private function escapeString(string $text): string
    {
        return strtr($text, [
            '\\' => '\\\\',
            '(' => '\\(',
            ')' => '\\)',
            "\r" => '\\r',
            "\n" => '\\n',
            "\t" => '\\t',
        ]);
    }
}
