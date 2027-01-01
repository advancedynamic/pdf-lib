<?php

declare(strict_types=1);

namespace PdfLib\Parser\Object;

/**
 * PDF String object.
 *
 * Strings can be literal (enclosed in parentheses) or hexadecimal (enclosed in angle brackets).
 * This class stores the decoded string value and can output in either format.
 */
final class PdfString extends PdfObject
{
    public const FORMAT_LITERAL = 'literal';
    public const FORMAT_HEX = 'hex';

    private function __construct(
        private readonly string $value,
        private readonly string $format = self::FORMAT_LITERAL,
    ) {}

    /**
     * Create a string with literal format (parentheses).
     */
    public static function literal(string $value): self
    {
        return new self($value, self::FORMAT_LITERAL);
    }

    /**
     * Create a string with hexadecimal format (angle brackets).
     */
    public static function hex(string $value): self
    {
        return new self($value, self::FORMAT_HEX);
    }

    /**
     * Create from a hexadecimal encoded string.
     */
    public static function fromHex(string $hexString): self
    {
        // Remove whitespace
        $hexString = (string) preg_replace('/[\x00\s]/', '', $hexString);

        // Pad odd-length hex strings
        if (strlen($hexString) % 2 !== 0) {
            $hexString .= '0';
        }

        $decoded = ctype_xdigit($hexString) ? (string) hex2bin($hexString) : '';

        return new self($decoded, self::FORMAT_HEX);
    }

    /**
     * Create from a literal encoded string (with escape sequences).
     */
    public static function fromLiteral(string $literal): self
    {
        $decoded = self::decodeLiteral($literal);
        return new self($decoded, self::FORMAT_LITERAL);
    }

    public function getValue(): string
    {
        return $this->value;
    }

    /**
     * Get the preferred output format.
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    public function toPdfString(): string
    {
        if ($this->format === self::FORMAT_HEX) {
            return $this->toHexString();
        }
        return $this->toLiteralString();
    }

    /**
     * Output as literal string with proper escaping.
     */
    public function toLiteralString(): string
    {
        $escaped = '';
        $len = strlen($this->value);

        for ($i = 0; $i < $len; $i++) {
            $char = $this->value[$i];
            $escaped .= match ($char) {
                "\n" => '\n',
                "\r" => '\r',
                "\t" => '\t',
                "\x08" => '\b',
                "\x0C" => '\f',
                '(' => '\(',
                ')' => '\)',
                '\\' => '\\\\',
                default => (ord($char) < 32 || ord($char) > 126)
                    ? sprintf('\\%03o', ord($char))
                    : $char,
            };
        }

        return '(' . $escaped . ')';
    }

    /**
     * Output as hexadecimal string.
     */
    public function toHexString(): string
    {
        return '<' . strtoupper(bin2hex($this->value)) . '>';
    }

    /**
     * Get string length in bytes.
     */
    public function length(): int
    {
        return strlen($this->value);
    }

    /**
     * Decode a literal string with escape sequences.
     */
    private static function decodeLiteral(string $literal): string
    {
        // Alternatives: octal code, line continuation, other escape, line ending.
        return (string) preg_replace_callback(
            '/\\\\(?:([0-7]{1,3})|(\r\n|\r|\n)|(.)|$)|\r\n?/s',
            static function (array $match): string {
                if (isset($match[3])) {
                    return match ($match[3]) {
                        'n' => "\n",
                        'r' => "\r",
                        't' => "\t",
                        'b' => "\x08",
                        'f' => "\x0C",
                        // For unknown escapes the backslash is ignored.
                        default => $match[3],
                    };
                }
                if (isset($match[2])) {
                    return '';
                }
                if (isset($match[1])) {
                    // High-order overflow is ignored.
                    return chr(((int) octdec($match[1])) & 0xFF);
                }

                // An unescaped line ending is always read as a line feed.
                return $match[0][0] === "\r" ? "\n" : '';
            },
            $literal,
        );
    }
}
