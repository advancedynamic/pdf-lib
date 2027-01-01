<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfString;

/**
 * A character map: splits strings into codes and maps codes to text or CIDs.
 *
 * @internal
 */
final class CMap
{
    private const MAX_ENTRIES = 100_000;

    /** Steps back over earlier ranges when ranges overlap. */
    private const MAX_OVERLAP = 64;

    /** @var array<string, array{int, int, int}> Code length, first and last code */
    private array $codespaces = [];

    /** @var array<int, string|int> Text or CID by code key */
    private array $single = [];

    /** @var list<array{int, int, string|int|list<mixed>}> First key, last key and target */
    private array $ranges = [];

    /** @var list<int> Highest last key up to each range */
    private array $reach = [];

    private bool $sorted = true;
    private int $entryCount = 0;
    private bool $vertical = false;

    /** Codes are UTF-16 and map to themselves. */
    private bool $unicodeCodes = false;

    private bool $identity = false;

    private function __construct() {}

    /**
     * Parse an embedded CMap.
     */
    public static function parse(string $data): self
    {
        $map = new self();
        $tokenizer = new ContentTokenizer($data);

        while (($operator = $tokenizer->next()) !== null) {
            $operands = $tokenizer->getOperands();
            switch ($operator) {
                case 'endcodespacerange':
                    $map->addCodespaces($operands);
                    break;
                case 'endbfchar':
                case 'endcidchar':
                    for ($i = 0, $count = count($operands) - 1; $i < $count; $i += 2) {
                        $map->addRange($operands[$i], $operands[$i], $operands[$i + 1]);
                    }
                    break;
                case 'endbfrange':
                case 'endcidrange':
                    for ($i = 0, $count = count($operands) - 2; $i < $count; $i += 3) {
                        $map->addRange($operands[$i], $operands[$i + 1], $operands[$i + 2]);
                    }
                    break;
                case 'def':
                    if (($operands[0] ?? null) === '/WMode') {
                        $map->vertical = ($operands[1] ?? 0) === 1;
                    }
                    break;
                case 'usecmap':
                    $name = $operands[count($operands) - 1] ?? null;
                    if (is_string($name)) {
                        $base = self::predefined(substr($name, 1));
                        if ($base === null) {
                            // "Adobe-Identity-UCS" and similar names refer to the map itself.
                            break;
                        }
                        $map->codespaces += $base->codespaces;
                        $map->identity = $map->identity || $base->identity;
                        $map->unicodeCodes = $map->unicodeCodes || $base->unicodeCodes;
                        $map->vertical = $map->vertical || $base->vertical;
                    }
                    break;
            }
        }

        return $map;
    }

    /**
     * Get a predefined CMap; null if it is not supported.
     */
    public static function predefined(string $name): ?self
    {
        $map = new self();
        $map->vertical = str_ends_with($name, '-V');

        if ($name === 'Identity-H' || $name === 'Identity-V') {
            $map->identity = true;
            $map->codespaces['2:0'] = [2, 0, 0xFFFF];

            return $map;
        }

        if (preg_match('/^Uni(?:GB|CNS|JIS|JIS2004|KS)-(UCS2|UTF16)(?:-HW)?-[HV]$/', $name, $match) === 1) {
            $map->unicodeCodes = true;
            $map->codespaces['2:0'] = [2, 0, 0xFFFF];
            if ($match[1] === 'UTF16') {
                // Surrogate pairs are codes of four bytes.
                $map->codespaces = [
                    '2:0' => [2, 0, 0xD7FF],
                    '2:1' => [2, 0xE000, 0xFFFF],
                    '4:0' => [4, 0xD800DC00, 0xDBFFDFFF],
                ];
            }

            return $map;
        }

        return null;
    }

    /**
     * Check if the codes themselves are Unicode, as in "UniJIS-UTF16-H".
     */
    public function hasUnicodeCodes(): bool
    {
        return $this->unicodeCodes;
    }

    public function isVertical(): bool
    {
        return $this->vertical;
    }

    public function hasCodespaces(): bool
    {
        return $this->codespaces !== [];
    }

    /**
     * Split a string into character codes.
     *
     * @return list<string> Bytes of each code
     */
    public function split(string $bytes): array
    {
        $codes = [];
        $length = strlen($bytes);
        $sizes = array_values(array_unique(array_column($this->codespaces, 0)));
        sort($sizes);

        // The usual case: all codes have the same length.
        if (count($sizes) < 2) {
            return $length === 0 ? [] : str_split($bytes, max(1, $sizes[0] ?? 2));
        }

        for ($position = 0; $position < $length;) {
            $size = $sizes[0];
            foreach ($sizes as $candidate) {
                if ($position + $candidate <= $length && $this->inCodespace(substr($bytes, $position, $candidate))) {
                    $size = $candidate;
                    break;
                }
            }
            $codes[] = substr($bytes, $position, $size);
            $position += $size;
        }

        return $codes;
    }

