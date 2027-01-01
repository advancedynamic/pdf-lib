<?php

declare(strict_types=1);

namespace PdfLib\Form;

use PdfLib\Font\EmbeddableFont;
use PdfLib\Font\Font;
use PdfLib\Font\FontFactory;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Writer\IncrementalWriter;
use PdfLib\Writer\ObjectWriter;
use PdfLib\Writer\StreamWriter;

/**
 * Draws the appearance of text and choice fields of existing documents.
 *
 * Supports text that the WinAnsi encoding or the given font covers. For anything
 * else the methods return null and the caller has to fall back to /NeedAppearances.
 *
 * @internal
 */
final class FieldAppearance
{
    // Vertical metrics of Helvetica, used to place text for any font.
    private const ASCENT = 0.718;
    private const DESCENT = 0.207;
    private const LINE_HEIGHT = 1.15;

    private const MIN_FONT_SIZE = 4.0;
    private const MAX_AUTO_FONT_SIZE = 12.0;

    private const SELECTION_COLOR = '0.6 0.75686 0.8549 rg';

    private ?PdfReference $fontReference = null;

    /**
     * @param EmbeddableFont|null $font Font for text that the WinAnsi encoding does not cover
     */
    public function __construct(
        private readonly FieldTree $tree,
        private readonly IncrementalWriter $update,
        private readonly ?EmbeddableFont $font = null,
    ) {}

    /**
     * Write the given font if it is used. Call this once, after everything is drawn.
     */
    public function finish(): void
    {
        if ($this->font !== null && $this->fontReference !== null) {
            $this->update->setFont($this->fontReference, $this->font);
        }
    }

