<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * One endless page. Content is placed here first and then cut into pages.
 *
 * Distances are measured from the top, downwards. The y value of an element is
 * its baseline (text) or its bottom edge (images and rectangles).
 *
 * @internal
 */
final class Canvas
{
    private const EPSILON = 0.001;
    private const MAX_REPEATED = 500_000;

    /** @var list<array{float, float, list<LayoutElement>}> Top, bottom and content of parts that are never cut */
    private array $atoms = [];

    /** @var list<BoxDecoration> */
    private array $decorations = [];

    /** @var list<array{float, float}> Areas that stay on one page if they fit */
    private array $keeps = [];

    /**
     * Headers of tables, to repeat on the following pages: marks around the
     * content, top, bottom, and the end of the table.
     *
     * @var list<array{array{int, int, int, int}, array{int, int, int, int}, float, float, float}>
     */
    private array $headers = [];

    /** @var list<float> Positions of forced page breaks */
    private array $breaks = [];

    /**
     * @param list<LayoutElement> $elements
     */
    public function addAtom(float $top, float $bottom, array $elements): void
    {
        $this->atoms[] = [$top, $bottom, $elements];
    }

    /**
     * Add a box behind everything that follows. Set its bottom when it is known.
     */
    public function addDecoration(BoxDecoration $decoration): void
    {
        $this->decorations[] = $decoration;
    }

    /**
     * Make the content between two marks transparent, or transform it.
     *
     * @param array{int, int, int, int} $from
     * @param array{int, int, int, int} $to
     * @param array{float, float, float, float, float, float}|null $matrix
     * @param float $x Point that stays in place
     * @param float $y Point that stays in place
     */
    public function addEffect(array $from, array $to, float $opacity, ?array $matrix, float $x, float $y): void
    {
        for ($i = $from[0]; $i < $to[0]; $i++) {
            foreach ($this->atoms[$i][2] as $element) {
                $element->addEffect($opacity, $matrix, $x - $element->getX(), $element->getY() - $y);
            }
        }
        for ($i = $from[1]; $i < $to[1]; $i++) {
            $box = $this->decorations[$i];
            $box->opacity *= $opacity;
            if ($matrix !== null) {
                $box->transform = Transform::append($box->transform, $matrix, $x - $box->x, $box->top - $y);
            }
        }
    }

    /**
     * Add the content of another canvas. It must not be used afterwards.
     */
    public function merge(self $other, float $x, float $y): void
    {
        $other->shift([0, 0, 0, 0], $other->mark(), $y);
        $mark = $this->mark();
        $move = static fn(array $position): array => [
            $position[0] + $mark[0], $position[1] + $mark[1], $position[2] + $mark[2], $position[3] + $mark[3],
        ];
        foreach ($other->headers as [$from, $to, $top, $bottom, $end]) {
            $this->headers[] = [$move($from), $move($to), $top, $bottom, $end];
        }
        foreach ($other->atoms as $atom) {
            foreach ($atom[2] as $element) {
                $element->setX($element->getX() + $x);
            }
            $this->atoms[] = $atom;
        }
        foreach ($other->decorations as $decoration) {
            $decoration->x += $x;
            $this->decorations[] = $decoration;
        }
        array_push($this->keeps, ...$other->keeps);
    }

    public function keepTogether(float $top, float $bottom): void
    {
        $this->keeps[] = [$top, $bottom];
    }

    /**
     * Repeat the content between two marks on each page on which a table continues.
     *
     * @param array{int, int, int, int} $from
     * @param array{int, int, int, int} $to
     * @param float $end End of the last row of the table
     */
    public function repeatHeader(array $from, array $to, float $top, float $bottom, float $end): void
    {
        $this->headers[] = [$from, $to, $top, $bottom, $end];
    }

    public function addPageBreak(float $top): void
    {
        $this->breaks[] = $top;
    }

    /**
     * Get the current end of the content, for shift().
     *
     * @return array{int, int, int, int}
     */
    public function mark(): array
    {
        return [count($this->atoms), count($this->decorations), count($this->keeps), count($this->headers)];
    }

