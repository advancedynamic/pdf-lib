<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfString;

/**
 * Runs content streams and collects the text they draw.
 *
 * @internal
 */
final class ContentInterpreter
{
    private const MAX_FORM_DEPTH = 20;
    private const MAX_STATES = 1000;
    private const MAX_BYTES = 64 * 1024 * 1024;
    private const MAX_OPERATIONS = 5_000_000;
    /** Setting up a form takes as long as this number of other operations. */
    private const FORM_COST = 100;

    private const MAX_TEXT_BYTES = 1_000_000;
    private const MAX_WORDS = 100_000;

    /** Largest gap inside a word, in parts of the font size. */
    private const WORD_GAP = 0.15;

    private const LIMIT = 1e7;

    /** @var array{float, float, float, float, float, float} */
    private array $matrix;

    private ?TextFont $font = null;
    private float $size = 0.0;
    private float $charSpacing = 0.0;
    private float $wordSpacing = 0.0;
    private float $scale = 1.0;
    private float $leading = 0.0;
    private float $rise = 0.0;

    /** @var array{float, float, float, float, float, float} */
    private array $textMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var array{float, float, float, float, float, float} */
    private array $lineMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var list<array{array{float, float, float, float, float, float}, ?TextFont, float, float, float, float, float, float}> */
    private array $states = [];

    /** @var list<array{?string, int}> Replacement text and first piece of each open marked content */
    private array $marks = [];

    /** @var list<TextPiece> */
    private array $pieces = [];

    private ?TextPiece $word = null;
    private float $endX = 0.0;
    private float $endY = 0.0;
    private bool $space = false;

    /** @var array<int, true> Object numbers of the forms being drawn */
    private array $activeForms = [];

    private int $byteCount = 0;
    private int $operationCount = 0;
    private int $textBytes = 0;
    private TextFont $fallback;

    /**
     * @param \Closure(PdfDictionary): TextFont $loadFont
     * @param array{float, float, float, float, float, float} $matrix From user space to the page as displayed
     */
    public function __construct(
        private readonly ObjectResolver $resolver,
        private readonly \Closure $loadFont,
        array $matrix,
    ) {
        $this->matrix = $matrix;
        $this->fallback = TextFont::fallback();
    }

    /**
     * @return list<TextPiece>
     */
    public function run(string $content, ?PdfDictionary $resources): array
    {
        $this->execute($content, $resources);
        $this->endWord();
        while ($this->marks !== []) {
            $this->endMark();
        }

        return $this->pieces;
    }

    private function execute(string $content, ?PdfDictionary $resources): void
    {
        $this->byteCount += strlen($content);
        if ($this->byteCount > self::MAX_BYTES) {
            throw ParseException::corruptedFile('The content of a page is too large');
        }

        $tokenizer = new ContentTokenizer($content);
        $stateCount = count($this->states);
        $markCount = count($this->marks);

        while (($operator = $tokenizer->next()) !== null) {
            if (++$this->operationCount > self::MAX_OPERATIONS) {
                throw ParseException::corruptedFile('The content of a page has too many operations');
            }
            $this->operate($operator, $tokenizer->getOperands(), $resources, $stateCount, $markCount);
        }

        // Content has to leave the stacks as it found them.
        if (count($this->states) > $stateCount) {
            $this->restore($this->states[$stateCount]);
            $this->states = array_slice($this->states, 0, $stateCount);
        }
        while (count($this->marks) > $markCount) {
            $this->endMark();
        }
    }

