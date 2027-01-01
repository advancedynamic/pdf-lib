<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Inherited style of an element. Clone it before changing it.
 *
 * @internal
 */
final class ComputedStyle
{
    private const KEYWORD_SIZES = [
        'xx-small' => 0.6, 'x-small' => 0.75, 'small' => 0.89, 'medium' => 1.0,
        'large' => 1.2, 'x-large' => 1.5, 'xx-large' => 2.0,
    ];

    public string $fontFamily = 'Helvetica';
    public float $fontSize = 12.0;
    public float $rootSize = 12.0;
    public bool $bold = false;
    public bool $italic = false;
    public bool $underline = false;
    public bool $strike = false;

    /** @var array{0: float, 1: float, 2: float, 3?: float} */
    public array $color = [0.0, 0.0, 0.0];

    /** @var array{0: float, 1: float, 2: float, 3?: float}|null Background of inline text, not of the block */
    public ?array $background = null;

    public string $align = 'left';
    public float $lineHeight = 1.4;
    public float $rise = 0.0;
    public float $letterSpacing = 0.0;
    public string $whiteSpace = 'normal';
    public string $transform = 'none';
    public ?string $listType = null;
    public ?string $href = null;

    /**
     * Get the style of a child element.
     *
     * @param array<string, string> $css Declarations of the child, without shorthands
     * @param float $maxFontSize Largest font size that fits on a page
     */
    public function derive(string $tag, array $css, ?string $href, float $maxFontSize): self
    {
        $style = clone $this;
        $css = array_filter($css, static fn(string $value): bool => strtolower($value) !== 'inherit');

        if (isset($css['font-size'])) {
            $value = strtolower(trim($css['font-size']));
            $size = match (true) {
                isset(self::KEYWORD_SIZES[$value]) => self::KEYWORD_SIZES[$value] * $this->rootSize,
                $value === 'smaller' => $this->fontSize / 1.2,
                $value === 'larger' => $this->fontSize * 1.2,
                default => Css::length($value, $this->fontSize, $this->rootSize, $this->fontSize),
            };
            if ($size !== null && $size > 0) {
                $style->fontSize = $size;
            }
        } elseif ($tag === 'small') {
            $style->fontSize = $this->fontSize / 1.2;
        } elseif ($tag === 'big') {
            $style->fontSize = $this->fontSize * 1.2;
        }

        $vertical = strtolower($css['vertical-align'] ?? ($tag === 'sub' || $tag === 'sup' ? $tag : ''));
        if (in_array($vertical, ['sub', 'super', 'sup'], true)) {
            $style->rise += $this->fontSize * ($vertical === 'sub' ? -0.15 : 0.35);
            if (!isset($css['font-size'])) {
                $style->fontSize = $this->fontSize * 0.7;
            }
        } elseif ($vertical !== '') {
            $style->rise += max(-$this->fontSize, min($this->fontSize, Css::length($vertical, $this->fontSize, $this->rootSize) ?? 0.0));
        }
        $style->fontSize = max(1.0, min($maxFontSize, $style->fontSize));

        $style->fontFamily = $css['font-family'] ?? $style->fontFamily;

        if (in_array($tag, ['b', 'strong', 'th', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
            $style->bold = true;
        }
        if (isset($css['font-weight'])) {
            $weight = strtolower($css['font-weight']);
            $style->bold = in_array($weight, ['bold', 'bolder'], true) || (is_numeric($weight) && (float) $weight >= 600);
        }

        if (in_array($tag, ['i', 'em', 'cite', 'var', 'dfn', 'address'], true)) {
            $style->italic = true;
        }
        if (isset($css['font-style'])) {
            $style->italic = preg_match('/^(?:italic|oblique)/i', $css['font-style']) === 1;
        }

        // Decorations of the parent can not be removed by a child
        $decoration = strtolower($css['text-decoration'] ?? '');
        if (str_contains($decoration, 'underline') || ($decoration === '' && ($tag === 'u' || $tag === 'ins'))) {
            $style->underline = true;
        }
        if (str_contains($decoration, 'line-through') || ($decoration === '' && in_array($tag, ['s', 'strike', 'del'], true))) {
            $style->strike = true;
        }

        $style->color = CssColor::parse($css['color'] ?? '') ?? $style->color;
        $style->align = isset($css['text-align']) ? strtolower($css['text-align']) : $style->align;
        $style->whiteSpace = isset($css['white-space']) ? strtolower($css['white-space']) : $style->whiteSpace;
        $style->transform = isset($css['text-transform']) ? strtolower($css['text-transform']) : $style->transform;
        $style->listType = isset($css['list-style-type']) ? strtolower($css['list-style-type']) : $style->listType;
        $style->href = $href ?? $style->href;

        if (isset($css['letter-spacing'])) {
            $spacing = Css::length($css['letter-spacing'], $style->fontSize, $style->rootSize) ?? 0.0;
            $style->letterSpacing = max(-$style->fontSize / 4, min(200.0, $spacing));
        }

        if (isset($css['line-height'])) {
            $value = trim($css['line-height']);
            $factor = is_numeric($value)
                ? (float) $value
                : (Css::length($value, $style->fontSize, $style->rootSize, $style->fontSize) ?? 1.4 * $style->fontSize) / $style->fontSize;
            $style->lineHeight = max(0.5, min(5.0, $factor));
        }

        return $style;
    }

    /**
     * Check if spaces and line feeds are kept.
     */
    public function preservesSpaces(): bool
    {
        return in_array($this->whiteSpace, ['pre', 'pre-wrap', 'break-spaces'], true);
    }
}
