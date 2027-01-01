<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Content\Image\Image;
use PdfLib\Font\Font;

/**
 * Text with one style, or an image or box placed like a word.
 *
 * @internal
 */
final class TextRun
{
    public readonly string $text;

    /**
     * @param array{0: float, 1: float, 2: float, 3?: float} $color
     * @param array{0: float, 1: float, 2: float, 3?: float}|null $background
     * @param float $lineHeight Line height as a multiple of the font size
     * @param float $rise Distance above the baseline
     * @param bool $preserve Keep spaces at the start of a line
     * @param float $width Width of the image
     * @param float $height Height of the image
     * @param InlineBox|null $box Box that is shown instead of the text
     * @param float $letterSpacing Space after each character
     */
    public function __construct(
        string $text,
        public readonly Font $font,
        public readonly string $fontFamily,
        public readonly float $fontSize,
        public readonly bool $bold = false,
        public readonly bool $italic = false,
        public readonly bool $underline = false,
        public readonly bool $strike = false,
        public readonly array $color = [0.0, 0.0, 0.0],
        public readonly ?array $background = null,
        public readonly ?string $href = null,
        public readonly float $lineHeight = 1.4,
        public readonly float $rise = 0.0,
        public readonly bool $preserve = false,
        public readonly ?Image $image = null,
        public readonly float $width = 0.0,
        public readonly float $height = 0.0,
        public readonly ?InlineBox $box = null,
        public readonly float $letterSpacing = 0.0,
        public readonly bool $isUnbroken = false,
    ) {
        $this->text = self::clean($text);
    }

    /**
     * Check if this is an image or a box, which can not be split.
     */
    public function isAtomic(): bool
    {
        return $this->image !== null || $this->box !== null;
    }

    /**
     * Get valid UTF-8 without control and invisible formatting characters.
     *
     * Line feeds and tabs stay, other line separators become line feeds.
     */
    public static function clean(string $text): string
    {
        if (preg_match('/^[\x20-\x7E\n\t]*$/D', $text) === 1) {
            return $text;
        }

        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}", "\u{0B}", "\u{2011}"], ["\n", "\n", "\n", "\n", "\n", '-'], $text);
        $text = preg_replace('/[\x{2000}-\x{200A}\x{202F}\x{205F}]/u', ' ', $text) ?? '';

        return preg_replace('/[\x{00}-\x{08}\x{0C}-\x{1F}\x{7F}-\x{9F}\x{AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFFE}\x{FFFF}]/u', '', $text) ?? '';
    }
}
