<?php

declare(strict_types=1);

namespace PdfLib\Font;

use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;

/**
 * Type 1 font (PostScript fonts).
 *
 * Includes support for the standard 14 PDF fonts that are guaranteed
 * to be available in all PDF viewers without embedding.
 */
final class Type1Font implements Font
{
    private string $name;
    private string $baseFont;
    private FontMetrics $metrics;
    private string $encoding = 'WinAnsiEncoding';
    private bool $embedded = false;
    private SingleByteEncoding $characterMap;

    /**
     * Standard 14 font names.
     */
    public const COURIER = 'Courier';
    public const COURIER_BOLD = 'Courier-Bold';
    public const COURIER_OBLIQUE = 'Courier-Oblique';
    public const COURIER_BOLD_OBLIQUE = 'Courier-BoldOblique';
    public const HELVETICA = 'Helvetica';
    public const HELVETICA_BOLD = 'Helvetica-Bold';
    public const HELVETICA_OBLIQUE = 'Helvetica-Oblique';
    public const HELVETICA_BOLD_OBLIQUE = 'Helvetica-BoldOblique';
    public const TIMES_ROMAN = 'Times-Roman';
    public const TIMES_BOLD = 'Times-Bold';
    public const TIMES_ITALIC = 'Times-Italic';
    public const TIMES_BOLD_ITALIC = 'Times-BoldItalic';
    public const SYMBOL = 'Symbol';
    public const ZAPF_DINGBATS = 'ZapfDingbats';

    private function __construct(string $name, FontMetrics $metrics)
    {
        $this->name = $name;
        $this->baseFont = $name;
        $this->metrics = $metrics;
        $this->characterMap = match ($name) {
            self::SYMBOL => SingleByteEncoding::symbol(),
            self::ZAPF_DINGBATS => SingleByteEncoding::zapfDingbats(),
            default => SingleByteEncoding::winAnsi(),
        };
        if ($this->isSymbolic()) {
            $this->encoding = 'BuiltIn';
        }
    }

    /**
     * Create a standard 14 font by name.
     */
    public static function create(string $name): self
    {
        $metrics = self::getStandardMetrics($name);
        if ($metrics === null) {
            throw new \InvalidArgumentException("Unknown Type 1 font: $name");
        }
        return new self($name, $metrics);
    }

    /**
     * Check if a font name is a standard 14 font.
     */
    public static function isStandard(string $name): bool
    {
        return in_array($name, self::getStandardFontNames(), true);
    }

    /**
     * Get list of standard 14 font names.
     *
     * @return array<int, string>
     */
    public static function getStandardFontNames(): array
    {
        return [
            self::COURIER,
            self::COURIER_BOLD,
            self::COURIER_OBLIQUE,
            self::COURIER_BOLD_OBLIQUE,
            self::HELVETICA,
            self::HELVETICA_BOLD,
            self::HELVETICA_OBLIQUE,
            self::HELVETICA_BOLD_OBLIQUE,
            self::TIMES_ROMAN,
            self::TIMES_BOLD,
            self::TIMES_ITALIC,
            self::TIMES_BOLD_ITALIC,
            self::SYMBOL,
            self::ZAPF_DINGBATS,
        ];
    }

    // Convenience factory methods
    public static function courier(): self
    {
        return self::create(self::COURIER);
    }

    public static function courierBold(): self
    {
        return self::create(self::COURIER_BOLD);
    }

    public static function courierOblique(): self
    {
        return self::create(self::COURIER_OBLIQUE);
    }

    public static function courierBoldOblique(): self
    {
        return self::create(self::COURIER_BOLD_OBLIQUE);
    }

    public static function helvetica(): self
    {
        return self::create(self::HELVETICA);
    }

    public static function helveticaBold(): self
    {
        return self::create(self::HELVETICA_BOLD);
    }

    public static function helveticaOblique(): self
    {
        return self::create(self::HELVETICA_OBLIQUE);
    }

    public static function helveticaBoldOblique(): self
    {
        return self::create(self::HELVETICA_BOLD_OBLIQUE);
    }