    /**
     * Get the text of a character code; null if the map has none.
     */
    public function toText(string $code): ?string
    {
        [$target, $offset] = $this->find($code);
        if (is_array($target)) {
            $target = $target[$offset] ?? null;
            $target = $target instanceof PdfString ? $target->getValue() : null;
            $offset = 0;
        }
        if (!is_string($target) || $target === '') {
            return $this->unicodeCodes || $this->identity ? Encodings::fromUtf16($code) : null;
        }

        return Encodings::fromUtf16($offset === 0 ? $target : self::increment($target, $offset));
    }

    /**
     * Get the CID of a character code; 0 if the map has none.
     */
    public function toCid(string $code): int
    {
        [$target, $offset] = $this->find($code);

        return match (true) {
            is_int($target) => $target + $offset,
            $this->identity => self::number($code),
            default => 0,
        };
    }

    /**
     * @return array{mixed, int} Target and distance from the first code of its range
     */
    private function find(string $code): array
    {
        $key = self::key($code);
        if (isset($this->single[$key])) {
            return [$this->single[$key], 0];
        }

        $this->sortRanges();
        $low = 0;
        $high = count($this->ranges);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->ranges[$middle][0] <= $key) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        for ($i = $low - 1, $steps = 0; $i >= 0 && $steps < self::MAX_OVERLAP; $i--, $steps++) {
            if ($this->reach[$i] < $key) {
                break;
            }
            if ($this->ranges[$i][1] >= $key) {
                return [$this->ranges[$i][2], $key - $this->ranges[$i][0]];
            }
        }

        return [null, 0];
    }

    private function sortRanges(): void
    {
        if ($this->sorted) {
            return;
        }

        usort($this->ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $this->reach = [];
        $highest = 0;
        foreach ($this->ranges as $range) {
            $highest = max($highest, $range[1]);
            $this->reach[] = $highest;
        }
        $this->sorted = true;
    }

    private function inCodespace(string $code): bool
    {
        foreach ($this->codespaces as [$size, $low, $high]) {
            if ($size !== strlen($code)) {
                continue;
            }
            // Each byte has to be inside its own range.
            for ($i = 0, $inside = true; $i < $size && $inside; $i++) {
                $shift = 8 * ($size - 1 - $i);
                $byte = ord($code[$i]);
                $inside = $byte >= ($low >> $shift & 0xFF) && $byte <= ($high >> $shift & 0xFF);
            }
            if ($inside) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<mixed> $operands
     */
    private function addCodespaces(array $operands): void
    {
        for ($i = 0, $count = count($operands) - 1; $i < $count; $i += 2) {
            [$low, $high] = [$operands[$i], $operands[$i + 1]];
            if (!$low instanceof PdfString || !$high instanceof PdfString) {
                continue;
            }
            $size = $low->length();
            if ($size < 1 || $size > 4 || $high->length() !== $size || count($this->codespaces) >= 256) {
                continue;
            }
            $this->codespaces[$size . ':' . $low->getValue()] = [
                $size,
                self::number($low->getValue()),
                self::number($high->getValue()),
            ];
        }
    }

    private function addRange(mixed $low, mixed $high, mixed $target): void
    {
        if (++$this->entryCount > self::MAX_ENTRIES) {
            throw ParseException::corruptedFile('Too many entries in a CMap');
        }
        if (!$low instanceof PdfString || !$high instanceof PdfString
            || $low->length() < 1 || $low->length() > 4 || $low->length() !== $high->length()) {
            return;
        }

        if ($target instanceof PdfString) {
            $target = $target->getValue();
        } elseif (!is_int($target) && !is_array($target)) {
            return;
        }

        $first = self::key($low->getValue());
        $last = self::key($high->getValue());
        if ($first === $last && !is_array($target)) {
            $this->single[$first] = $target;
        } elseif ($last >= $first) {
            $this->ranges[] = [$first, $last, is_array($target) ? array_values($target) : $target];
            $this->sorted = false;
        }
    }

    /**
     * Add an offset to the last UTF-16 unit of a target.
     */
    private static function increment(string $target, int $offset): string
    {
        $size = min(2, strlen($target));
        $value = self::number(substr($target, -$size)) + $offset;

        return substr($target, 0, -$size) . ($size === 1 ? chr($value & 0xFF) : pack('n', $value & 0xFFFF));
    }

    /**
     * Make an array key that differs for codes of different lengths.
     */
    private static function key(string $code): int
    {
        return strlen($code) << 32 | self::number($code);
    }

    private static function number(string $bytes): int
    {
        $number = 0;
        for ($i = 0, $length = strlen($bytes); $i < $length; $i++) {
            $number = ($number << 8 | ord($bytes[$i])) & 0xFFFFFFFF;
        }

        return $number;
    }
}
