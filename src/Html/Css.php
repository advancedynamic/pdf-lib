<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Parses CSS declarations and lengths.
 *
 * @internal
 */
final class Css
{
    private const SIDES = ['top', 'right', 'bottom', 'left'];
    private const MAXIMUM = 14400.0;

    /**
     * Parse "property: value; ...", with shorthands replaced by single properties.
     *
     * @return array{array<string, string>, array<string, string>} Normal and !important declarations
     */
    public static function parseDeclarations(string $css): array
    {
        $normal = $important = [];
        $css = preg_replace('~/\*.*?\*/~s', '', $css) ?? '';

        foreach (self::split($css, ';') as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $property = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            if ($property === '' || $value === '') {
                continue;
            }

            if (preg_match('/^(.*?)\s*!\s*important$/is', $value, $match) === 1) {
                $important = array_replace($important, self::expand([$property => $match[1]]));
            } else {
                $normal = array_replace($normal, self::expand([$property => $value]));
            }
        }

        return [$normal, $important];
    }

    /**
     * Split at a character that is not inside of a string or brackets.
     *
     * @return list<string>
     */
    public static function split(string $css, string $separator): array
    {
        $result = [];
        $start = $position = 0;
        $length = strlen($css);
        // Characters that are never closed again. Looking for the end each time would take quadratic time.
        $open = [];

        while (($position += strcspn($css, $separator . '"\'(', $position)) < $length) {
            $char = $css[$position];
            if ($char === $separator) {
                $result[] = substr($css, $start, $position - $start);
                $start = ++$position;
                continue;
            }

            $end = $position + 1;
            if ($char === '(') {
                $end = isset($open[$char]) ? false : strpos($css, ')', $end);
            } else {
                while (!isset($open[$char]) && ($css[$end += strcspn($css, $char . '\\', $end)] ?? '') === '\\') {
                    $end += 2;
                    if ($end >= $length) {
                        break;
                    }
                }
                $end = ($css[$end] ?? '') === $char && !isset($open[$char]) ? $end : false;
            }
            if ($end === false) {
                $open[$char] = true;
                $position++;
            } else {
                $position = $end + 1;
            }
        }
        $result[] = substr($css, $start);

        return $result;
    }

