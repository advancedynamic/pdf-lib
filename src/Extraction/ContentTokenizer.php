<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfString;

/**
 * Splits a content stream (or a CMap, which has the same syntax) into operations.
 *
 * Operands are plain values: int or float for numbers, a PdfString for strings,
 * a PHP string with its leading slash for names, a list for arrays and a
 * ContentDictionary for dictionaries.
 *
 * @internal
 */
final class ContentTokenizer
{
    private const WHITESPACE = "\0\t\n\f\r ";
    private const DELIMITERS = "\0\t\n\f\r ()<>[]{}/%";
    private const MAX_OPERANDS = 200000;
    private const MAX_NESTING = 50;

    private int $position = 0;
    private int $length;

    /** @var list<mixed> */
    private array $operands = [];

    private int $valueCount = 0;

    private bool $hasMalformedNumbers = false;

    public function __construct(
        private readonly string $data,
    ) {
        $this->length = strlen($data);
    }

    /**
     * Read up to and including the next operator; null at the end of the data.
     *
     * An inline image is returned as the operator "BI" without its data.
     */
    public function next(): ?string
    {
        $this->operands = [];
        $this->valueCount = 0;

        while (true) {
            $token = $this->readToken(0);
            if ($token === null) {
                return null;
            }
            if ($token instanceof ContentOperator) {
                if ($token->name === 'BI') {
                    $this->skipInlineImage();
                }

                return $token->name;
            }
            $this->operands[] = $token;
        }
    }

    /**
     * Get the operands of the operator that next() returned.
     *
     * @return list<mixed>
     */
    public function getOperands(): array
    {
        return $this->operands;
    }

    /**
     * Check if a number so far was not written as PDF asks for it, such as "1e5" or "--5".
     */
    public function hasMalformedNumbers(): bool
    {
        return $this->hasMalformedNumbers;
    }

    /**
     * Read one operand or operator; null at the end of the data.
     */
    private function readToken(int $depth): mixed
    {
        while (true) {
            $this->skipWhitespace();
            if ($this->position >= $this->length) {
                return null;
            }

            $char = $this->data[$this->position];
            switch ($char) {
                case '(':
                    return $this->value($this->readLiteralString());
                case '/':
                    $this->position++;

                    return $this->value('/' . $this->decodeName($this->readRegular()));
                case '<':
                    if (($this->data[$this->position + 1] ?? '') === '<') {
                        $this->position += 2;

                        return $this->value($this->readDictionary($depth + 1));
                    }

                    return $this->value($this->readHexString());
                case '[':
                    $this->position++;

                    return $this->value($this->readArray($depth + 1));
                case ']':
                case ')':
                case '{':
                case '}':
                    // Stray delimiters are ignored, as viewers do.
                    $this->position++;
                    continue 2;
                case '>':
                    $this->position += ($this->data[$this->position + 1] ?? '') === '>' ? 2 : 1;
                    continue 2;
            }

            $token = $this->readRegular();
            $first = ord($char);
            if ($first <= 57 && ($first >= 48 || $char === '-' || $char === '.' || $char === '+')) {
                return $this->value($this->parseNumber($token));
            }

            return match ($token) {
                'true' => $this->value(true),
                'false' => $this->value(false),
                default => new ContentOperator($token),
            };
        }
    }

    /**
     * Count a value against the limit, so that hostile input cannot fill the memory.
     */
    private function value(mixed $value): mixed
    {
        if (++$this->valueCount > self::MAX_OPERANDS) {
            throw ParseException::invalidObject('Too many operands in a content stream', $this->position);
        }

        return $value;
    }

    private function skipWhitespace(): void
    {
        while (true) {
            $this->position += strspn($this->data, self::WHITESPACE, $this->position);
            if (($this->data[$this->position] ?? '') !== '%') {
                return;
            }
            $this->position += strcspn($this->data, "\r\n", $this->position);
        }
    }

    private function readRegular(): string
    {
        $count = strcspn($this->data, self::DELIMITERS, $this->position);
        $token = substr($this->data, $this->position, $count);
        $this->position += $count;

        return $token;
    }

    private function parseNumber(string $token): int|float
    {
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/D', $token) !== 1) {
            $this->hasMalformedNumbers = true;
        }

        // Malformed numbers such as "--5" or "1.2.3" are read up to the first problem.
        if (preg_match('/^([+-]*)(\d*)(\.\d*)?/', $token, $match) !== 1) {
            return 0;
        }

        $number = ($match[2] === '' ? '0' : $match[2]) . ($match[3] ?? '');
        $value = isset($match[3]) || strlen($match[2]) > 15 ? (float) $number : (int) $number;

