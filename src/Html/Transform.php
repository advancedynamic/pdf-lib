<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Reads the CSS properties "transform" and "transform-origin".
 *
 * @internal
 */
final class Transform
{
    private const MAX_FUNCTIONS = 20;
    private const MAX_FACTOR = 1000.0;
    private const MAX_NUMBER = 1_000_000.0;

    /**
     * Get the matrix of a transformation, for the PDF axes with Y upwards.
     *
     * @param float $width Width of the box, for percentages
     * @param float $height Height of the box
     * @return array{float, float, float, float, float, float}|null Null if there is nothing to do, or a function is not known
     */
    public static function parse(string $value, float $width, float $height, float $fontSize, float $rootSize): ?array
    {
        $value = strtolower(trim($value));
        if (preg_match('/^(?:[a-z]+\([^()]*\)\s*)+$/D', $value) !== 1) {
            return null;
        }

        preg_match_all('/([a-z]+)\(([^()]*)\)/', $value, $functions, PREG_SET_ORDER);
        if (count($functions) > self::MAX_FUNCTIONS) {
            return null;
        }
        $result = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        foreach ($functions as [, $name, $list]) {
            $arguments = preg_split('/\s*,\s*|\s+/', trim($list)) ?: [];
            $matrix = self::getMatrix($name, $arguments, $width, $height, $fontSize, $rootSize);
            if ($matrix === null) {
                return null;
            }
            $result = self::multiply($result, $matrix);
        }
        if (!self::isUsable($result)) {
            return null;
        }

        // CSS has Y downwards.
        return [$result[0], -$result[1], -$result[2], $result[3], $result[4], -$result[5]];
    }

    /**
     * Apply a transformation around a point after another one.
     *
     * @param array{float, float, float, float, float, float}|null $first
     * @param array{float, float, float, float, float, float} $matrix
     * @return array{float, float, float, float, float, float}|null The first one alone, if the numbers get too large
     */
    public static function append(?array $first, array $matrix, float $x, float $y): ?array
    {
        $matrix = self::moveTo($matrix, $x, $y);
        $result = $first === null ? $matrix : self::multiply($matrix, $first);

        return self::isUsable($result) ? $result : $first;
    }

    /**
     * Use a transformation around another point.
     *
     * @param array{float, float, float, float, float, float} $matrix
     * @return array{float, float, float, float, float, float}
     */
    public static function moveTo(array $matrix, float $x, float $y): array
    {
        $matrix[4] += $x - $matrix[0] * $x - $matrix[2] * $y;
        $matrix[5] += $y - $matrix[1] * $x - $matrix[3] * $y;

        return $matrix;
    }

    /**
     * @param array{float, float, float, float, float, float} $matrix
     */
    private static function isUsable(array $matrix): bool
    {
        foreach ($matrix as $number) {
            if (!is_finite($number) || abs($number) > self::MAX_NUMBER) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the point that stays in place, from the left and upper edge of the box.
     *
     * @return array{float, float}
     */
    public static function parseOrigin(string $value, float $width, float $height, float $fontSize, float $rootSize): array
    {
        $x = $y = null;
        foreach (preg_split('/\s+/', strtolower(trim($value))) ?: [] as $index => $word) {
            if ($word === 'left' || $word === 'right') {
                $x = $word === 'left' ? 0.0 : $width;
            } elseif ($word === 'top' || $word === 'bottom') {
                $y = $word === 'top' ? 0.0 : $height;
            } elseif ($index === 0) {
                $x = Css::length($word, $fontSize, $rootSize, $width);
            } elseif ($index === 1) {
                $y = Css::length($word, $fontSize, $rootSize, $height);
            }
        }

        return [$x ?? $width / 2, $y ?? $height / 2];
    }

    /**
     * @param list<string> $arguments
     * @return array{float, float, float, float, float, float}|null
     */
    private static function getMatrix(
        string $name,
        array $arguments,
        float $width,
        float $height,
        float $fontSize,
        float $rootSize,
    ): ?array {
        $first = $arguments[0] ?? '';
        $length = static fn(string $value, float $percentOf): ?float => Css::length($value, $fontSize, $rootSize, $percentOf);
        $factor = static fn(string $value): ?float => is_numeric($value)
            ? max(-self::MAX_FACTOR, min(self::MAX_FACTOR, (float) $value))
            : null;

        switch ($name) {
            case 'rotate':
                $angle = self::parseAngle($first);

                return $angle === null ? null : [cos($angle), sin($angle), -sin($angle), cos($angle), 0.0, 0.0];

            case 'scale':
            case 'scalex':
            case 'scaley':
                $x = $factor($first);
                $y = $factor($arguments[1] ?? $first);

                return $x === null || $y === null ? null : [
                    $name === 'scaley' ? 1.0 : $x, 0.0, 0.0, $name === 'scalex' ? 1.0 : $y, 0.0, 0.0,
                ];

            case 'translate':
            case 'translatex':
            case 'translatey':
                $x = $name === 'translatey' ? 0.0 : $length($first, $width);
                $y = match ($name) {
                    'translatex' => 0.0,
                    'translatey' => $length($first, $height),
                    default => $length($arguments[1] ?? '0', $height),
                };

                return $x === null || $y === null ? null : [1.0, 0.0, 0.0, 1.0, $x, $y];

            case 'skewx':
            case 'skewy':
                $angle = self::parseAngle($first);
                if ($angle === null || abs(cos($angle)) < 0.001) {
                    return null;
                }

                return [1.0, $name === 'skewy' ? tan($angle) : 0.0, $name === 'skewx' ? tan($angle) : 0.0, 1.0, 0.0, 0.0];

            case 'matrix':
                $numbers = array_map($factor, $arguments);
                [$a, $b, $c, $d, $e, $f] = [...$numbers, null, null, null, null, null, null];
                if ($a === null || $b === null || $c === null || $d === null || $e === null || $f === null) {
                    return null;
                }

                return [$a, $b, $c, $d, $e * 0.75, $f * 0.75];

            default:
                return null;
        }
    }

    private static function parseAngle(string $value): ?float
    {
        if (preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+))(deg|rad|grad|turn)?$/D', $value, $match) !== 1) {
            return null;
        }
        $number = (float) $match[1];

        return match ($match[2] ?? '') {
            'deg' => deg2rad($number),
            'rad' => $number,
            'grad' => $number * M_PI / 200,
            'turn' => $number * 2 * M_PI,
            default => $number === 0.0 ? 0.0 : null,
        };
    }

    /**
     * @param array{float, float, float, float, float, float} $a
     * @param array{float, float, float, float, float, float} $b Applied first
     * @return array{float, float, float, float, float, float}
     */
    private static function multiply(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[2] * $b[1],
            $a[1] * $b[0] + $a[3] * $b[1],
            $a[0] * $b[2] + $a[2] * $b[3],
            $a[1] * $b[2] + $a[3] * $b[3],
            $a[0] * $b[4] + $a[2] * $b[5] + $a[4],
            $a[1] * $b[4] + $a[3] * $b[5] + $a[5],
        ];
    }
}
