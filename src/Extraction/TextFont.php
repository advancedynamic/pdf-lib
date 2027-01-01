<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Font\Type1Font;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;

/**
 * A font of a parsed document: turns the strings of text operators into text and widths.
 *
 * @internal
 */
final class TextFont
{
    private const UNKNOWN = "\u{FFFD}";
    private const MAX_CID = 0xFFFF;
    private const MAX_WIDTH_ENTRIES = 300000;

    private string $name = '';
    private bool $bold = false;
    private bool $italic = false;
    private ?CMap $toUnicode = null;

    /** Set for composite fonts only. */
    private ?CMap $encoding = null;

    /** @var array<int, string> Text by character code, for simple fonts */
    private array $characters = [];

    /** @var array<int, float> Width by character code or CID, in thousandths of the font size */
    private array $widths = [];

    private float $defaultWidth = 0.0;
    private ?Type1Font $metrics = null;
    private float $sizeFactor = 1.0;

    /** @var array<int|string, array{string, float, bool}> */
    private array $glyphs = [];

    private function __construct() {}

    /**
     * Read a font dictionary.
     *
     * @throws ParseException If the character codes of a composite font cannot be separated
     */
    public static function fromDictionary(ObjectResolver $resolver, PdfDictionary $dictionary): self
    {
        $font = new self();
        $subtype = $resolver->name($dictionary, 'Subtype');
        $font->name = (string) preg_replace(
            '/^[A-Z]{6}\+/',
            '',
            $resolver->name($dictionary, 'BaseFont') ?? $resolver->name($dictionary, 'Name') ?? '',
        );
        $font->toUnicode = self::readToUnicode($resolver, $dictionary);

        $descendant = $resolver->items($dictionary->get('DescendantFonts'))[0] ?? null;
        $descendant = $descendant instanceof PdfDictionary ? $descendant : null;
        $descriptor = $resolver->dictionary($descendant ?? $dictionary, 'FontDescriptor');
        $flags = (int) ($resolver->number($descriptor, 'Flags') ?? 0);
        $font->bold = preg_match('/bold|black|heavy/i', $font->name) === 1
            || ($flags & 0x40000) !== 0
            || ($resolver->number($descriptor, 'FontWeight') ?? 400) >= 600;
        $font->italic = preg_match('/italic|oblique/i', $font->name) === 1 || ($flags & 0x40) !== 0;

        if ($subtype === 'Type0') {
            $font->readComposite($resolver, $dictionary, $descendant);
        } else {
            $font->readSimple($resolver, $dictionary, $descriptor, $subtype ?? '', ($flags & 4) !== 0);
        }

        return $font;
    }

    /**
     * Get the font used where a stream names a font that does not exist.
     */
    public static function fallback(): self
    {
        $font = new self();
        $font->name = Type1Font::HELVETICA;
        $font->characters = Encodings::get('WinAnsiEncoding') ?? [];
        $font->metrics = Type1Font::helvetica();

        return $font;
    }

    /**
     * Get the PostScript name without a subset prefix.
     */
    public function getName(): string
    {
        return $this->name;
    }

    public function isBold(): bool
    {
        return $this->bold;
    }

    public function isItalic(): bool
    {
        return $this->italic;
    }

    public function isVertical(): bool
    {
        return $this->encoding?->isVertical() ?? false;
    }

    /**
     * Get the factor between the size operand and the visible size (Type 3 fonts).
     */
    public function getSizeFactor(): float
    {
        return $this->sizeFactor;
    }

    /**
     * Decode a string operand.
     *
     * @return list<array{string, float, bool}> Text, width in thousandths of the
     *     font size, and whether word spacing applies
     */
    public function decode(string $bytes): array
    {
        $codes = $this->encoding?->split($bytes) ?? ($bytes === '' ? [] : str_split($bytes));
        $glyphs = [];
        foreach ($codes as $code) {
            $glyphs[] = $this->glyphs[$code] ??= $this->glyph($code);
        }

        return $glyphs;
    }

    /**
     * @return array{string, float, bool}
     */
    private function glyph(string $code): array
    {
        if ($this->encoding !== null) {
            $text = $this->toUnicode?->toText($code);
            if ($text === null && $this->encoding->hasUnicodeCodes()) {
                $text = $this->encoding->toText($code);
            }
            $width = $this->widths[$this->encoding->toCid($code)] ?? $this->defaultWidth;
        } else {
            $number = ord($code);
            // A few producers write two-byte codes into the CMap of a simple font.
            $text = $this->toUnicode?->toText($code)
                ?? $this->toUnicode?->toText("\0" . $code)
                ?? $this->characters[$number]
                ?? null;
            $width = $this->widths[$number] ?? $this->standardWidth($number);
        }

        return [self::clean($text ?? self::UNKNOWN), $width, $code === ' '];
    }