        return str_starts_with($match[1], '-') ? -$value : $value;
    }

    private function decodeName(string $name): string
    {
        if (!str_contains($name, '#')) {
            return $name;
        }

        return (string) preg_replace_callback(
            '/#([0-9A-Fa-f]{2})/',
            static fn(array $match): string => chr((int) hexdec($match[1])),
            $name,
        );
    }

    private function readHexString(): PdfString
    {
        $end = strpos($this->data, '>', $this->position);
        $end = $end === false ? $this->length : $end;
        $hex = (string) preg_replace(
            '/[^0-9A-Fa-f]+/',
            '',
            substr($this->data, $this->position + 1, $end - $this->position - 1),
        );
        $this->position = $end + 1;

        return PdfString::hex((string) hex2bin(strlen($hex) % 2 === 0 ? $hex : $hex . '0'));
    }

    private function readLiteralString(): PdfString
    {
        $this->position++;
        $text = '';
        $depth = 1;

        while ($this->position < $this->length) {
            $count = strcspn($this->data, "()\\\r", $this->position);
            $text .= substr($this->data, $this->position, $count);
            $this->position += $count;

            $char = $this->data[$this->position++] ?? '';
            if ($char === '(') {
                $depth++;
                $text .= $char;
            } elseif ($char === ')') {
                if (--$depth === 0) {
                    break;
                }
                $text .= $char;
            } elseif ($char === "\r") {
                // Every end of line inside a string counts as a line feed.
                $this->skipLineFeed();
                $text .= "\n";
            } elseif ($char === '\\') {
                $text .= $this->readEscape();
            }
        }

        return PdfString::literal($text);
    }

    private function readEscape(): string
    {
        $digits = min(3, strspn($this->data, '01234567', $this->position, 3));
        if ($digits > 0) {
            $code = (int) octdec(substr($this->data, $this->position, $digits));
            $this->position += $digits;

            return chr($code & 0xFF);
        }

        $char = $this->data[$this->position++] ?? '';
        switch ($char) {
            case 'n':
                return "\n";
            case 'r':
                return "\r";
            case 't':
                return "\t";
            case 'b':
                return "\x08";
            case 'f':
                return "\f";
            case "\r":
                $this->skipLineFeed();

                return '';
            case "\n":
                return '';
            default:
                return $char;
        }
    }

    private function skipLineFeed(): void
    {
        if (($this->data[$this->position] ?? '') === "\n") {
            $this->position++;
        }
    }

    /**
     * @return list<mixed>
     */
    private function readArray(int $depth): array
    {
        $this->checkDepth($depth);
        $items = [];

        while (true) {
            $this->skipWhitespace();
            $char = $this->data[$this->position] ?? '';
            if ($char === '' || $char === ']') {
                $this->position++;

                return $items;
            }

            $start = $this->position;
            $item = $this->readToken($depth);
            if ($item instanceof ContentOperator) {
                if ($item->name === 'null') {
                    $items[] = null;
                    continue;
                }
                // The closing bracket is missing: give the operator back.
                $this->position = $start;

                return $items;
            }
            $items[] = $item;
        }
    }

    private function readDictionary(int $depth): ContentDictionary
    {
        $this->checkDepth($depth);
        $entries = [];

        while (true) {
            $this->skipWhitespace();
            if ($this->position >= $this->length || $this->data[$this->position] === '>') {
                $this->position += 2;

                return new ContentDictionary($entries);
            }

            $start = $this->position;
            $key = $this->readToken($depth);
            if (!is_string($key)) {
                if ($key instanceof ContentOperator) {
                    $this->position = $start;

                    return new ContentDictionary($entries);
                }
                continue;
            }

            $this->skipWhitespace();
            if (($this->data[$this->position] ?? '>') === '>') {
                continue;
            }
            $value = $this->readToken($depth);
            $entries[substr($key, 1)] = $value instanceof ContentOperator ? null : $value;
        }
    }

    private function checkDepth(int $depth): void
    {
        if ($depth > self::MAX_NESTING) {
            throw ParseException::invalidObject('Content stream is nested too deeply', $this->position);
        }
    }

    /**
     * Move behind the EI operator of an inline image.
     */
    private function skipInlineImage(): void
    {
        $entries = [];
        while (true) {
            $key = $this->readToken(0);
            if ($key === null) {
                return;
            }
            if ($key instanceof ContentOperator) {
                if ($key->name === 'ID') {
                    break;
                }
                continue;
            }
            if (is_string($key)) {
                $value = $this->readToken(0);
                if ($value instanceof ContentOperator && $value->name === 'ID') {
                    break;
                }
                $entries[substr($key, 1)] = $value;
            }
        }

        // One white-space character separates ID from the data.
        $start = $this->position + 1;
        $size = $this->inlineImageSize($entries);
        if ($size !== null && $size <= $this->length - $start
            && preg_match('/\G\s*EI(?=[\s\/%]|$)/', $this->data, $match, 0, $start + $size) === 1) {
            $this->position = $start + $size + strlen($match[0]);

            return;
        }

        // Otherwise take the first EI that is followed by something like operators.
        $offset = max(0, $start - 1);
        while (preg_match('/\sEI(?=\s|$)/', $this->data, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $end = $match[0][1] + 3;
            if (preg_match('/[^\t\n\f\r\x20-\x7E]/', substr($this->data, $end, 12)) === 0) {
                $this->position = $end;

                return;
            }
            $offset = $end;
        }

        $this->position = $this->length;
    }

    /**
     * Get the size of the image data, if the dictionary allows to compute it.
     *
     * @param array<array-key, mixed> $entries
     */
    private function inlineImageSize(array $entries): ?int
    {
        $length = $entries['L'] ?? $entries['Length'] ?? null;
        if (is_int($length) && $length >= 0) {
            return $length;
        }

        $width = $entries['W'] ?? $entries['Width'] ?? null;
        $height = $entries['H'] ?? $entries['Height'] ?? null;
        if (isset($entries['F']) || isset($entries['Filter']) || !is_int($width) || !is_int($height)
            || $width < 1 || $height < 1 || $width > $this->length * 8 || $height > $this->length) {
            return null;
        }

        if (($entries['IM'] ?? $entries['ImageMask'] ?? false) === true) {
            $bits = 1;
        } else {
            $components = match ($entries['CS'] ?? $entries['ColorSpace'] ?? null) {
                '/G', '/DeviceGray' => 1,
                '/RGB', '/DeviceRGB' => 3,
                '/CMYK', '/DeviceCMYK' => 4,
                default => null,
            };
            $depth = $entries['BPC'] ?? $entries['BitsPerComponent'] ?? null;
            if ($components === null || !is_int($depth) || $depth < 1 || $depth > 16) {
                return null;
            }
            $bits = $components * $depth;
        }

        return intdiv($width * $bits + 7, 8) * $height;
    }
}
