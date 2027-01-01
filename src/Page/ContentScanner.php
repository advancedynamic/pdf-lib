<?php

declare(strict_types=1);

namespace PdfLib\Page;

/**
 * Finds operators in a content stream without interpreting them.
 *
 * Strings, comments and inline image data are skipped, so that their bytes are
 * never mistaken for operators or resource names.
 *
 * @internal
 */
final class ContentScanner
{
    private const WHITESPACE = "\x00\t\n\x0C\r ";

    private const DELIMITERS = "\x00\t\n\x0C\r ()<>[]{}/%";

    /**
     * Resource category of the name operand, by operator.
     */
    private const RESOURCE_OPERATORS = ['Tf' => 'Font', 'Do' => 'XObject', 'gs' => 'ExtGState'];

    private const PAINTING_OPERATORS = [
        'S', 's', 'f', 'F', 'f*', 'B', 'B*', 'b', 'b*', 'sh', 'Do', 'Tj', 'TJ', "'", '"', 'EI',
    ];

    /**
     * Get the operators to put before and after some content so that it leaves
     * the graphics state untouched, even if it does not balance q and Q itself.
     *
     * @return array{string, string} Operators before and after the content
     */
    public static function isolation(string $content): array
    {
        $depth = 0;
        $lowest = 0;
        $inText = false;

        foreach (self::operators($content) as [$operator]) {
            switch ($operator) {
                case 'q':
                    $depth++;
                    break;
                case 'Q':
                    $lowest = min($lowest, --$depth);
                    break;
                case 'BT':
                    $inText = true;
                    break;
                case 'ET':
                    $inText = false;
                    break;
            }
        }

        return [
            str_repeat("q\n", 1 - $lowest),
            ($inText ? "\nET" : '') . str_repeat("\nQ", 1 + $depth - $lowest) . "\n",
        ];
    }

    /**
     * Put content between q and Q.
     */
    public static function isolate(string $content): string
    {
        [$before, $after] = self::isolation($content);

        return $before . $content . $after;
    }

    /**
     * Rename fonts, XObjects and graphics states used in some content.
     *
     * @param array<string, array<string, string>> $names New names by old name, by resource category
     */
    public static function renameResources(string $content, array $names): string
    {
        if (array_filter($names) === []) {
            return $content;
        }

        $result = '';
        $copied = 0;

        foreach (self::operators($content) as [$operator, $start, $length]) {
            $category = self::RESOURCE_OPERATORS[$operator] ?? null;
            if ($category === null || $start === null) {
                continue;
            }

            $new = $names[$category][substr($content, $start + 1, $length - 1)] ?? null;
            if ($new !== null) {
                $result .= substr($content, $copied, $start - $copied) . '/' . $new;
                $copied = $start + $length;
            }
        }

        return $result . substr($content, $copied);
    }

    /**
     * Mark everything that is not inside marked content yet as an artifact.
     *
     * A part that starts or ends inside a text object is left as it is.
     */
    public static function markArtifacts(string $content): string
    {
        $result = '';
        $start = 0;      // of the part outside marked content
        $end = 0;        // of the last operator in it
        $depth = 0;
        $isPainting = false;
        $startsInText = false;
        $isInText = false;

        foreach (self::operators($content) as [$operator, , , $position]) {
            if ($operator === 'BMC' || $operator === 'BDC') {
                if ($depth++ === 0) {
                    $isComplete = !$startsInText && !$isInText;
                    $result .= self::markArtifact(substr($content, $start, $end - $start), $isPainting && $isComplete);
                    $start = $end;
                    $isPainting = false;
                }
            } elseif ($operator === 'EMC' && $depth > 0) {
                if (--$depth === 0) {
                    // Marked content is copied unchanged.
                    $result .= substr($content, $start, $position - $start);
                    $start = $end = $position;
                    $startsInText = $isInText;
                }
                continue;
            } elseif ($operator === 'BT' || $operator === 'ET') {
                $isInText = $operator === 'BT';
            }
            if ($depth > 0) {
                continue;
            }

            $end = $position;
            $isPainting = $isPainting || in_array($operator, self::PAINTING_OPERATORS, true);
        }
        if ($depth === 0) {
            $isComplete = !$startsInText && !$isInText;
            $result .= self::markArtifact(substr($content, $start, $end - $start), $isPainting && $isComplete);
            $start = $end;
        }

        return $result . substr($content, $start);
    }

    private static function markArtifact(string $content, bool $isNeeded): string
    {
        return $isNeeded
            ? "/Artifact BMC\n" . trim($content, self::WHITESPACE) . "\nEMC\n"
            : $content;
    }

    /**
     * Find all operators, each with the position of the last name before it.
     *
     * @return \Generator<int, array{string, int|null, int, int}> Operator, offset and
     *                                                           length of the name, offset
     *                                                           of the end of the operator
     */
    private static function operators(string $content): \Generator
    {
        $end = strlen($content);
        $position = 0;
        $name = null;
        $nameLength = 0;

        while (true) {
            $position += strspn($content, self::WHITESPACE, $position);
            if ($position >= $end) {
                return;
            }

            switch ($content[$position]) {
                case '%':
                    $position += strcspn($content, "\r\n", $position);
                    continue 2;
                case '(':
                    $position = self::skipString($content, $position, $end);
                    continue 2;
                case '<':
                    if (($content[$position + 1] ?? '') === '<') {
                        $position += 2;
                    } else {
                        $position += strcspn($content, '>', $position) + 1;
                    }
                    continue 2;
                case '/':
                    $name = $position;
                    $nameLength = 1 + strcspn($content, self::DELIMITERS, $position + 1);
                    $position += $nameLength;
                    continue 2;
                case ')':
                case '>':
                case '[':
                case ']':
                case '{':
                case '}':
                    $position++;
                    continue 2;
            }

            $length = strcspn($content, self::DELIMITERS, $position);
            $token = substr($content, $position, $length);
            $position += $length;

            if (!ctype_alpha($token[0]) && $token !== "'" && $token !== '"') {
                continue;
            }

            yield [$token, $name, $nameLength, $position];
            $name = null;
            $nameLength = 0;

            if ($token === 'ID') {
                $position = self::skipImageData($content, $position, $end);
            }
        }
    }

    private static function skipString(string $content, int $position, int $end): int
    {
        $depth = 0;

        do {
            $position += strcspn($content, '()\\', $position);
            if ($position >= $end) {
                return $end;
            }
            match ($content[$position]) {
                '(' => $depth++,
                ')' => $depth--,
                default => $position++,
            };
            $position++;
        } while ($depth > 0);

        return min($position, $end);
    }

    /**
     * Skip the data of an inline image up to its EI operator.
     */
    private static function skipImageData(string $content, int $position, int $end): int
    {
        $position++;

        while ($position < $end && ($found = strpos($content, 'EI', $position)) !== false) {
            $isStart = strspn($content, self::WHITESPACE, $found - 1, 1) === 1;
            if ($isStart && ($found + 2 === $end || strspn($content, self::WHITESPACE, $found + 2, 1) === 1)) {
                return $found;
            }
            $position = $found + 1;
        }

        return $end;
    }
}