    /**
     * Replace shorthands. Single properties win over shorthands in the same array.
     *
     * @param array<string, string> $styles
     * @return array<string, string>
     */
    public static function expand(array $styles): array
    {
        $result = $single = [];

        foreach ($styles as $property => $value) {
            switch ($property) {
                case 'margin':
                case 'padding':
                    $parts = self::tokens($value);
                    if ($parts === []) {
                        break;
                    }
                    $values = [$parts[0], $parts[1] ?? $parts[0], $parts[2] ?? $parts[0], $parts[3] ?? $parts[1] ?? $parts[0]];
                    foreach (self::SIDES as $index => $side) {
                        $result["$property-$side"] = $values[$index];
                    }
                    break;

                case 'border':
                    foreach (self::SIDES as $side) {
                        $result = array_replace($result, self::border("border-$side", $value));
                    }
                    break;

                case 'border-top':
                case 'border-right':
                case 'border-bottom':
                case 'border-left':
                    $single = array_replace($single, self::border($property, $value));
                    break;

                case 'border-width':
                case 'border-style':
                case 'border-color':
                    $parts = self::tokens($value);
                    if ($parts === []) {
                        break;
                    }
                    $values = [$parts[0], $parts[1] ?? $parts[0], $parts[2] ?? $parts[0], $parts[3] ?? $parts[1] ?? $parts[0]];
                    foreach (self::SIDES as $index => $side) {
                        $result["border-$side-" . substr($property, 7)] = $values[$index];
                    }
                    break;

                case 'border-radius':
                    // Corners with two different radii get the horizontal one.
                    $parts = self::tokens(explode('/', $value, 2)[0]);
                    if ($parts === []) {
                        break;
                    }
                    $result['border-top-left-radius'] = $parts[0];
                    $result['border-top-right-radius'] = $parts[1] ?? $parts[0];
                    $result['border-bottom-right-radius'] = $parts[2] ?? $parts[0];
                    $result['border-bottom-left-radius'] = $parts[3] ?? $parts[1] ?? $parts[0];
                    break;

                case 'background':
                    $result['background-color'] = 'transparent';
                    foreach (self::tokens($value) as $token) {
                        if (CssColor::parse($token) !== null) {
                            $result['background-color'] = $token;
                        }
                    }
                    break;

                case 'font':
                    $pattern = '~^(.*?)\s*\b([\d.]+(?:px|pt|em|rem|%|in|cm|mm|pc)|(?:xx?-)?small|medium|(?:xx?-)?large)(?:\s*/\s*([\w.%]+))?\s+(.+)$~is';
                    if (preg_match($pattern, $value, $match) === 1) {
                        $result['font-style'] = preg_match('/italic|oblique/i', $match[1]) === 1 ? 'italic' : 'normal';
                        $result['font-weight'] = preg_match('/bold|[6-9]00/i', $match[1]) === 1 ? 'bold' : 'normal';
                        $result['font-size'] = $match[2];
                        $result['line-height'] = $match[3] !== '' ? $match[3] : 'normal';
                        $result['font-family'] = $match[4];
                    }
                    break;

                case 'list-style':
                    foreach (self::tokens($value) as $token) {
                        if (!in_array(strtolower($token), ['inside', 'outside'], true) && !str_starts_with($token, 'url(')) {
                            $result['list-style-type'] = $token;
                        }
                    }
                    break;

                case 'text-decoration-line':
                    $result['text-decoration'] = $value;
                    break;

                case 'page-break-before':
                case 'page-break-after':
                    $single[substr($property, 5)] = $value;
                    break;

                default:
                    $single[$property] = $value;
            }
        }

        return array_replace($result, $single);
    }

    /**
     * Convert a length to points.
     *
     * Numbers without a unit are points. The result is limited to the largest
     * page PDF allows.
     *
     * @param float|null $percentOf Size that 100% stands for, null if not allowed
     */
    public static function length(string $value, float $fontSize, float $rootSize, ?float $percentOf = null): ?float
    {
        if (preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)\s*([a-z]+|%)?$/i', trim($value), $match) !== 1) {
            return null;
        }

        $factor = match (strtolower($match[2] ?? 'pt')) {
            'pt' => 1.0,
            'px' => 0.75,
            'em' => $fontSize,
            'rem' => $rootSize,
            'ex', 'ch' => $fontSize / 2,
            'in' => 72.0,
            'cm' => 72 / 2.54,
            'mm' => 72 / 25.4,
            'pc' => 12.0,
            '%' => $percentOf !== null ? $percentOf / 100 : null,
            default => null,
        };
        if ($factor === null) {
            return null;
        }

        return max(-self::MAXIMUM, min(self::MAXIMUM, (float) $match[1] * $factor));
    }

    /**
     * Split at spaces that are not inside brackets.
     *
     * @return list<string>
     */
    private static function tokens(string $value): array
    {
        preg_match_all('/[^\s(]+(?:\([^)]*\))?/', $value, $matches);

        return $matches[0];
    }

    /**
     * @return array<string, string>
     */
    private static function border(string $property, string $value): array
    {
        $result = ["$property-width" => 'medium', "$property-style" => 'none', "$property-color" => 'currentcolor'];

        foreach (self::tokens($value) as $token) {
            $lower = strtolower($token);
            if (preg_match('/^[\d.]/', $token) === 1 || in_array($lower, ['thin', 'medium', 'thick'], true)) {
                $result["$property-width"] = $lower;
            } elseif (in_array($lower, ['none', 'hidden', 'solid', 'dashed', 'dotted', 'double', 'groove', 'ridge', 'inset', 'outset'], true)) {
                $result["$property-style"] = $lower;
            } else {
                $result["$property-color"] = $token;
            }
        }

        return $result;
    }
}