    /**
     * @param list<mixed> $operands
     */
    private function operate(
        string $operator,
        array $operands,
        ?PdfDictionary $resources,
        int $stateCount,
        int $markCount,
    ): void {
        switch ($operator) {
            case 'Tj':
                $this->show($operands[0] ?? null);
                break;
            case 'TJ':
                $this->showWithAdjustments($operands[0] ?? null);
                break;
            case "'":
                $this->nextLine(0.0, -$this->leading);
                $this->show($operands[0] ?? null);
                break;
            case '"':
                $this->wordSpacing = self::float($operands[0] ?? 0);
                $this->charSpacing = self::float($operands[1] ?? 0);
                $this->nextLine(0.0, -$this->leading);
                $this->show($operands[2] ?? null);
                break;
            case 'Td':
                $this->nextLine(self::float($operands[0] ?? 0), self::float($operands[1] ?? 0));
                break;
            case 'TD':
                $this->leading = -self::float($operands[1] ?? 0);
                $this->nextLine(self::float($operands[0] ?? 0), -$this->leading);
                break;
            case 'T*':
                $this->nextLine(0.0, -$this->leading);
                break;
            case 'Tm':
                $matrix = self::matrix($operands);
                if ($matrix !== null) {
                    $this->textMatrix = $this->lineMatrix = $matrix;
                }
                break;
            case 'BT':
                $this->textMatrix = $this->lineMatrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                break;
            case 'Tf':
                $this->selectFont($operands[0] ?? null, $resources);
                $this->size = self::float($operands[1] ?? 0);
                break;
            case 'Tc':
                $this->charSpacing = self::float($operands[0] ?? 0);
                break;
            case 'Tw':
                $this->wordSpacing = self::float($operands[0] ?? 0);
                break;
            case 'Tz':
                $this->scale = self::float($operands[0] ?? 100) / 100;
                break;
            case 'TL':
                $this->leading = self::float($operands[0] ?? 0);
                break;
            case 'Ts':
                $this->rise = self::float($operands[0] ?? 0);
                break;
            case 'q':
                if (count($this->states) >= self::MAX_STATES) {
                    throw ParseException::corruptedFile('Graphics states are nested too deeply');
                }
                $this->states[] = $this->save();
                break;
            case 'Q':
                $state = count($this->states) > $stateCount ? array_pop($this->states) : null;
                if ($state !== null) {
                    $this->restore($state);
                }
                break;
            case 'cm':
                $matrix = self::matrix($operands);
                if ($matrix !== null) {
                    $this->matrix = self::multiply($matrix, $this->matrix);
                }
                break;
            case 'gs':
                $this->applyGraphicsState($operands[0] ?? null, $resources);
                break;
            case 'Do':
                $this->drawForm($operands[0] ?? null, $resources);
                break;
            case 'BMC':
            case 'BDC':
                if (count($this->marks) >= self::MAX_STATES) {
                    throw ParseException::corruptedFile('Marked content is nested too deeply');
                }
                $text = $this->actualText($operands[1] ?? null, $resources);
                if ($text !== null) {
                    $this->endWord();
                }
                $this->marks[] = [$text, count($this->pieces)];
                break;
            case 'EMC':
                if (count($this->marks) > $markCount) {
                    $this->endMark();
                }
                break;
        }
    }

    private function show(mixed $string): void
    {
        $font = $this->font;
        if (!$string instanceof PdfString || $font === null || $this->size === 0.0) {
            return;
        }

        $this->textBytes += $string->length();
        if ($this->textBytes > self::MAX_TEXT_BYTES) {
            throw ParseException::corruptedFile('The text of a page is too large');
        }

        $glyphs = $font->decode($string->getValue());
        $matrix = self::multiply($this->textMatrix, $this->matrix);
        $vertical = $font->isVertical();
        $size = abs($this->size) * $font->getSizeFactor() * hypot($matrix[2], $matrix[3]);

        // The direction in which the text advances, and the length of one text unit.
        $direction = $vertical
            ? [-$matrix[2] * $this->size, -$matrix[3] * $this->size]
            : [$matrix[0] * $this->size * $this->scale, $matrix[1] * $this->size * $this->scale];
        $length = hypot($direction[0], $direction[1]);
        $visible = $length > 1e-6 && $size > 1e-3 && $size < self::LIMIT && $length < self::LIMIT;
        $unitX = $visible ? $direction[0] / $length : 1.0;
        $unitY = $visible ? $direction[1] / $length : 0.0;
        $angle = rad2deg(atan2($unitY, $unitX));

        $tx = $ty = 0.0;
        foreach ($glyphs as [$text, $width, $isSpace]) {
            $spacing = $this->charSpacing + ($isSpace ? $this->wordSpacing : 0.0);
            if ($vertical) {
                $x = $tx;
                $y = $ty;
                $extent = $length;
                $ty += -$this->size + $spacing;
            } else {
                $x = $tx;
                $y = $this->rise;
                $extent = $width / 1000 * $length;
                $tx += ($width / 1000 * $this->size + $spacing) * $this->scale;
            }

            if (!$visible) {
                continue;
            }

            $pageX = $matrix[0] * $x + $matrix[2] * $y + $matrix[4];
            $pageY = $matrix[1] * $x + $matrix[3] * $y + $matrix[5];
            if (abs($pageX) < self::LIMIT && abs($pageY) < self::LIMIT && $extent < self::LIMIT) {
                $nextX = $matrix[0] * $tx + $matrix[2] * ($vertical ? $ty : $y) + $matrix[4];
                $nextY = $matrix[1] * $tx + $matrix[3] * ($vertical ? $ty : $y) + $matrix[5];
                $this->addGlyph($text, $pageX, $pageY, $extent, $size, $angle, $unitX, $unitY, $nextX, $nextY);
            }
        }

        $this->moveText($tx, $ty);
    }

