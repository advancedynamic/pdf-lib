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

    /** @var list<array{float, float, list<LayoutElement>}> Top, bottom and content of parts that are never cut */
    private array $atoms = [];

    /** @var list<BoxDecoration> */
    private array $decorations = [];

    /** @var list<array{float, float}> Areas that stay on one page if they fit */
    private array $keeps = [];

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
     * Add the content of another canvas. It must not be used afterwards.
     */
    public function merge(self $other, float $x, float $y): void
    {
        $other->shift([0, 0, 0], $other->mark(), $y);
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

    public function addPageBreak(float $top): void
    {
        $this->breaks[] = $top;
    }

    /**
     * Get the current end of the content, for shift().
     *
     * @return array{int, int, int}
     */
    public function mark(): array
    {
        return [count($this->atoms), count($this->decorations), count($this->keeps)];
    }

    /**
     * Move the content between two marks down.
     *
     * @param array{int, int, int} $from
     * @param array{int, int, int} $to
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
        $atomIndex = $rangeIndex = $boxIndex = $breakIndex = 0;
        /** @var array<int, true> $active */
        $active = [];
        $start = 0.0;

        do {
            if (count($pages) >= $maxPages) {
                throw new ConversionException("The document has more than $maxPages pages");
            }
            $page = new LayoutPage(count($pages) + 1, $pageWidth, $pageHeight);
            $pages[] = $page;
            $end = $start + $contentHeight;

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
                $this->drawBox($page, $boxes[$index], $start, $end, $contentTop);
                if ($boxes[$index]->bottom <= $end + self::EPSILON) {
                    unset($active[$index]);
                } else {
                    $split = true;
                }
            }

            for (; isset($atoms[$atomIndex]) && $atoms[$atomIndex][0] < $end - self::EPSILON; $atomIndex++) {
                foreach ($atoms[$atomIndex][2] as $element) {
                    $element->setX($contentLeft + $element->getX());
                    $element->setY($contentTop - ($element->getY() - $start));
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

    private function drawBox(LayoutPage $page, BoxDecoration $box, float $start, float $end, float $contentTop): void
    {
        $top = max($box->top, $start);
        $bottom = min($box->bottom, $end);
        $y = $contentTop - ($bottom - $start);
        $height = $bottom - $top;

        if ($box->background !== null) {
            $page->addElement(LayoutElement::rectangle($box->x, $y, $box->width, $height)->setBackgroundColor($box->background));
        }

        $borders = $box->borders;
        $isFirst = $box->top >= $start - self::EPSILON;
        $isLast = $box->bottom <= $end + self::EPSILON;

        if ($isFirst && $isLast && count($borders) === 4 && count(array_unique(array_map('serialize', $borders))) === 1) {
            [$width, $color] = $borders['top'] ?? [0.0, [0.0, 0.0, 0.0]];
            $page->addElement(
                LayoutElement::rectangle($box->x, $y, $box->width, $height)->setBorderColor($color)->setLineWidth($width),
            );
            return;
        }

        foreach ($borders as $side => [$width, $color]) {
            $half = $width / 2;
            $line = match ($side) {
                'top' => $isFirst ? [$box->x - $half, $y + $height - $half, $box->width + $width, $width] : null,
                'bottom' => $isLast ? [$box->x - $half, $y - $half, $box->width + $width, $width] : null,
                'left' => [$box->x - $half, $y, $width, $height],
                default => [$box->x + $box->width - $half, $y, $width, $height],
            };
            if ($line !== null) {
                $page->addElement(LayoutElement::rectangle(...$line)->setBackgroundColor($color));
            }
        }
    }
}