    public static function timesRoman(): self
    {
        return self::create(self::TIMES_ROMAN);
    }

    public static function timesBold(): self
    {
        return self::create(self::TIMES_BOLD);
    }

    public static function timesItalic(): self
    {
        return self::create(self::TIMES_ITALIC);
    }

    public static function timesBoldItalic(): self
    {
        return self::create(self::TIMES_BOLD_ITALIC);
    }

    public static function symbol(): self
    {
        return self::create(self::SYMBOL);
    }

    public static function zapfDingbats(): self
    {
        return self::create(self::ZAPF_DINGBATS);
    }

    // Font interface implementation
    public function getName(): string
    {
        return $this->name;
    }

    public function getPostScriptName(): string
    {
        return $this->baseFont;
    }

    public function getType(): string
    {
        return 'Type1';
    }

    public function getEncoding(): string
    {
        return $this->encoding;
    }

    public function isEmbedded(): bool
    {
        return $this->embedded;
    }

    /**
     * Check if the font has a glyph for the first character of a UTF-8 string.
     */
    public function hasCharacter(string $char): bool
    {
        $codePoint = Utf8::codePoints($char)[0] ?? null;

        return $codePoint !== null && $this->characterMap->getCode($codePoint) !== null;
    }

    /**
     * Encode UTF-8 text as the character codes of this font.
     *
     * The text fonts use WinAnsiEncoding, Symbol and ZapfDingbats their built-in
     * encodings. Characters outside the encoding become "?" ("\u{25A0}" for
     * ZapfDingbats); use hasCharacter() to detect them. Tabs and line breaks
     * become spaces.
     *
     * The result has one byte per character. It is not escaped.
     *
     * @throws \InvalidArgumentException if the text is not valid UTF-8
     */
    public function encodeText(string $utf8): string
    {
        return $this->characterMap->encode($utf8);
    }

    /**
     * Get the width of a UTF-8 string, measured as encodeText() encodes it.
     */
    public function getTextWidth(string $text, float $fontSize): float
    {
        $width = 0;
        /** @var array<int, int> $counts */
        $counts = count_chars($this->encodeText($text), 1);
        foreach ($counts as $code => $count) {
            $width += $this->metrics->getWidth($code) * $count;
        }

        return ($width * $fontSize) / 1000;
    }

    /**
     * Get the width of the first character of a UTF-8 string.
     */
    public function getCharWidth(string $char): int
    {
        $code = $this->encodeText($char);

        return $code === '' ? 0 : $this->metrics->getWidth(ord($code));
    }

    /**
     * Get the bold font of the same family.
     *
     * Symbol and ZapfDingbats have none and return themselves.
     */
    public function toBold(): self
    {
        return match ($this->name) {
            self::COURIER => self::courierBold(),
            self::COURIER_OBLIQUE => self::courierBoldOblique(),
            self::HELVETICA => self::helveticaBold(),
            self::HELVETICA_OBLIQUE => self::helveticaBoldOblique(),
            self::TIMES_ROMAN => self::timesBold(),
            self::TIMES_ITALIC => self::timesBoldItalic(),
            default => $this,
        };
    }

    public function getMetrics(): FontMetrics
    {
        return $this->metrics;
    }

    public function getAscender(): int
    {
        return $this->metrics->getAscender();
    }

    public function getDescender(): int
    {
        return $this->metrics->getDescender();
    }

    public function getLineHeight(): int
    {
        return $this->metrics->getLineHeight();
    }

    public function getCapHeight(): int
    {
        return $this->metrics->getCapHeight();
    }

    public function getXHeight(): int
    {
        return $this->metrics->getXHeight();
    }

    public function getUnderlinePosition(): int
    {
        return $this->metrics->getUnderlinePosition();
    }

    public function getUnderlineThickness(): int
    {
        return $this->metrics->getUnderlineThickness();
    }