    /**
     * Move the content between two marks down.
     *
     * @param array{int, int, int, int} $from
     * @param array{int, int, int, int} $to
     */
    public function shift(array $from, array $to, float $distance): void
    {
        for ($i = $from[0]; $i < $to[0]; $i++) {
            $this->atoms[$i][0] += $distance;
            $this->atoms[$i][1] += $distance;
            foreach ($this->atoms[$i][2] as $element) {
                $element->setY($element->getY() + $distance);
            }
        }
        for ($i = $from[1]; $i < $to[1]; $i++) {
            $this->decorations[$i]->top += $distance;
            $this->decorations[$i]->bottom += $distance;
        }
        for ($i = $from[2]; $i < $to[2]; $i++) {
            $this->keeps[$i][0] += $distance;
            $this->keeps[$i][1] += $distance;
        }
        for ($i = $from[3]; $i < $to[3]; $i++) {
            $this->headers[$i][2] += $distance;
            $this->headers[$i][3] += $distance;
            $this->headers[$i][4] += $distance;
        }
    }

    /**
     * Get everything as if the page had no end. The canvas must not be used afterwards.
     *
     * @param float $left Distance from the left
     * @param float $top PDF coordinate of the upper end
     * @return array<LayoutElement>
     */
    public function getElements(float $left, float $top): array
    {
        $page = new LayoutPage(1, 0.0, 0.0);
        foreach ($this->decorations as $box) {
            if ($box->bottom - $box->top > self::EPSILON) {
                $box->x += $left;
                $this->drawBox($page, $box, 0.0, PHP_FLOAT_MAX, $top);
            }
        }
        foreach ($this->atoms as [, , $elements]) {
            foreach ($elements as $element) {
                $page->addElement($element->setX($left + $element->getX())->setY($top - $element->getY()));
            }
        }

        return $page->getElements();
    }

