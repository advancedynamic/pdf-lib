<?php

declare(strict_types=1);

namespace PdfLib\Html;

use DOMElement;

/**
 * Rules from style elements.
 *
 * Supported are type, class, ID and universal selectors, ":nth-child()" and the
 * like, ":not()", "::before" and "::after", combined with the descendant and
 * child combinators. Rules with other selectors are ignored, so are all at-rules
 * except "@page" and "@media" for the media type of the document.
 *
 * @internal
 *
 * A position is: counted from the end, only the same type, and a and b of "an+b".
 *
 * @phpstan-type Position array{bool, bool, int, int}
 * @phpstan-type Simple array{?string, list<string>, list<string>, list<Position>}
 *
 * A compound also has the combinator on its right and what ":not()" excludes.
 *
 * @phpstan-type Compound array{string, ?string, list<string>, list<string>, list<Position>, list<Simple>}
 */
final class StyleSheet
{
    private const MAX_RULES = 20000;
    private const MAX_SELECTOR_BYTES = 2000;
    private const MAX_COMPARISONS = 3_000_000;

    /**
     * Rules by the last part of the selector, for example "#id", ".class", "p" or "*".
     *
     * @var array<string, list<array{list<Compound>, int, int, array<string, string>, array<string, string>}>>
     */
    private array $rules = [];
    private int $count = 0;
    private int $comparisons = 0;

    /** @var array<string, string> Declarations of "@page" */
    private array $page = [];

    /** @var array<string, true> */
    private array $ignored = [];

    private bool $hasPseudoElements = false;

    /** @var \SplObjectStorage<DOMElement, array{int, int, int, int}> Place among the siblings and those of the same type, from both ends */
    private \SplObjectStorage $positions;

    /**
     * @param string $media Media type, for example "print" or "screen"
     */
    public function __construct(private readonly string $media = 'print')
    {
        $this->positions = new \SplObjectStorage();
    }

    /**
     * @return array<string, string>
     */
    public function getPageStyles(): array
    {
        return $this->page;
    }

    /**
     * Get selectors and at-rules that are not supported.
     *
     * @return list<string>
     */
    public function getIgnored(): array
    {
        return array_map(strval(...), array_keys($this->ignored));
    }

    public function hasPseudoElements(): bool
    {
        return $this->hasPseudoElements;
    }

    /**
     * Add the rules of a style sheet.
     *
     * @param string $media Media queries of the whole style sheet
     */
    public function add(string $css, string $media = ''): void
    {
        if (trim($media) !== '' && !$this->appliesTo($media)) {
            return;
        }
        $css = preg_replace('~/\*.*?(?:\*/|$)|<!--|-->~s', '', $css) ?? '';
        $this->parse($css);
    }