    public function toDictionary(): PdfDictionary
    {
        $dict = new PdfDictionary();
        $dict->set('Type', PdfName::create('Font'));
        $dict->set('Subtype', PdfName::create('Type1'));
        $dict->set('BaseFont', PdfName::create($this->baseFont));

        // Symbol and ZapfDingbats use their built-in encodings
        if (!$this->isSymbolic()) {
            $dict->set('Encoding', PdfName::create($this->encoding));
        }

        return $dict;
    }

    private function isSymbolic(): bool
    {
        return $this->name === self::SYMBOL || $this->name === self::ZAPF_DINGBATS;
    }

    /**
     * Get standard metrics for a font.
     */
    private static function getStandardMetrics(string $name): ?FontMetrics
    {
        $metrics = match ($name) {
            self::COURIER,
            self::COURIER_BOLD,
            self::COURIER_OBLIQUE,
            self::COURIER_BOLD_OBLIQUE => self::getCourierMetrics($name),
            self::HELVETICA => self::getHelveticaMetrics(),
            self::HELVETICA_BOLD => self::getHelveticaBoldMetrics(),
            self::HELVETICA_OBLIQUE => self::getHelveticaObliqueMetrics(),
            self::HELVETICA_BOLD_OBLIQUE => self::getHelveticaBoldObliqueMetrics(),
            self::TIMES_ROMAN => self::getTimesRomanMetrics(),
            self::TIMES_BOLD => self::getTimesBoldMetrics(),
            self::TIMES_ITALIC => self::getTimesItalicMetrics(),
            self::TIMES_BOLD_ITALIC => self::getTimesBoldItalicMetrics(),
            self::SYMBOL => self::getSymbolMetrics(),
            self::ZAPF_DINGBATS => self::getZapfDingbatsMetrics(),
            default => null,
        };

        return $metrics;
    }

    private static function getCourierMetrics(string $name): FontMetrics
    {
        // Courier is monospace - all chars are 600 units wide
        $widths = array_fill(32, 224, 600);

        $flags = 0x0021; // FixedPitch, NonSymbolic
        if (str_contains($name, 'Bold')) {
            $flags |= 0x40000; // ForceBold
        }
        if (str_contains($name, 'Oblique')) {
            $flags |= 0x0040; // Italic
        }

        return new FontMetrics(
            ascender: 629,
            descender: -157,
            lineGap: 0,
            capHeight: 562,
            xHeight: 426,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: str_contains($name, 'Bold') ? 106 : 51,
            stemH: str_contains($name, 'Bold') ? 84 : 51,
            italicAngle: str_contains($name, 'Oblique') ? -12 : 0,
            flags: $flags,
            defaultWidth: 600,
            widths: $widths,
            bbox: [-23, -250, 715, 805],
        );
    }

    private static function getHelveticaMetrics(): FontMetrics
    {
        $widths = StandardFontData::HELVETICA_WIDTHS;

        return new FontMetrics(
            ascender: 718,
            descender: -207,
            lineGap: 0,
            capHeight: 718,
            xHeight: 523,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 88,
            stemH: 76,
            italicAngle: 0,
            flags: 0x0020, // NonSymbolic
            defaultWidth: 278,
            widths: $widths,
            bbox: [-166, -225, 1000, 931],
        );
    }

    private static function getHelveticaBoldMetrics(): FontMetrics
    {
        $widths = StandardFontData::HELVETICA_BOLD_WIDTHS;

        return new FontMetrics(
            ascender: 718,
            descender: -207,
            lineGap: 0,
            capHeight: 718,
            xHeight: 532,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 140,
            stemH: 118,
            italicAngle: 0,
            flags: 0x40020, // NonSymbolic, ForceBold
            defaultWidth: 278,
            widths: $widths,
            bbox: [-170, -228, 1003, 962],
        );
    }

    private static function getHelveticaObliqueMetrics(): FontMetrics
    {
        $widths = StandardFontData::HELVETICA_WIDTHS;

        return new FontMetrics(
            ascender: 718,
            descender: -207,
            lineGap: 0,
            capHeight: 718,
            xHeight: 523,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 88,
            stemH: 76,
            italicAngle: -12,
            flags: 0x0060, // NonSymbolic, Italic
            defaultWidth: 278,
            widths: $widths,
            bbox: [-170, -225, 1116, 931],
        );
    }