    /**
     * Build the form XObject that shows $text in a widget.
     *
     * @return PdfStream|null Null if the text or the widget is not supported
     */
    public function build(FieldNode $field, PdfDictionary $widget, string $text): ?PdfStream
    {
        $box = $this->getBox($widget);
        if ($box === null || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        [$width, $height, $style] = $box;

        $flags = $this->tree->getInteger($field, 'Ff');
        $isText = $this->tree->getType($field) === 'Tx';
        $isMultiline = $isText && ($flags & TextField::FLAG_MULTILINE) !== 0;

        if ($isText && ($flags & TextField::FLAG_PASSWORD) !== 0) {
            $text = str_repeat('*', mb_strlen($text, 'UTF-8'));
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (!$isMultiline) {
            $text = str_replace("\n", ' ', $text);
        }

        $default = $this->parseDefaultAppearance($field, $widget);
        $font = $this->selectFont($default['font'], $text);
        if ($font === null) {
            return null;
        }

        $borderWidth = $this->getBorderWidth($widget);
        $padding = max(1.0, $borderWidth) * 2;
        $maxLength = $this->tree->getInteger($field, 'MaxLen');
        $isComb = $isText && !$isMultiline && $maxLength > 0 && ($flags & TextField::FLAG_COMB) !== 0;

        $content = $this->drawBox($style, $width, $height, $borderWidth);
        $content .= "/Tx BMC\n";
        if ($text !== '') {
            [$size, $lines] = $this->layOut(
                $font['metrics'],
                $text,
                $default['size'],
                max(0.0, $width - 2 * $padding),
                max(0.0, $height - 2 * $borderWidth),
                $isMultiline,
                $isComb,
            );

            $content .= sprintf(
                "q\n%s re W n\nBT\n%s\n%s %s Tf\n",
                $this->format($borderWidth, $borderWidth, max(0.0, $width - 2 * $borderWidth), max(0.0, $height - 2 * $borderWidth)),
                $default['color'],
                (new ObjectWriter())->write(PdfName::create($font['name'])),
                $this->format($size),
            );
            $content .= $isComb
                ? $this->drawComb($font['metrics'], $text, $size, $width / $maxLength, $height)
                : $this->drawLines(
                    $font['metrics'],
                    $lines,
                    $size,
                    $width,
                    $height,
                    $padding,
                    $this->tree->getInteger($field, 'Q'),
                    $isMultiline,
                );
            $content .= "ET\nQ\n";
        }
        $content .= 'EMC';

        return $this->createStream($content, $width, $height, $font);
    }

    /**
     * Build the form XObject for a list box.
     *
     * @param list<string> $selected Selected export values
     *
     * @return PdfStream|null Null if the options or the widget are not supported
     */
    public function buildList(FieldNode $field, PdfDictionary $widget, array $selected): ?PdfStream
    {
        $box = $this->getBox($widget);
        if ($box === null) {
            return null;
        }
        [$width, $height, $style] = $box;

        // Values that are not among the options exist only if there are none.
        $options = $this->tree->getOptions($field);
        if ($options === []) {
            $options = array_map(static fn(string $value): array => [$value, $value], $selected);
        }

        $borderWidth = $this->getBorderWidth($widget);
        $padding = max(1.0, $borderWidth) * 2;
        $default = $this->parseDefaultAppearance($field, $widget);
        $size = $default['size'] > 0 ? $default['size'] : self::MAX_AUTO_FONT_SIZE;
        $lineHeight = $size * self::LINE_HEIGHT;
        $innerWidth = max(0.0, $width - 2 * $borderWidth);
        $innerHeight = max(0.0, $height - 2 * $borderWidth);

        $options = $this->getVisibleOptions($field, $options, $selected, $innerHeight / $lineHeight);
        $texts = array_map(
            static fn(array $option): string => str_replace(["\r\n", "\r", "\n"], ' ', $option[1]),
            $options,
        );
        $font = $this->selectFont($default['font'], implode(' ', $texts));
        if ($font === null) {
            return null;
        }

        $content = $this->drawBox($style, $width, $height, $borderWidth);
        $content .= "/Tx BMC\nq\n" . $this->format($borderWidth, $borderWidth, $innerWidth, $innerHeight) . " re W n\n";

        $top = $height - $borderWidth;
        foreach ($options as $index => [$export]) {
            if (in_array($export, $selected, true)) {
                $content .= self::SELECTION_COLOR . "\n"
                    . $this->format($borderWidth, $top - ($index + 1) * $lineHeight, $innerWidth, $lineHeight) . " re f\n";
            }
        }

        if ($texts !== []) {
            $content .= sprintf(
                "BT\n%s\n%s %s Tf\n",
                $default['color'],
                (new ObjectWriter())->write(PdfName::create($font['name'])),
                $this->format($size),
            );
            // Centers the letters, from ascender to descender, in their line.
            $baseline = $top - ($lineHeight + (self::ASCENT - self::DESCENT) * $size) / 2;
            $alignment = $this->tree->getInteger($field, 'Q');
            foreach ($texts as $index => $text) {
                $x = $this->align($font['metrics'], $text, $size, $width, $padding, $alignment);
                $content .= $this->showText($font['metrics'], $text, $x, $baseline - $index * $lineHeight);
            }
            $content .= "ET\n";
        }

        return $this->createStream($content . "Q\nEMC", $width, $height, $font);
    }

    /**
     * Get the options from the first visible line on, as far as they fit.
     *
     * @param list<array{string, string}> $options
     * @param list<string> $selected
     *
     * @return list<array{string, string}>
     */
    private function getVisibleOptions(FieldNode $field, array $options, array $selected, float $lines): array
    {
        $count = count($options);
        $whole = (int) max(1.0, min($count, floor($lines)));

        $first = $this->tree->getInteger($field, 'TI');
        $first = $first > 0 && $first < $count ? $first : 0;
        $positions = [];
        foreach ($options as $position => [$export]) {
            if (in_array($export, $selected, true)) {
                $positions[] = $position;
            }
        }
        $isVisible = static fn(int $position): bool => $position >= $first && $position < $first + $whole;
        if ($positions !== [] && array_filter($positions, $isVisible) === []) {
            $first = $positions[0];
        }

        return array_slice($options, max(0, min($first, $count - $whole)), (int) min($count, ceil($lines)));
    }

    /**
     * Get width, height and style of a widget.
     *
     * @return array{float, float, PdfDictionary}|null Null if the widget is not supported
     */
    private function getBox(PdfDictionary $widget): ?array
    {
        $rect = $this->getNumbers($widget->get('Rect'));
        $style = $this->tree->resolve($widget->get('MK'));
        $style = $style instanceof PdfDictionary ? $style : new PdfDictionary();
        $rotation = $this->tree->resolve($style->get('R'));

        if (count($rect) !== 4 || ($rotation instanceof PdfNumber && $rotation->toInt() % 360 !== 0)) {
            return null;
        }

        return [abs($rect[2] - $rect[0]), abs($rect[3] - $rect[1]), $style];
    }

    /**
     * @param array{name: string, object: PdfObject, metrics: Font} $font
     */
    private function createStream(string $content, float $width, float $height, array $font): PdfStream
    {
        return (new StreamWriter())->createStream($content, new PdfDictionary([
            'Type' => PdfName::create('XObject'),
            'Subtype' => PdfName::create('Form'),
            'BBox' => PdfArray::fromValues([0, 0, $width, $height]),
            'Resources' => new PdfDictionary([
                'Font' => new PdfDictionary([$font['name'] => $font['object']]),
            ]),
        ]));
    }

    /**
     * Read font, size and color from the default appearance string.
     *
     * Only these are taken over, never the string itself, since it comes from
     * the file and would end up in a content stream.
     *
     * @return array{font: string, size: float, color: string}
     */
    private function parseDefaultAppearance(FieldNode $field, PdfDictionary $widget): array
    {
        $string = $this->tree->resolve(
            $widget->get('DA') ?? $field->attribute('DA') ?? $this->tree->getAcroForm()?->get('DA'),
        );
        $string = $string instanceof PdfString ? $string->getValue() : '';

        $result = ['font' => 'Helv', 'size' => 0.0, 'color' => '0 g'];
        $number = '-?(?:\d+\.?\d*|\.\d+)';

        if (preg_match_all("~/([^\\s/()<>\\[\\]{}%]+)\\s+($number)\\s+Tf\\b~", $string, $matches, PREG_SET_ORDER) > 0) {
            $match = $matches[count($matches) - 1];
            $result['font'] = PdfName::fromEncoded($match[1])->getValue();
            $result['size'] = min(1000.0, abs((float) $match[2]));
        }
        if (preg_match_all("~(?<![\\d.])(?:$number\\s+g|(?:$number\\s+){3}rg|(?:$number\\s+){4}k)\\b~", $string, $matches) > 0) {
            $result['color'] = $matches[0][count($matches[0]) - 1];
        }

        return $result;
    }

    /**
     * Find a font that can show the text: the requested one, Helvetica, or the
     * one that was given for other characters.
     *
     * @return array{name: string, object: PdfObject, metrics: Font}|null
     */
    private function selectFont(string $name, string $text): ?array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $encoded = TextString::toWinAnsi($text);
        if ($encoded === null) {
            return $this->selectGivenFont($text);
        }

        $resources = $this->tree->resolve($this->tree->getAcroForm()?->get('DR'));
        $fonts = $resources instanceof PdfDictionary ? $this->tree->resolve($resources->get('Font')) : null;
        $object = $fonts instanceof PdfDictionary ? $fonts->get($name) : null;
        $font = $this->tree->resolve($object);

        if ($object !== null && $font instanceof PdfDictionary) {
            $baseFont = $this->tree->resolve($font->get('BaseFont'));
            $encoding = $this->tree->resolve($font->get('Encoding'));
            $isWinAnsi = $encoding instanceof PdfName && $encoding->getValue() === 'WinAnsiEncoding';
            $isAscii = preg_match('/^[\n -~]*$/D', $encoded) === 1;

            // Other fonts may lack glyphs or have widths that are unknown here.
            if (
                $font->getSubtype() === 'Type1'
                && $baseFont instanceof PdfName
                && !$encoding instanceof PdfDictionary
                && ($isWinAnsi || $isAscii)
            ) {
                try {
                    $metrics = FontFactory::create($baseFont->getValue());
                    return ['name' => $name, 'object' => $object, 'metrics' => $metrics];
                } catch (\InvalidArgumentException) {
                    // Not a standard font.
                }
            }
        }

        return [
            'name' => 'PdfLibHelv',
            'object' => new PdfDictionary([
                'Type' => PdfName::create('Font'),
                'Subtype' => PdfName::create('Type1'),
                'BaseFont' => PdfName::create('Helvetica'),
                'Encoding' => PdfName::create('WinAnsiEncoding'),
            ]),
            'metrics' => FontFactory::create('Helvetica'),
        ];
    }

    /**
     * @return array{name: string, object: PdfObject, metrics: Font}|null
     */
    private function selectGivenFont(string $text): ?array
    {
        if ($this->font === null) {
            return null;
        }
        foreach (array_unique(mb_str_split(str_replace("\n", '', $text), 1, 'UTF-8')) as $character) {
            if (!$this->font->hasCharacter($character)) {
                return null;
            }
        }
        $this->fontReference ??= $this->update->reserveObject();

        return ['name' => 'PdfLibFont', 'object' => $this->fontReference, 'metrics' => $this->font];
    }

    /**
     * Choose the font size and break the text into lines.
     *
     * @return array{float, list<string>}
     */
    private function layOut(
        Font $font,
        string $text,
        float $size,
        float $width,
        float $height,
        bool $isMultiline,
        bool $isComb,
    ): array {
        if ($isMultiline) {
            $fixed = $size > 0;
            $size = $fixed ? $size : self::MAX_AUTO_FONT_SIZE;
            $lines = $this->wrap($font, $text, $size, $width);
            while (!$fixed && $size > self::MIN_FONT_SIZE && count($lines) * $size * self::LINE_HEIGHT > $height) {
                $size--;
                $lines = $this->wrap($font, $text, $size, $width);
            }

            return [$size, $lines];
        }

        if ($size <= 0) {
            $size = min(self::MAX_AUTO_FONT_SIZE, $height * 0.7);
            $textWidth = $font->getTextWidth($text, $size);
            if (!$isComb && $textWidth > $width) {
                $size *= $width / $textWidth;
            }
            $size = max(self::MIN_FONT_SIZE, $size);
        }

        return [$size, [$text]];
    }

    /**
     * @return list<string>
     */
    private function wrap(Font $font, string $text, float $size, float $width): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $paragraph) {
            $line = '';
            foreach (explode(' ', $paragraph) as $index => $word) {
                $candidate = $index === 0 ? $word : "$line $word";
                if ($index > 0 && $font->getTextWidth($candidate, $size) > $width) {
                    $lines[] = $line;
                    $candidate = $word;
                }
                $line = $candidate;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     */
    private function drawLines(
        Font $font,
        array $lines,
        float $size,
        float $width,
        float $height,
        float $padding,
        int $alignment,
        bool $isMultiline,
    ): string {
        $y = $isMultiline
            ? $height - $padding - self::ASCENT * $size
            : ($height - (self::ASCENT - self::DESCENT) * $size) / 2;

        $content = '';
        foreach ($lines as $line) {
            $x = $this->align($font, $line, $size, $width, $padding, $alignment);
            $content .= $this->showText($font, $line, $x, $y);
            $y -= $size * self::LINE_HEIGHT;
        }

        return $content;
    }

    private function align(Font $font, string $text, float $size, float $width, float $padding, int $alignment): float
    {
        $free = $width - $font->getTextWidth($text, $size);

        return match ($alignment) {
            TextField::ALIGN_CENTER => $free / 2,
            TextField::ALIGN_RIGHT => $free - $padding,
            default => $padding,
        };
    }

    private function drawComb(Font $font, string $text, float $size, float $cellWidth, float $height): string
    {
        $y = ($height - (self::ASCENT - self::DESCENT) * $size) / 2;
        $content = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $index => $character) {
            $x = $cellWidth * $index + ($cellWidth - $font->getTextWidth($character, $size)) / 2;
            $content .= $this->showText($font, $character, $x, $y);
        }

        return $content;
    }

    private function showText(Font $font, string $text, float $x, float $y): string
    {
        $string = $font instanceof EmbeddableFont
            ? PdfString::hex($font->encodeText($text))
            : PdfString::literal((string) TextString::toWinAnsi($text));

        return sprintf(
            "1 0 0 1 %s Tm\n%s Tj\n",
            $this->format($x, $y),
            (new ObjectWriter())->write($string),
        );
    }

    /**
     * Draw background and border.
     */
    private function drawBox(PdfDictionary $style, float $width, float $height, float $borderWidth): string
    {
        $content = '';
        $background = $this->getColor($style->get('BG'), ['g', 'rg', 'k']);
        if ($background !== null) {
            $content .= "q\n$background\n" . $this->format(0, 0, $width, $height) . " re f\nQ\n";
        }

        $border = $this->getColor($style->get('BC'), ['G', 'RG', 'K']);
        if ($border !== null && $borderWidth > 0) {
            $content .= "q\n$border\n" . $this->format($borderWidth) . " w\n"
                . $this->format($borderWidth / 2, $borderWidth / 2, $width - $borderWidth, $height - $borderWidth)
                . " re S\nQ\n";
        }

        return $content;
    }

    /**
     * @param array{string, string, string} $operators For gray, RGB and CMYK
     */
    private function getColor(?PdfObject $color, array $operators): ?string
    {
        $values = $this->getNumbers($color);
        $operator = [1 => $operators[0], 3 => $operators[1], 4 => $operators[2]][count($values)] ?? null;

        return $operator === null ? null : $this->format(...$values) . " $operator";
    }

    private function getBorderWidth(PdfDictionary $widget): float
    {
        $style = $this->tree->resolve($widget->get('BS'));
        $width = $style instanceof PdfDictionary ? $this->tree->resolve($style->get('W')) : null;

        return $width instanceof PdfNumber ? max(0.0, $width->toFloat()) : 1.0;
    }

    /**
     * @return list<float> Empty if the value is not an array of numbers
     */
    private function getNumbers(?PdfObject $array): array
    {
        $array = $this->tree->resolve($array);
        $numbers = [];
        foreach ($array instanceof PdfArray ? $array->getValue() : [] as $item) {
            $item = $this->tree->resolve($item);
            if (!$item instanceof PdfNumber) {
                return [];
            }
            $numbers[] = $item->toFloat();
        }

        return $numbers;
    }

    private function format(float ...$numbers): string
    {
        return implode(' ', array_map(static fn(float $number): string => sprintf('%.4F', $number), $numbers));
    }
}
