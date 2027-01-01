<?php

declare(strict_types=1);

namespace PdfLib\Parser;

use PdfLib\Exception\ParseException;

/**
 * PDF Lexer - Tokenizes PDF byte stream.
 *
 * Handles PDF's lexical structure including:
 * - Whitespace and comments
 * - Delimiters
 * - Regular characters
 * - Tokens (numbers, names, keywords)
 */
final class Lexer
{
    private string $data;
    private int $length;
    private int $position = 0;

    /**
     * PDF whitespace characters.
     */
    private const WHITESPACE = "\x00\t\n\x0C\r ";

    /**
     * PDF delimiter characters.
     */
    private const DELIMITERS = '()<>[]{}/%';

    public function __construct(string $data)
    {
        $this->data = $data;
        $this->length = strlen($data);
    }

    /**
     * Get current position in the stream.
     */
    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Set position in the stream.
     *
     * A position behind the last byte means the end of the stream.
     *
     * @throws ParseException if the position is negative
     */
    public function setPosition(int $position): void
    {
        if ($position < 0) {
            throw new ParseException("Invalid offset $position");
        }

        $this->position = min($position, $this->length);
    }

    /**
     * Check if we've reached the end of the stream.
     */
    public function isEof(): bool
    {
        return $this->position >= $this->length;
    }

    /**
     * Get total length of the data.
     */
    public function getLength(): int
    {
        return $this->length;
    }

    /**
     * Read a single byte without advancing position.
     */
    public function peek(): ?string
    {
        if ($this->isEof()) {
            return null;
        }
        return $this->data[$this->position];
    }

    /**
     * Peek at a byte at offset from current position.
     */
    public function peekAt(int $offset): ?string
    {
        $pos = $this->position + $offset;
        if ($pos < 0 || $pos >= $this->length) {
            return null;
        }
        return $this->data[$pos];
    }

    /**
     * Read a single byte and advance position.
     */
    public function read(): ?string
    {
        if ($this->isEof()) {
            return null;
        }
        return $this->data[$this->position++];
    }

    /**
     * Read multiple bytes.
     */
    public function readBytes(int $count): string
    {
        $result = substr($this->data, $this->position, $count);
        $this->position += strlen($result);
        return $result;
    }

    /**
     * Skip whitespace and comments.
     */
    public function skipWhitespace(): void
    {
        while (true) {
            $this->position += strspn($this->data, self::WHITESPACE, $this->position);

            if ($this->position >= $this->length || $this->data[$this->position] !== '%') {
                return;
            }

            // The line ending after a comment is whitespace as well.
            $this->position += strcspn($this->data, "\r\n", $this->position);
        }
    }

    /**
     * Check if character is whitespace.
     */
    public function isWhitespace(?string $char): bool
    {
        return $char !== null && $char !== '' && strspn($char, self::WHITESPACE, 0, 1) === 1;
    }

    /**
     * Check if character is a delimiter.
     */
    public function isDelimiter(?string $char): bool
    {
        return $char !== null && $char !== '' && strspn($char, self::DELIMITERS, 0, 1) === 1;
    }

    /**
     * Check if character is a regular character (not whitespace or delimiter).
     */
    public function isRegular(?string $char): bool
    {
        return $char !== null && !$this->isWhitespace($char) && !$this->isDelimiter($char);
    }

    /**
     * Read a token (sequence of regular characters).
     */
    public function readToken(): string
    {
        $this->skipWhitespace();

        return $this->readRegular();
    }

    /**
     * Read a number (integer or real).
     *
     * A lone sign or decimal point counts as zero, as in other readers.
     *
     * @throws ParseException if there is no number at the current position
     */
    public function readNumber(): int|float
    {
        $this->skipWhitespace();
        $start = $this->position;
        $position = $start;

        if ($position < $this->length && ($this->data[$position] === '+' || $this->data[$position] === '-')) {
            $position++;
        }

        $position += strspn($this->data, '0123456789', $position);
        $hasDecimal = $position < $this->length && $this->data[$position] === '.';
        if ($hasDecimal) {
            $position++;
            $position += strspn($this->data, '0123456789', $position);
        }

        if ($position === $start) {
            // Returning 0 without moving on would make callers loop forever.
            throw ParseException::unexpectedToken('a number', $this->describeCurrent(), $start);
        }

        $number = substr($this->data, $start, $position - $start);
        $this->position = $position;

        return $hasDecimal ? (float) $number : (int) $number;
    }

