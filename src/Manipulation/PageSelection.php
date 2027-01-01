<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

/**
 * Interprets the page arguments of the manipulation classes.
 *
 * @internal
 */
final class PageSelection
{
    /**
     * Get the selected page numbers, without those that do not exist.
     *
     * @param array<int>|string $pages Page numbers (1-indexed), 'all', or a list such as '1-3,5,8-'
     * @return list<int>
     *
     * @throws \InvalidArgumentException if a string cannot be understood
     */
    public static function resolve(array|string $pages, int $totalPages): array
    {
        if ($pages === 'all') {
            return $totalPages > 0 ? range(1, $totalPages) : [];
        }

        if (is_array($pages)) {
            return array_values(array_filter(
                $pages,
                static fn(int $page): bool => $page >= 1 && $page <= $totalPages,
            ));
        }

        $result = [];
        foreach (explode(',', $pages) as $part) {
            if (preg_match('/^\s*(\d{1,9})\s*(?:(-)\s*(\d{1,9})?\s*)?$/D', $part, $matches) !== 1) {
                throw new \InvalidArgumentException("Invalid page range: $pages");
            }

            $first = (int) $matches[1];
            $last = isset($matches[2]) ? (int) ($matches[3] ?? $totalPages) : $first;
            if (isset($matches[3]) && $last < $first) {
                throw new \InvalidArgumentException("Invalid page range: $pages");
            }
            for ($page = max(1, $first); $page <= min($last, $totalPages); $page++) {
                $result[$page] = $page;
            }
        }

        return array_values($result);
    }

    /**
     * Same as resolve(), for operations that need at least one page.
     *
     * @param array<int>|string $pages
     * @return non-empty-list<int>
     *
     * @throws \InvalidArgumentException if none of the pages exists
     */
    public static function require(array|string $pages, int $totalPages): array
    {
        $numbers = self::resolve($pages, $totalPages);
        if ($numbers === []) {
            throw new \InvalidArgumentException("None of the selected pages exists; the document has $totalPages");
        }

        return $numbers;
    }
}