    /**
     * Get the declarations that apply to an element.
     *
     * @param string $pseudo "before" or "after" for the declarations of a pseudo-element
     * @return array{array<string, string>, array<string, string>} Normal and !important declarations
     */
    public function match(DOMElement $element, string $pseudo = ''): array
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
            foreach ($this->rules[$pseudo . $key] ?? [] as $rule) {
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
            } elseif ($depth < 3 && preg_match('/^@media\b(.*)$/isD', $prelude, $match) === 1 && $this->appliesTo($match[1])) {
                $this->parse($body, $depth + 1);
            } elseif (preg_match('/^@page$/i', $prelude) === 1) {
                // Boxes in the margins are at-rules inside of the rule.
                [$normal, $important] = Css::parseDeclarations(preg_replace('/@[\w-]+\s*\{[^}]*\}?/', '', $body, -1, $boxes) ?? '');
                $this->page = array_replace($this->page, $normal, $important);
                if ($boxes > 0) {
                    $this->ignore('@page margin boxes');
                }
            } elseif (preg_match('/^@(?:media|font-face|charset|import|(?:-\w+-)?keyframes)\b/i', $prelude) !== 1) {
                $this->ignore($prelude);
            }
        }
    }

    /**
     * Check media queries. Conditions such as "(max-width: 600px)" are not evaluated: they are
     * taken as met for print, where they have little use, and as not met for other media.
     */
    private function appliesTo(string $queries): bool
    {
        if (preg_match('/\bnot\b/i', $queries) === 1) {
            return false;
        }
        if ($this->media === 'print') {
            return preg_match('/\b(?:print|all)\b/i', $queries) === 1;
        }
        foreach (explode(',', $queries) as $query) {
            if (preg_match('/^\s*(?:only\s+)?([a-z]+)\s*$/iD', $query, $match) === 1 && in_array(strtolower($match[1]), ['all', $this->media], true)) {
                return true;
            }
        }

        return false;
    }

    private function ignore(string $name): void
    {
        if (count($this->ignored) < 10) {
            $this->ignored[mb_strimwidth(mb_scrub(preg_replace('/\s+/', ' ', trim($name)) ?? '', 'UTF-8'), 0, 80, '...', 'UTF-8')] = true;
        }
    }

    private function addRule(string $selectors, string $body): void
    {
        [$normal, $important] = Css::parseDeclarations($body);

        foreach (self::splitSelectors($selectors) as $selector) {
            if (strlen($selector) > self::MAX_SELECTOR_BYTES) {
                $this->ignore(substr($selector, 0, 100));
                continue;
            }
            $pseudo = '';
            $plain = preg_replace_callback('/::?(before|after)\s*$/i', static function (array $match) use (&$pseudo): string {
                $pseudo = strtolower($match[1]);

                return '';
            }, $selector) ?? '';
            $parts = self::parseSelector($pseudo !== '' && preg_match('/(?:^|[\s>])$/', $plain) === 1 ? "$plain*" : $plain);
            if ($parts === null) {
                // Nothing in a PDF is pointed at, so these are not missed.
                if (trim($selector) !== '' && preg_match('/:(?:hover|focus|active|visited|focus-\w+)\b/i', $selector) !== 1) {
                    $this->ignore($selector);
                }
                continue;
            }
            $this->hasPseudoElements = $this->hasPseudoElements || $pseudo !== '';
            if (++$this->count > self::MAX_RULES) {
                throw new ConversionException('The style sheets have more than ' . self::MAX_RULES . ' rules');
            }

            $specificity = 0;
            foreach ($parts as [, $tag, $ids, $classes, $positions, $excluded]) {
                $specificity += self::getSpecificity([$tag, $ids, $classes, $positions]);
                foreach ($excluded as $simple) {
                    $specificity += self::getSpecificity($simple);
                }
            }

            [, $tag, $ids, $classes] = $parts[0];
            $key = match (true) {
                $ids !== [] => '#' . $ids[0],
                $classes !== [] => '.' . $classes[0],
                default => $tag ?? '*',
            };
            $this->rules[$pseudo . $key][] = [$parts, $specificity, $this->count, $normal, $important];
        }
    }

    /**
     * @param Simple $simple
     */
    private static function getSpecificity(array $simple): int
    {
        [$tag, $ids, $classes, $positions] = $simple;

        return count($ids) * 1_000_000 + (count($classes) + count($positions)) * 1000 + ($tag !== null ? 1 : 0);
    }

    /**
     * Split at commas, but not at those inside of ":not()".
     *
     * @return list<string>
     */
    private static function splitSelectors(string $selectors): array
    {
        if (stripos($selectors, ':not(') === false) {
            return Css::split($selectors, ',');
        }

        $result = [];
        $start = $position = $depth = 0;
        $length = strlen($selectors);
        for (; ($position += strcspn($selectors, '(),', $position)) < $length; $position++) {
            if ($selectors[$position] === '(') {
                $depth++;
            } elseif ($selectors[$position] === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0) {
                $result[] = substr($selectors, $start, $position - $start);
                $start = $position + 1;
            }
        }
        $result[] = substr($selectors, $start);

        return $result;
    }

    /**
     * Parse the selectors in ":not()". They can not contain combinators or another ":not()".
     *
     * @return list<Simple>|null
     */
    private static function parseExcluded(string $selectors): ?array
    {
        $result = [];
        foreach (explode(',', $selectors) as $selector) {
            // Nothing in a PDF is pointed at, so these exclude nothing.
            if (preg_match('/^:(?:hover|focus|active|visited|focus-\w+)$/iD', $selector) === 1) {
                continue;
            }
            $parts = stripos($selector, ':not(') === false ? self::parseSelector($selector) : null;
            if ($parts === null || count($parts) !== 1) {
                return null;
            }
            [, $tag, $ids, $classes, $positions] = $parts[0];
            $result[] = [$tag, $ids, $classes, $positions];
        }

        return $result;
    }

    /**
     * Parse a selector, last compound first.
     *
     * @return list<Compound>|null
     */
    private static function parseSelector(string $selector): ?array
    {
        // Spaces inside of brackets do not separate anything.
        $selector = preg_replace_callback(
            '/\((?:[^()]++|(?R))*+\)/',
            static fn(array $match): string => preg_replace('/\s*([-+,()])\s*/', '$1', $match[0]) ?? '',
            str_ireplace(':root', 'html', $selector),
        ) ?? '';
        $selector = trim(preg_replace('/\s*>\s*/', ' > ', $selector) ?? '');
        $parts = [];
        $combinator = ' ';

        foreach (array_reverse(preg_split('/\s+/', $selector) ?: []) as $compound) {
            if ($compound === '>') {
                $combinator = '>';
                continue;
            }
            $excluded = [];
            $isValid = true;
            $compound = preg_replace_callback('/:not\(((?:[^()]++|\([^()]*\))++)\)/i', static function (array $match) use (&$excluded, &$isValid): string {
                $selectors = self::parseExcluded($match[1]);
                $isValid = $isValid && $selectors !== null;
                array_push($excluded, ...$selectors ?? []);

                return '';
            }, $compound, -1, $count) ?? '';
            if (!$isValid) {
                return null;
            }
            if ($count > 0 && $compound === '') {
                $compound = '*';
            }
            if (preg_match('/^(\*|[a-z][\w-]*)?((?:[.#][\w\x80-\xFF-]+|:[a-z-]+(?:\([^()]*\))?)*)$/iD', $compound, $match) !== 1 || $match[0] === '') {
                return null;
            }

            preg_match_all('/([.#:])([^.#:]+)/', $match[2], $simple, PREG_SET_ORDER);
            $ids = $classes = $positions = [];
            foreach ($simple as [, $type, $name]) {
                if ($type === ':') {
                    $position = self::parsePosition(strtolower($name));
                    if ($position === null) {
                        return null;
                    }
                    array_push($positions, ...$position);
                } elseif ($type === '#') {
                    $ids[] = $name;
                } else {
                    $classes[] = $name;
                }
            }

            $tag = in_array($match[1], ['', '*'], true) ? null : strtolower($match[1]);
            $parts[] = [$combinator, $tag, $ids, $classes, $positions, $excluded];
            $combinator = ' ';
        }

        return $parts === [] || count($parts) > 20 ? null : $parts;
    }

    /**
     * Parse a pseudo-class that depends on the place among the siblings.
     *
     * @return list<Position>|null
     */
    private static function parsePosition(string $name): ?array
    {
        if (preg_match('/^(first|last|only)-(child|of-type)$/D', $name, $match) === 1) {
            $isType = $match[2] === 'of-type';

            return match ($match[1]) {
                'first' => [[false, $isType, 0, 1]],
                'last' => [[true, $isType, 0, 1]],
                default => [[false, $isType, 0, 1], [true, $isType, 0, 1]],
            };
        }
        if (preg_match('/^nth-(last-)?(child|of-type)\((.+)\)$/D', $name, $match) !== 1) {
            return null;
        }

        $formula = ['odd' => '2n+1', 'even' => '2n'][$match[3]] ?? $match[3];
        if (preg_match('/^([+-]?\d{0,6})n([+-]\d{1,6})?$/D', $formula, $numbers) === 1) {
            $step = in_array($numbers[1], ['', '+', '-'], true) ? (int) ($numbers[1] . '1') : (int) $numbers[1];
            $start = (int) ($numbers[2] ?? 0);
        } elseif (preg_match('/^[+-]?\d{1,6}$/D', $formula) === 1) {
            [$step, $start] = [0, (int) $formula];
        } else {
            return null;
        }

        return [[$match[1] !== '', $match[2] === 'of-type', $step, $start]];
    }

    /**
     * @param Position $position
     */
    private function matchesPosition(array $position, DOMElement $element): bool
    {
        if (!$this->positions->offsetExists($element)) {
            $this->countSiblings($element);
        }
        [$fromEnd, $isType, $step, $start] = $position;
        $distance = $this->positions[$element][($isType ? 2 : 0) + ($fromEnd ? 1 : 0)] - $start;

        return $step === 0 ? $distance === 0 : $distance % $step === 0 && intdiv($distance, $step) >= 0;
    }

    /**
     * Count all siblings at once, since a table can have thousands of rows.
     */
    private function countSiblings(DOMElement $element): void
    {
        $siblings = $types = [];
        foreach ($element->parentNode->childNodes ?? [$element] as $sibling) {
            if ($sibling instanceof DOMElement) {
                $type = strtolower($sibling->tagName);
                $types[$type] = ($types[$type] ?? 0) + 1;
                $siblings[] = [$sibling, $types[$type], $type];
            }
        }
        $count = count($siblings);
        foreach ($siblings as $index => [$sibling, $typeIndex, $type]) {
            $this->positions[$sibling] = [$index + 1, $count - $index, $typeIndex, $types[$type] - $typeIndex + 1];
        }
    }

    /**
     * @param list<Compound> $parts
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
     * @param Compound $part
     */
    private function matchesCompound(array $part, DOMElement $element): bool
    {
        [, $tag, $ids, $classes, $positions, $excluded] = $part;
        if (!$this->matchesSimple([$tag, $ids, $classes, $positions], $element)) {
            return false;
        }
        foreach ($excluded as $simple) {
            if ($this->matchesSimple($simple, $element)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param Simple $simple
     */
    private function matchesSimple(array $simple, DOMElement $element): bool
    {
        if (++$this->comparisons > self::MAX_COMPARISONS) {
            throw new ConversionException('The style sheets are too complex');
        }

        [$tag, $ids, $classes, $positions] = $simple;
        if ($tag !== null && strtolower($element->tagName) !== $tag) {
            return false;
        }
        foreach ($ids as $id) {
            if ($element->getAttribute('id') !== $id) {
                return false;
            }
        }

        if ($classes !== [] && array_diff($classes, self::classes($element)) !== []) {
            return false;
        }
        foreach ($positions as $position) {
            if (!$this->matchesPosition($position, $element)) {
                return false;
            }
        }

        return true;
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
