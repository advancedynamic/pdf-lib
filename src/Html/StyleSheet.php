<?php

declare(strict_types=1);

namespace PdfLib\Html;

use DOMElement;

/**
 * Rules from style elements.
 *
 * Supported are type, class, ID and universal selectors, combined with the
 * descendant and child combinators. Rules with other selectors are ignored, so
 * are all at-rules except "@media" for print or all media.
 *
 * @internal
 */
final class StyleSheet
{
    private const MAX_RULES = 20000;
    private const MAX_COMPARISONS = 3_000_000;

    /**
     * Rules by the last part of the selector, for example "#id", ".class", "p" or "*".
     *
     * @var array<string, list<array{list<array{string, ?string, list<string>, list<string>}>, int, int, array<string, string>, array<string, string>}>>
     */
    private array $rules = [];
    private int $count = 0;
    private int $comparisons = 0;

    /**
     * Add the rules of a style sheet.
     */
    public function add(string $css): void
    {
        $css = preg_replace('~/\*.*?(?:\*/|$)|<!--|-->~s', '', $css) ?? '';
        $this->parse($css);
    }

    /**
     * Get the declarations that apply to an element.
     *
     * @return array{array<string, string>, array<string, string>} Normal and !important declarations
     */
    public function match(DOMElement $element): array
    {
        $keys = ['*', strtolower($element->tagName)];
        if ($element->hasAttribute('id')) {
            $keys[] = '#' . $element->getAttribute('id');
        }
        foreach (self::classes($element) as $class) {
            $keys[] = '.' . $class;
        }

        $matches = [];
        foreach ($keys as $key) {
            foreach ($this->rules[$key] ?? [] as $rule) {
                if ($this->matches($rule[0], $element)) {
                    $matches[] = $rule;
                }
            }
        }
        usort($matches, static fn(array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]]);

        return [
            array_replace([], ...array_column($matches, 3)),
            array_replace([], ...array_column($matches, 4)),
        ];
    }

    private function parse(string $css, int $depth = 0): void
    {
        $length = strlen($css);
        $position = 0;

        while ($position < $length) {
            $open = $position + strcspn($css, '{;', $position);
            if ($open >= $length) {
                return;
            }
            $prelude = trim(substr($css, $position, $open - $position));
            if ($css[$open] === ';') {
                $position = $open + 1;
                continue;
            }

            $end = $open + 1;
            for ($level = 1; $level > 0 && $end < $length; $end++) {
                $end += strcspn($css, '{}', $end);
                $level += match ($css[$end] ?? '') {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };
            }
            $body = rtrim(substr($css, $open + 1, $end - $open - 1), '}');
            $position = $end;

            if (!str_starts_with($prelude, '@')) {
                $this->addRule($prelude, $body);
            } elseif ($depth < 3 && preg_match('/^@media\b(?!.*\bnot\b).*\b(?:print|all)\b/is', $prelude) === 1) {
                $this->parse($body, $depth + 1);
            }
        }
    }

    private function addRule(string $selectors, string $body): void
    {
        [$normal, $important] = Css::parseDeclarations($body);

        foreach (explode(',', $selectors) as $selector) {
            $parts = self::parseSelector($selector);
            if ($parts === null) {
                continue;
            }
            if (++$this->count > self::MAX_RULES) {
                throw new ConversionException('The style sheets have more than ' . self::MAX_RULES . ' rules');
            }

            $specificity = 0;
            foreach ($parts as [, $tag, $ids, $classes]) {
                $specificity += count($ids) * 1_000_000 + count($classes) * 1000 + ($tag !== null ? 1 : 0);
            }

            [, $tag, $ids, $classes] = $parts[0];
            $key = match (true) {
                $ids !== [] => '#' . $ids[0],
                $classes !== [] => '.' . $classes[0],
                default => $tag ?? '*',
            };
            $this->rules[$key][] = [$parts, $specificity, $this->count, $normal, $important];
        }
    }

    /**
     * Parse a selector, last compound first.
     *
     * @return list<array{string, ?string, list<string>, list<string>}>|null Combinator on the right, type, IDs and classes
     */
    private static function parseSelector(string $selector): ?array
    {
        $selector = trim(preg_replace('/\s*>\s*/', ' > ', $selector) ?? '');
        $parts = [];
        $combinator = ' ';

        foreach (array_reverse(preg_split('/\s+/', $selector) ?: []) as $compound) {
            if ($compound === '>') {
                $combinator = '>';
                continue;
            }
            if (preg_match('/^(\*|[a-z][\w-]*)?((?:[.#][\w\x80-\xFF-]+)*)$/iD', $compound, $match) !== 1 || $match[0] === '') {
                return null;
            }

            preg_match_all('/([.#])([^.#]+)/', $match[2], $simple, PREG_SET_ORDER);
            $ids = $classes = [];
            foreach ($simple as [, $type, $name]) {
                if ($type === '#') {
                    $ids[] = $name;
                } else {
                    $classes[] = $name;
                }
            }

            $tag = in_array($match[1], ['', '*'], true) ? null : strtolower($match[1]);
            $parts[] = [$combinator, $tag, $ids, $classes];
            $combinator = ' ';
        }

        return $parts === [] || count($parts) > 20 ? null : $parts;
    }

    /**
     * @param list<array{string, ?string, list<string>, list<string>}> $parts
     */
    private function matches(array $parts, DOMElement $element): bool
    {
        if (!$this->matchesCompound($parts[0], $element)) {
            return false;
        }

        // Taking the nearest ancestor first finds all matches, except for some
        // selectors that mix both combinators
        $current = $element->parentNode;
        foreach (array_slice($parts, 1) as $part) {
            while ($current instanceof DOMElement && !$this->matchesCompound($part, $current)) {
                if ($part[0] === '>') {
                    return false;
                }
                $current = $current->parentNode;
            }
            if (!$current instanceof DOMElement) {
                return false;
            }
            $current = $current->parentNode;
        }

        return true;
    }

    /**
     * @param array{string, ?string, list<string>, list<string>} $part
     */
    private function matchesCompound(array $part, DOMElement $element): bool
    {
        if (++$this->comparisons > self::MAX_COMPARISONS) {
            throw new ConversionException('The style sheets are too complex');
        }

        [, $tag, $ids, $classes] = $part;
        if ($tag !== null && strtolower($element->tagName) !== $tag) {
            return false;
        }
        foreach ($ids as $id) {
            if ($element->getAttribute('id') !== $id) {
                return false;
            }
        }

        return $classes === [] || array_diff($classes, self::classes($element)) === [];
    }

    /**
     * @return list<string>
     */
    private static function classes(DOMElement $element): array
    {
        $classes = preg_split('/\s+/', substr($element->getAttribute('class'), 0, 2048), -1, PREG_SPLIT_NO_EMPTY);

        return $classes === false ? [] : array_values(array_unique($classes));
    }
}