    private static function getHelveticaBoldObliqueMetrics(): FontMetrics
    {
        $widths = StandardFontData::HELVETICA_BOLD_WIDTHS;

        return new FontMetrics(
            ascender: 718,
            descender: -207,
            lineGap: 0,
            capHeight: 718,
            xHeight: 532,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 140,
            stemH: 118,
            italicAngle: -12,
            flags: 0x40060, // NonSymbolic, Italic, ForceBold
            defaultWidth: 278,
            widths: $widths,
            bbox: [-174, -228, 1114, 962],
        );
    }

    private static function getTimesRomanMetrics(): FontMetrics
    {
        $widths = StandardFontData::TIMES_ROMAN_WIDTHS;

        return new FontMetrics(
            ascender: 683,
            descender: -217,
            lineGap: 0,
            capHeight: 662,
            xHeight: 450,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 84,
            stemH: 28,
            italicAngle: 0,
            flags: 0x0022, // Serif, NonSymbolic
            defaultWidth: 250,
            widths: $widths,
            bbox: [-168, -218, 1000, 898],
        );
    }

    private static function getTimesBoldMetrics(): FontMetrics
    {
        $widths = StandardFontData::TIMES_BOLD_WIDTHS;

        return new FontMetrics(
            ascender: 683,
            descender: -217,
            lineGap: 0,
            capHeight: 676,
            xHeight: 461,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 139,
            stemH: 44,
            italicAngle: 0,
            flags: 0x40022, // Serif, NonSymbolic, ForceBold
            defaultWidth: 250,
            widths: $widths,
            bbox: [-168, -218, 1000, 935],
        );
    }

    private static function getTimesItalicMetrics(): FontMetrics
    {
        $widths = StandardFontData::TIMES_ITALIC_WIDTHS;

        return new FontMetrics(
            ascender: 683,
            descender: -217,
            lineGap: 0,
            capHeight: 653,
            xHeight: 441,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 76,
            stemH: 32,
            italicAngle: -15,
            flags: 0x0062, // Serif, NonSymbolic, Italic
            defaultWidth: 250,
            widths: $widths,
            bbox: [-169, -217, 1010, 883],
        );
    }

    private static function getTimesBoldItalicMetrics(): FontMetrics
    {
        $widths = StandardFontData::TIMES_BOLD_ITALIC_WIDTHS;

        return new FontMetrics(
            ascender: 683,
            descender: -217,
            lineGap: 0,
            capHeight: 669,
            xHeight: 462,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 121,
            stemH: 42,
            italicAngle: -15,
            flags: 0x40062, // Serif, NonSymbolic, Italic, ForceBold
            defaultWidth: 250,
            widths: $widths,
            bbox: [-200, -218, 996, 921],
        );
    }

    private static function getSymbolMetrics(): FontMetrics
    {
        $widths = StandardFontData::SYMBOL_WIDTHS;

        return new FontMetrics(
            ascender: 1010,
            descender: -293,
            lineGap: 0,
            capHeight: 0,
            xHeight: 0,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 85,
            stemH: 92,
            italicAngle: 0,
            flags: 0x0004, // Symbolic
            defaultWidth: 250,
            widths: $widths,
            bbox: [-180, -293, 1090, 1010],
        );
    }

    private static function getZapfDingbatsMetrics(): FontMetrics
    {
        $widths = StandardFontData::ZAPF_DINGBATS_WIDTHS;

        return new FontMetrics(
            ascender: 820,
            descender: -143,
            lineGap: 0,
            capHeight: 0,
            xHeight: 0,
            unitsPerEm: 1000,
            underlinePosition: -100,
            underlineThickness: 50,
            stemV: 90,
            stemH: 28,
            italicAngle: 0,
            flags: 0x0004, // Symbolic
            defaultWidth: 278,
            widths: $widths,
            bbox: [-1, -143, 981, 820],
        );
    }
}