    /**
     * Append a character to the current word or start a new one.
     */
    private function addGlyph(
        string $text,
        float $x,
        float $y,
        float $extent,
        float $size,
        float $angle,
        float $unitX,
        float $unitY,
        float $nextX,
        float $nextY,
    ): void {
        if ($text === '') {
            return;
        }
        if (preg_match('/^[\s\x{A0}\x{2000}-\x{200B}\x{3000}]+$/u', $text) === 1) {
            $this->endWord();
            $this->space = true;

            return;
        }

        $word = $this->word;
        if ($word !== null) {
            $along = ($x - $this->endX) * $unitX + ($y - $this->endY) * $unitY;
            $across = ($y - $this->endY) * $unitX - ($x - $this->endX) * $unitY;
            if ($word->font !== $this->font || abs($word->angle - $angle) > 0.5
                || abs($word->size - $size) > 0.02 * $size || abs($across) > 0.05 * $size
                || $along > self::WORD_GAP * $size || $along < -0.3 * $size) {
                $this->endWord();
                $word = null;
            }
        }

        if ($word === null) {
            if (count($this->pieces) >= self::MAX_WORDS) {
                throw ParseException::corruptedFile('A page has too many words');
            }
            $word = new TextPiece(
                '',
                $x,
                $y,
                $size,
                $angle,
                $this->font ?? $this->fallback,
                count($this->pieces),
            );
            $word->afterSpace = $this->space;
            $this->word = $word;
            $this->space = false;
        }

        $word->text .= $text;
        $word->width = ($x - $word->x) * $unitX + ($y - $word->y) * $unitY + $extent;

        // Small letter spacing belongs to the word; wide spacing separates its letters.
        $advance = ($nextX - $x) * $unitX + ($nextY - $y) * $unitY;
        $limit = $extent + 0.5 * $size;
        $advance = $advance > $limit ? $extent : $advance;
        $this->endX = $x + $advance * $unitX;
        $this->endY = $y + $advance * $unitY;
    }

    private function endWord(): void
    {
        if ($this->word !== null) {
            $this->pieces[] = $this->word;
            $this->word = null;
        }
    }