    /**
     * Cut the canvas into pages.
     *
     * @param float $contentLeft Distance of the content area from the left
     * @param float $contentTop PDF coordinate of the upper end of the content area
     * @param float $contentHeight Height of the content area
     * @return list<LayoutPage>
     */
    public function paginate(float $pageWidth, float $pageHeight, float $contentLeft, float $contentTop, float $contentHeight, int $maxPages): array
    {
        foreach ($this->decorations as $box) {
            $box->x += $contentLeft;
        }

        // Elements are moved when they are placed, so headers need a copy.
        $headers = [];
        foreach ($this->headers as [$from, $to, $top, $bottom, $end]) {
            $elements = [];
            for ($i = $from[0]; $i < $to[0]; $i++) {
                foreach ($this->atoms[$i][2] as $element) {
                    $elements[] = clone $element;
                }
            }
            $headers[] = [$from[1], $to[1], $top, $bottom, $end, $elements];
        }
        usort($headers, static fn(array $a, array $b): int => $a[3] <=> $b[3]);

        $atoms = $this->atoms;
        usort($atoms, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $ranges = [];
        foreach ($atoms as [$top, $bottom]) {
            $ranges[] = [$top, $bottom];
        }
        foreach ($this->keeps as $keep) {
            if ($keep[1] - $keep[0] <= $contentHeight) {
                $ranges[] = $keep;
            }
        }
        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        /** @var array<int, BoxDecoration> $boxes */
        $boxes = array_filter($this->decorations, static fn(BoxDecoration $box): bool => $box->bottom - $box->top > self::EPSILON);
        uasort($boxes, static fn(BoxDecoration $a, BoxDecoration $b): int => $a->top <=> $b->top);
        $boxOrder = array_keys($boxes);

        $breaks = $this->breaks;
        sort($breaks);

        $pages = [];
        $atomIndex = $rangeIndex = $boxIndex = $breakIndex = $headerIndex = $repeated = 0;
        /** @var array<int, true> $openHeaders */
        $openHeaders = [];
        /** @var array<int, true> $active */
        $active = [];
        $start = 0.0;

        do {
            if (count($pages) >= $maxPages) {
                throw new ConversionException("The document has more than $maxPages pages");
            }
            $page = new LayoutPage(count($pages) + 1, $pageWidth, $pageHeight);
            $pages[] = $page;

            // Headers of the tables that continue here take up the top of the page.
            for (; isset($headers[$headerIndex]) && $headers[$headerIndex][3] <= $start + self::EPSILON; $headerIndex++) {
                $openHeaders[$headerIndex] = true;
            }
            $pageHeaders = [];
            $reserved = 0.0;
            foreach (array_keys($openHeaders) as $index) {
                [, , $top, $bottom, $tableEnd] = $headers[$index];
                if ($tableEnd <= $start + self::EPSILON) {
                    unset($openHeaders[$index]);
                } elseif ($reserved + $bottom - $top <= $contentHeight / 2) {
                    $pageHeaders[] = [...$headers[$index], $reserved];
                    $reserved += $bottom - $top;
                }
            }
            $pageTop = $contentTop - $reserved;
            $end = $start + $contentHeight - $reserved;

            while (isset($breaks[$breakIndex]) && $breaks[$breakIndex] <= $start + self::EPSILON) {
                $breakIndex++;
            }
            if (isset($breaks[$breakIndex]) && $breaks[$breakIndex] < $end) {
                $end = $breaks[$breakIndex];
            }

            // Move the end up until it cuts nothing that has to stay whole
            $candidates = [];
            for (; isset($ranges[$rangeIndex]) && $ranges[$rangeIndex][0] < $end - self::EPSILON; $rangeIndex++) {
                $candidates[] = $ranges[$rangeIndex];
            }
            usort($candidates, static fn(array $a, array $b): int => $b[1] <=> $a[1]);
            foreach ($candidates as [$top, $bottom]) {
                if ($bottom > $end + self::EPSILON && $top < $end - self::EPSILON && $top > $start + self::EPSILON) {
                    $end = $top;
                }
            }
            while ($rangeIndex > 0 && $ranges[$rangeIndex - 1][0] >= $end - self::EPSILON) {
                $rangeIndex--;
            }

            for (; isset($boxOrder[$boxIndex]) && $boxes[$boxOrder[$boxIndex]]->top < $end - self::EPSILON; $boxIndex++) {
                $active[$boxOrder[$boxIndex]] = true;
            }
            ksort($active);
            $split = false;
            foreach (array_keys($active) as $index) {
                $box = $boxes[$index];
                $extra = 0.0;
                foreach ($box->top < $start - self::EPSILON ? $pageHeaders : [] as [$first, , $top, $bottom]) {
                    // A box around the whole table is also around its header.
                    if ($index < $first && $box->top <= $top + self::EPSILON && $box->bottom >= $bottom - self::EPSILON) {
                        $extra += $bottom - $top;
                    }
                }
                $this->drawBox($page, $box, $start, $end, $pageTop, $extra);
                if ($boxes[$index]->bottom <= $end + self::EPSILON) {
                    unset($active[$index]);
                } else {
                    $split = true;
                }
            }

            foreach ($pageHeaders as [$first, $last, $top, , , $elements, $offset]) {
                $repeated += $last - $first + count($elements);
                if ($repeated > self::MAX_REPEATED) {
                    throw new ConversionException('The headers of the tables are repeated too often');
                }
                for ($i = $first; $i < $last; $i++) {
                    if ($this->decorations[$i]->bottom - $this->decorations[$i]->top > self::EPSILON) {
                        $this->drawBox($page, $this->decorations[$i], $top, PHP_FLOAT_MAX, $contentTop - $offset);
                    }
                }
                foreach ($elements as $element) {
                    $element = clone $element;
                    $element->setX($contentLeft + $element->getX());
                    $element->setY($contentTop - $offset - ($element->getY() - $top));
                    $page->addElement($element);
                }
            }

            for (; isset($atoms[$atomIndex]) && $atoms[$atomIndex][0] < $end - self::EPSILON; $atomIndex++) {
                foreach ($atoms[$atomIndex][2] as $element) {
                    $element->setX($contentLeft + $element->getX());
                    $element->setY($pageTop - ($element->getY() - $start));
                    $page->addElement($element);
                }
            }

            // Skip empty space at the top of the next page
            $next = [];
            if (isset($atoms[$atomIndex])) {
                $next[] = $atoms[$atomIndex][0];
            }
            if (isset($boxOrder[$boxIndex])) {
                $next[] = $boxes[$boxOrder[$boxIndex]]->top;
            }
            $start = $split || $next === [] ? $end : max($end, min($next));
        } while ($split || $next !== []);

        return $pages;
    }

    /**
     * @param float $extra Height to add above a box that continues from the page before
     */
    private function drawBox(
        LayoutPage $page,
        BoxDecoration $box,
        float $start,
        float $end,
        float $contentTop,
        float $extra = 0.0,
    ): void {
        $top = max($box->top, $start);
        $bottom = min($box->bottom, $end);
        $y = $contentTop - ($bottom - $start);
        $height = $bottom - $top + $extra;

        $radii = $box->getRadii($box->bottom - $box->top);
        $borders = $box->borders;
        $isFirst = $box->top >= $start - self::EPSILON;
        $isLast = $box->bottom <= $end + self::EPSILON;
        if ($radii !== []) {
            // Only the real ends of a box are round, not where a page cuts it.
            $radii = [
                $isFirst ? $radii[0] : 0.0,
                $isFirst ? $radii[1] : 0.0,
                $isLast ? $radii[2] : 0.0,
                $isLast ? $radii[3] : 0.0,
            ];
        }

        $elements = [];
        if ($box->background !== null) {
            $elements[] = LayoutElement::rectangle($box->x, $y, $box->width, $height)
                ->setBackgroundColor($box->background)
                ->setExtra('radii', $radii);
        }

        if ($isFirst && $isLast && count($borders) === 4 && count(array_unique(array_map('serialize', $borders))) === 1) {
            [$width, $color] = $borders['top'] ?? [0.0, [0.0, 0.0, 0.0]];
            $elements[] = LayoutElement::rectangle($box->x, $y, $box->width, $height)
                ->setBorderColor($color)
                ->setLineWidth($width)
                ->setExtra('radii', $radii);
            $borders = [];
        }

        $widest = $borders === [] ? 0.0 : max(array_column($borders, 0)) / 2;
        $clip = $radii === [] || $borders === [] ? null : [
            $box->x - $widest,
            $y - $widest,
            $box->width + 2 * $widest,
            $height + 2 * $widest,
            array_map(static fn(float $radius): float => $radius > 0 ? $radius + $widest : 0.0, $radii),
        ];
        $above = $isFirst ? ($borders['top'][0] ?? 0.0) / 2 : 0.0;
        $below = $isLast ? ($borders['bottom'][0] ?? $box->shared['bottom'] ?? 0.0) / 2 : 0.0;
        foreach ($borders as $side => [$width, $color]) {
            $half = $width / 2;
            // The corners belong to the upper and lower border. Drawn twice, they would be darker.
            [$lower, $length] = isset($color[3]) ? [$y + $below, max(0.0, $height - $above - $below)] : [$y, $height];
            [$before, $after] = [$half, $half];
            if (isset($color[3])) {
                $before = ($borders['left'][0] ?? $width) / 2;
                $after = isset($box->shared['right']) ? -$box->shared['right'] / 2 : ($borders['right'][0] ?? $width) / 2;
            }
            $line = match ($side) {
                'top' => $isFirst ? [$box->x - $before, $y + $height - $half, max(0.0, $box->width + $before + $after), $width] : null,
                'bottom' => $isLast ? [$box->x - $before, $y - $half, max(0.0, $box->width + $before + $after), $width] : null,
                'left' => [$box->x - $half, $lower, $width, $length],
                default => [$box->x + $box->width - $half, $lower, $width, $length],
            };
            if ($line !== null) {
                $elements[] = LayoutElement::rectangle(...$line)->setBackgroundColor($color)->setExtra('clip', $clip === null
                    ? null
                    : [$clip[0] - $line[0], $clip[1] - $line[1], $clip[2], $clip[3], $clip[4]]);
            }
        }

        foreach ($elements as $element) {
            $element->addEffect(
                $box->opacity,
                $box->transform,
                $box->x - $element->getX(),
                $contentTop - ($box->top - $start) - $element->getY(),
            );
            $page->addElement($element);
        }
    }
}