    /**
     * Get a width from the metrics of the standard 14 fonts.
     */
    private function standardWidth(int $code): float
    {
        if ($this->metrics === null) {
            return $this->defaultWidth;
        }

        // Symbol and ZapfDingbats use the character code, all others WinAnsiEncoding.
        $character = $this->characters[$code] ?? null;
        if ($character !== null && !in_array($this->metrics->getName(), ['Symbol', 'ZapfDingbats'], true)) {
            $windows = array_search($character, Encodings::get('WinAnsiEncoding') ?? [], true);
            $code = $windows === false ? $code : $windows;
        }

        return (float) $this->metrics->getMetrics()->getWidth($code);
    }

    /**
     * Remove control characters and split the ligatures of Latin script.
     */
    private static function clean(string $text): string
    {
        $text = strtr($text, [
            "\u{FB00}" => 'ff', "\u{FB01}" => 'fi', "\u{FB02}" => 'fl', "\u{FB03}" => 'ffi',
            "\u{FB04}" => 'ffl', "\u{FB05}" => 'st', "\u{FB06}" => 'st',
            "\t" => ' ', "\n" => ' ', "\r" => ' ',
        ]);

        return (string) preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xEF\xBB\xBF/', '', $text);
    }

    private static function readToUnicode(ObjectResolver $resolver, PdfDictionary $dictionary): ?CMap
    {
        $entry = $resolver->resolve($dictionary->get('ToUnicode'));
        if ($entry instanceof PdfName) {
            return CMap::predefined($entry->getValue());
        }
        if (!$entry instanceof PdfStream) {
            return null;
        }

        try {
            return CMap::parse($resolver->decode($entry));
        } catch (ParseException) {
            // A damaged map is optional information; the encoding is used instead.
            return null;
        }
    }

    private function readComposite(
        ObjectResolver $resolver,
        PdfDictionary $dictionary,
        ?PdfDictionary $descendant,
    ): void {
        $entry = $resolver->resolve($dictionary->get('Encoding'));
        if ($entry instanceof PdfStream) {
            $this->encoding = CMap::parse($resolver->decode($entry));
        } else {
            $name = $entry instanceof PdfName ? $entry->getValue() : 'Identity-H';
            $this->encoding = CMap::predefined($name)
                ?? ($this->toUnicode?->hasCodespaces() === true ? $this->toUnicode : null)
                ?? throw ParseException::unsupportedFeature("Predefined CMap $name without a ToUnicode map");
        }

        // The codes are numbers in the collection then, and there is no table for them here.
        $collection = $resolver->dictionary($descendant, 'CIDSystemInfo');
        $ordering = $resolver->resolve($collection?->get('Ordering'));
        if ($this->toUnicode === null && !$this->encoding->hasUnicodeCodes() && $ordering instanceof PdfString
            && in_array($ordering->getValue(), ['GB1', 'CNS1', 'Japan1', 'Japan2', 'Korea1', 'KR'], true)) {
            throw ParseException::unsupportedFeature(
                "Character collection Adobe-{$ordering->getValue()} without a ToUnicode map",
            );
        }

        $this->defaultWidth = (float) ($resolver->number($descendant, 'DW') ?? 1000);
        $items = $resolver->items($descendant?->get('W')) ?? [];
        $budget = self::MAX_WIDTH_ENTRIES;

        for ($i = 0, $count = count($items); $i + 1 < $count;) {
            $first = $items[$i];
            $second = $items[$i + 1];
            if (!$first instanceof PdfNumber) {
                $i++;
                continue;
            }

            $list = $resolver->items($second);
            if ($list !== null) {
                foreach ($list as $offset => $width) {
                    if ($width instanceof PdfNumber && --$budget >= 0) {
                        $this->widths[$first->toInt() + $offset] = $width->toFloat();
                    }
                }
                $i += 2;
                continue;
            }

            $width = $items[$i + 2] ?? null;
            if ($second instanceof PdfNumber && $width instanceof PdfNumber) {
                $last = min($second->toInt(), self::MAX_CID);
                for ($cid = max(0, $first->toInt()); $cid <= $last && --$budget >= 0; $cid++) {
                    $this->widths[$cid] = $width->toFloat();
                }
            }
            $i += 3;
        }
    }