    private function showWithAdjustments(mixed $items): void
    {
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ($item instanceof PdfString) {
                $this->show($item);
            } elseif (is_int($item) || is_float($item)) {
                $distance = -$item / 1000 * $this->size;
                if ($this->font?->isVertical() === true) {
                    $this->moveText(0.0, $distance);
                } else {
                    $this->moveText($distance * $this->scale, 0.0);
                }
            }
        }
    }

    private function moveText(float $x, float $y): void
    {
        $this->textMatrix[4] += $x * $this->textMatrix[0] + $y * $this->textMatrix[2];
        $this->textMatrix[5] += $x * $this->textMatrix[1] + $y * $this->textMatrix[3];
    }

    private function nextLine(float $x, float $y): void
    {
        $this->textMatrix = $this->lineMatrix;
        $this->moveText($x, $y);
        $this->lineMatrix = $this->textMatrix;
    }

    private function selectFont(mixed $name, ?PdfDictionary $resources): void
    {
        $dictionary = is_string($name)
            ? $this->resolver->dictionary($this->resolver->dictionary($resources, 'Font'), substr($name, 1))
            : null;
        $this->font = $dictionary === null ? $this->fallback : ($this->loadFont)($dictionary);
    }

    private function applyGraphicsState(mixed $name, ?PdfDictionary $resources): void
    {
        if (!is_string($name)) {
            return;
        }

        $states = $this->resolver->dictionary($resources, 'ExtGState');
        $items = $this->resolver->items(
            $this->resolver->dictionary($states, substr($name, 1))?->get('Font'),
        );
        $size = $items[1] ?? null;
        if (isset($items[0]) && $items[0] instanceof PdfDictionary && $size instanceof PdfNumber) {
            $this->font = ($this->loadFont)($items[0]);
            $this->size = self::float($size->getValue());
        }
    }

    private function drawForm(mixed $name, ?PdfDictionary $resources): void
    {
        if (!is_string($name)) {
            return;
        }

        $form = $this->resolver->stream($this->resolver->dictionary($resources, 'XObject'), substr($name, 1));
        if ($form === null || $this->resolver->name($form->getDictionary(), 'Subtype') !== 'Form') {
            return;
        }

        $id = $form->getObjectNumber() ?? -spl_object_id($form);
        if (isset($this->activeForms[$id])) {
            return; // A form that draws itself.
        }
        if (count($this->activeForms) >= self::MAX_FORM_DEPTH) {
            throw ParseException::corruptedFile('Form XObjects are nested too deeply');
        }

        $this->operationCount += self::FORM_COST;
        $dictionary = $form->getDictionary();
        $state = $this->save();
        $text = [$this->textMatrix, $this->lineMatrix];
        $matrix = self::matrix($this->resolver->numbers($dictionary, 'Matrix', 6) ?? []);
        if ($matrix !== null) {
            $this->matrix = self::multiply($matrix, $this->matrix);
        }

        $this->activeForms[$id] = true;
        // A form without resources of its own uses those of the page.
        $this->execute($this->resolver->decode($form), $this->resolver->dictionary($dictionary, 'Resources') ?? $resources);
        unset($this->activeForms[$id]);

        $this->restore($state);
        [$this->textMatrix, $this->lineMatrix] = $text;
    }

    /**
     * Get the replacement text of marked content.
     */
    private function actualText(mixed $properties, ?PdfDictionary $resources): ?string
    {
        $value = null;
        if ($properties instanceof ContentDictionary) {
            $value = $properties->entries['ActualText'] ?? null;
        } elseif (is_string($properties)) {
            $dictionary = $this->resolver->dictionary(
                $this->resolver->dictionary($resources, 'Properties'),
                substr($properties, 1),
            );
            $value = $this->resolver->resolve($dictionary?->get('ActualText'));
        }
        if (!$value instanceof PdfString) {
            return null;
        }

        $bytes = $value->getValue();
        $text = match (true) {
            str_starts_with($bytes, "\xFE\xFF") => Encodings::fromUtf16(substr($bytes, 2)),
            str_starts_with($bytes, "\xEF\xBB\xBF") => substr($bytes, 3),
            // PDFDocEncoding differs from WinAnsiEncoding only in rare symbols.
            default => implode('', array_map(
                static fn(string $byte): string => (Encodings::get('WinAnsiEncoding') ?? [])[ord($byte)] ?? '',
                $bytes === '' ? [] : str_split($bytes),
            )),
        };

        return preg_match('//u', $text) === 1
            ? (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', strtr($text, "\t\n\r", '   '))
            : null;
    }

    /**
     * Close marked content and put its replacement text in place of what was drawn.
     */
    private function endMark(): void
    {
        $mark = array_pop($this->marks);
        if ($mark === null || $mark[0] === null) {
            return;
        }

        $this->endWord();
        [$text, $first] = $mark;
        $drawn = array_splice($this->pieces, $first);
        if ($drawn === [] || trim($text) === '') {
            $this->space = $this->space || $text !== '';

            return;
        }

        $piece = $drawn[0];
        $last = $drawn[count($drawn) - 1];
        $piece->text = trim($text);
        $piece->width = max($piece->width, hypot($last->x - $piece->x, $last->y - $piece->y) + $last->width);
        $this->pieces[] = $piece;
    }

    /**
     * @return array{array{float, float, float, float, float, float}, ?TextFont, float, float, float, float, float, float}
     */
    private function save(): array
    {
        return [
            $this->matrix, $this->font, $this->size, $this->charSpacing,
            $this->wordSpacing, $this->scale, $this->leading, $this->rise,
        ];
    }

    /**
     * @param array{array{float, float, float, float, float, float}, ?TextFont, float, float, float, float, float, float} $state
     */
    private function restore(array $state): void
    {
        [
            $this->matrix, $this->font, $this->size, $this->charSpacing,
            $this->wordSpacing, $this->scale, $this->leading, $this->rise,
        ] = $state;
    }

    /**
     * @param array<mixed> $operands
     * @return array{float, float, float, float, float, float}|null
     */
    private static function matrix(array $operands): ?array
    {
        if (count($operands) < 6) {
            return null;
        }

        return [
            self::float($operands[0] ?? 0), self::float($operands[1] ?? 0), self::float($operands[2] ?? 0),
            self::float($operands[3] ?? 0), self::float($operands[4] ?? 0), self::float($operands[5] ?? 0),
        ];
    }

    /**
     * @param array{float, float, float, float, float, float} $a
     * @param array{float, float, float, float, float, float} $b
     * @return array{float, float, float, float, float, float}
     */
    private static function multiply(array $a, array $b): array
    {
        return [
            self::limit($a[0] * $b[0] + $a[1] * $b[2]),
            self::limit($a[0] * $b[1] + $a[1] * $b[3]),
            self::limit($a[2] * $b[0] + $a[3] * $b[2]),
            self::limit($a[2] * $b[1] + $a[3] * $b[3]),
            self::limit($a[4] * $b[0] + $a[5] * $b[2] + $b[4]),
            self::limit($a[4] * $b[1] + $a[5] * $b[3] + $b[5]),
        ];
    }

    private static function float(mixed $value): float
    {
        return is_int($value) || is_float($value) ? self::limit((float) $value) : 0.0;
    }

    /**
     * Keep numbers in a range where calculations cannot overflow.
     */
    private static function limit(float $value): float
    {
        return max(-1e12, min(1e12, $value));
    }
}