    /**
     * Describe the current byte for an error message.
     */
    private function describeCurrent(): string
    {
        $char = $this->peek();

        return match (true) {
            $char === null => 'end of file',
            $char >= '!' && $char <= '~' => $char,
            default => sprintf('byte 0x%02X', ord($char)),
        };
    }

    /**
     * Read a literal string (enclosed in parentheses).
     *
     * Escape sequences are kept; PdfString::fromLiteral() decodes them.
     */
    public function readLiteralString(): string
    {
        $this->skipWhitespace();
        $start = $this->position;

        if ($this->peek() !== '(') {
            throw ParseException::unexpectedToken('(', $this->describeCurrent(), $start);
        }

        $depth = 1;
        $position = $start + 1;

        while (true) {
            $position += strcspn($this->data, '()\\', $position);
            if ($position >= $this->length) {
                $this->position = $this->length;
                throw ParseException::unexpectedEndOfFile($this->length);
            }

            $char = $this->data[$position];
            if ($char === '\\') {
                $position += 2;
                continue;
            }

            $position++;
            $depth += $char === '(' ? 1 : -1;
            if ($depth === 0) {
                break;
            }
        }

        $this->position = $position;

        return substr($this->data, $start + 1, $position - $start - 2);
    }

    /**
     * Read a hexadecimal string (enclosed in angle brackets).
     */
    public function readHexString(): string
    {
        $this->skipWhitespace();
        $start = $this->position;

        if ($this->peek() !== '<') {
            throw ParseException::unexpectedToken('<', $this->describeCurrent(), $start);
        }

        $end = strcspn($this->data, '>', $start + 1) + $start + 1;
        if ($end >= $this->length) {
            $this->position = $this->length;
            throw ParseException::unexpectedEndOfFile($this->length);
        }

        $hex = str_replace(str_split(self::WHITESPACE), '', substr($this->data, $start + 1, $end - $start - 1));
        if ($hex !== '' && !ctype_xdigit($hex)) {
            throw ParseException::invalidObject('Invalid character in hexadecimal string', $start);
        }

        $this->position = $end + 1;

        return $hex;
    }

    /**
     * Read a name (starts with /).
     */
    public function readName(): string
    {
        $this->skipWhitespace();

        if ($this->peek() !== '/') {
            throw ParseException::unexpectedToken('/', $this->describeCurrent(), $this->position);
        }
        $this->position++;

        return $this->readRegular();
    }

    /**
     * Read regular characters up to the next whitespace or delimiter.
     */
    private function readRegular(): string
    {
        $length = strcspn($this->data, self::WHITESPACE . self::DELIMITERS, $this->position);

        return $this->readBytes($length);
    }

    /**
     * Check if the next characters match a keyword.
     */
    public function matchKeyword(string $keyword): bool
    {
        $len = strlen($keyword);

        // Make sure keyword ends at a delimiter or whitespace
        return substr($this->data, $this->position, $len) === $keyword
            && !$this->isRegular($this->peekAt($len));
    }

    /**
     * Skip a keyword if it matches.
     */
    public function skipKeyword(string $keyword): bool
    {
        if ($this->matchKeyword($keyword)) {
            $this->position += strlen($keyword);
            return true;
        }
        return false;
    }

    /**
     * Search backwards for a pattern from a given position.
     */
    public function searchBackward(string $pattern, int $fromPosition): int
    {
        if ($fromPosition < 0) {
            return -1;
        }
        $pos = strrpos($this->data, $pattern, min(0, $fromPosition - $this->length));
        return $pos !== false ? $pos : -1;
    }

    /**
     * Search forward for a pattern from current position.
     */
    public function searchForward(string $pattern): int
    {
        $pos = strpos($this->data, $pattern, $this->position);
        return $pos !== false ? $pos : -1;
    }

    /**
     * Get a substring from the data.
     */
    public function getSubstring(int $start, int $length): string
    {
        return substr($this->data, $start, $length);
    }

    /**
     * Read until a pattern is found.
     */
    public function readUntil(string $pattern): string
    {
        $pos = strpos($this->data, $pattern, $this->position);
        if ($pos === false) {
            $result = substr($this->data, $this->position);
            $this->position = $this->length;
            return $result;
        }

        $result = substr($this->data, $this->position, $pos - $this->position);
        $this->position = $pos;
        return $result;
    }

    /**
     * Read a line (until newline).
     */
    public function readLine(): string
    {
        $line = $this->readBytes(strcspn($this->data, "\r\n", $this->position));

        if ($this->read() === "\r" && $this->peek() === "\n") {
            $this->position++;
        }

        return $line;
    }
}