    private function readSimple(
        ObjectResolver $resolver,
        PdfDictionary $dictionary,
        ?PdfDictionary $descriptor,
        string $subtype,
        bool $symbolic,
    ): void {
        $standard = self::standardName($this->name);
        $this->metrics = Type1Font::create($standard ?? Type1Font::HELVETICA);
        $this->characters = $this->readEncoding($resolver, $dictionary, $standard, $subtype, $symbolic);

        $scale = 1.0;
        if ($subtype === 'Type3') {
            $matrix = $resolver->numbers($dictionary, 'FontMatrix', 6) ?? [0.001, 0.0, 0.0, 0.001, 0.0, 0.0];
            $scale = $matrix[0] * 1000;
            $this->metrics = null;
            $box = $resolver->numbers($dictionary, 'FontBBox', 4) ?? [0.0, 0.0, 0.0, 0.0];
            $height = abs(($box[3] - $box[1]) * $matrix[3]);
            $factor = abs($matrix[3]) * 1000;
            $factor = $factor > 0.5 && $factor < 2 || $height <= 0 ? $factor : $height;
            $this->sizeFactor = $factor > 0 && is_finite($factor) ? $factor : 1.0;
        }

        $first = (int) ($resolver->number($dictionary, 'FirstChar') ?? 0);
        $widths = $resolver->items($dictionary->get('Widths'));
        foreach (array_slice($widths ?? [], 0, 256) as $offset => $width) {
            if ($width instanceof PdfNumber) {
                $this->widths[$first + $offset] = $width->toFloat() * $scale;
            }
        }

        if ($widths !== null) {
            $this->metrics = null;
            $this->defaultWidth = (float) ($resolver->number($descriptor, 'MissingWidth') ?? 0);
        }
    }

    /**
     * @return array<int, string>
     */
    private function readEncoding(
        ObjectResolver $resolver,
        PdfDictionary $dictionary,
        ?string $standard,
        string $subtype,
        bool $symbolic,
    ): array {
        $entry = $resolver->resolve($dictionary->get('Encoding'));
        $builtIn = $standard === Type1Font::SYMBOL || $standard === Type1Font::ZAPF_DINGBATS
            ? Encodings::get($standard)
            // The encoding inside an embedded font program is not read.
            : Encodings::get($subtype === 'TrueType' ? 'WinAnsiEncoding' : 'StandardEncoding');

        if ($entry instanceof PdfName) {
            // There is no table for the expert set: its characters are reported as unknown.
            return $entry->getValue() === 'MacExpertEncoding'
                ? []
                : Encodings::get($entry->getValue()) ?? $builtIn ?? [];
        }
        if (!$entry instanceof PdfDictionary) {
            return $builtIn ?? [];
        }

        $base = Encodings::get($resolver->name($entry, 'BaseEncoding') ?? '');
        $characters = $base ?? ($subtype === 'Type3' || $symbolic && $standard === null ? [] : $builtIn) ?? [];
        $code = 0;
        foreach ($resolver->items($entry->get('Differences')) ?? [] as $item) {
            if ($item instanceof PdfNumber) {
                $code = $item->toInt();
            } elseif ($item instanceof PdfName) {
                $text = Encodings::glyph($item->getValue());
                if ($text === null) {
                    unset($characters[$code]);
                } elseif ($code >= 0 && $code <= 255) {
                    $characters[$code] = $text;
                }
                $code++;
            }
        }

        return $characters;
    }

    /**
     * Find the standard 14 font with the metrics of a font name.
     */
    private static function standardName(string $name): ?string
    {
        if (Type1Font::isStandard($name)) {
            return $name;
        }

        $bold = stripos($name, 'bold') !== false;
        $italic = preg_match('/italic|oblique/i', $name) === 1;

        return match (true) {
            preg_match('/^(Arial|Helvetica)/i', $name) === 1 => match (true) {
                $bold && $italic => Type1Font::HELVETICA_BOLD_OBLIQUE,
                $bold => Type1Font::HELVETICA_BOLD,
                $italic => Type1Font::HELVETICA_OBLIQUE,
                default => Type1Font::HELVETICA,
            },
            preg_match('/^Times/i', $name) === 1 => match (true) {
                $bold && $italic => Type1Font::TIMES_BOLD_ITALIC,
                $bold => Type1Font::TIMES_BOLD,
                $italic => Type1Font::TIMES_ITALIC,
                default => Type1Font::TIMES_ROMAN,
            },
            preg_match('/^Courier/i', $name) === 1 => Type1Font::COURIER,
            preg_match('/^Symbol/', $name) === 1 => Type1Font::SYMBOL,
            default => null,
        };
    }
}
