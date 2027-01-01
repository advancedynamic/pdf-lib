<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

/**
 * PDF Splitter - Extract and split pages from PDFs.
 *
 * The new files contain the selected pages with their resources, annotations and
 * form fields, and the bookmarks and links that lead to them. Nothing of the
 * other pages is included: links to them lose their destination. See Merger for
 * what else is kept and what is not.
 *
 * @example
 * ```php
 * $splitter = new Splitter('document.pdf');
 * $splitter->extractPage(3)->save('page3.pdf');
 * $splitter->splitByPageCount(5, outputDir: './chunks/');
 * ```
 */
final class Splitter
{
    use LoadsDocument;

    /**
     * Extract a single page.
     *
     * @param int $pageNumber 1-indexed page number
     */
    public function extractPage(int $pageNumber): SplitResult
    {
        return $this->extractPages([$pageNumber]);
    }

    /**
     * Extract specific pages.
     *
     * @param array<int>|string $pages Page numbers (1-indexed) or range string
     *
     * @throws \InvalidArgumentException if none of the pages exists
     */
    public function extractPages(array|string $pages): SplitResult
    {
        $document = $this->getDocument();
        $numbers = PageSelection::require($pages, $document->getPageCount());

        return new SplitResult(
            $document->extractPages(array_map(static fn(int $page): int => $page - 1, $numbers))->render(),
        );
    }

    /**
     * Split into individual page files.
     *
     * @param string $outputDir Output directory
     * @param string $prefix Start of the file names, followed by the page number
     * @return array<int, string> Created file paths
     */
    public function splitToFiles(string $outputDir, string $prefix = 'page_'): array
    {
        $pageCount = $this->getPageCount();

        if (strpbrk($prefix, '/\\') !== false) {
            throw new \InvalidArgumentException('The file prefix must not contain a path');
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0755, true)) {
            throw new \RuntimeException("Could not create output directory: $outputDir");
        }

        $files = [];

        for ($i = 1; $i <= $pageCount; $i++) {
            $filename = rtrim($outputDir, '/') . DIRECTORY_SEPARATOR . $prefix . $i . '.pdf';
            if (!$this->extractPage($i)->save($filename)) {
                throw new \RuntimeException("Could not write file: $filename");
            }
            $files[$i] = $filename;
        }

        return $files;
    }

    /**
     * Split by page count (chunks).
     *
     * @param int $pagesPerChunk Pages per output file
     * @return array<int, SplitResult> Array of results
     */
    public function splitByPageCount(int $pagesPerChunk): array
    {
        if ($pagesPerChunk < 1) {
            throw new \InvalidArgumentException('Pages per chunk must be at least 1');
        }

        $chunks = [];
        $pageCount = $this->getPageCount();

        for ($i = 1; $i <= $pageCount; $i += $pagesPerChunk) {
            $end = min($i + $pagesPerChunk - 1, $pageCount);
            $chunks[] = $this->extractPages(range($i, $end));
        }

        return $chunks;
    }

    /**
     * Split at specific page numbers.
     *
     * @param array<int> $splitPoints Page numbers where splits occur
     * @return array<int, SplitResult>
     */
    public function splitAtPages(array $splitPoints): array
    {
        sort($splitPoints);
        $pageCount = $this->getPageCount();
        $chunks = [];
        $start = 1;

        foreach ($splitPoints as $splitPoint) {
            if ($splitPoint > $start && $splitPoint <= $pageCount) {
                $chunks[] = $this->extractPages(range($start, $splitPoint - 1));
                $start = $splitPoint;
            }
        }

        // Remaining pages
        if ($start <= $pageCount) {
            $chunks[] = $this->extractPages(range($start, $pageCount));
        }

        return $chunks;
    }

    /**
     * Extract odd pages only.
     */
    public function extractOddPages(): SplitResult
    {
        $pageCount = $this->getPageCount();
        $oddPages = [];

        for ($i = 1; $i <= $pageCount; $i += 2) {
            $oddPages[] = $i;
        }

        return $this->extractPages($oddPages);
    }

    /**
     * Extract even pages only.
     */
    public function extractEvenPages(): SplitResult
    {
        $pageCount = $this->getPageCount();
        $evenPages = [];

        for ($i = 2; $i <= $pageCount; $i += 2) {
            $evenPages[] = $i;
        }

        return $this->extractPages($evenPages);
    }

    /**
     * Extract pages in reverse order.
     */
    public function extractReversed(): SplitResult
    {
        return $this->extractPages(array_reverse(PageSelection::resolve('all', $this->getPageCount())));
    }

    /**
     * Extract first N pages.
     */
    public function extractFirst(int $count): SplitResult
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('Number of pages must be at least 1');
        }
        return $this->extractRange(1, $count);
    }

    /**
     * Extract last N pages.
     */
    public function extractLast(int $count): SplitResult
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('Number of pages must be at least 1');
        }
        $pageCount = $this->getPageCount();
        return $this->extractRange($pageCount - min($count, $pageCount) + 1, $pageCount);
    }

    /**
     * Extract a range of pages.
     *
     * @param int $from Start page (1-indexed, inclusive)
     * @param int $to End page (1-indexed, inclusive)
     */
    public function extractRange(int $from, int $to): SplitResult
    {
        $pageCount = $this->getPageCount();
        $from = max(1, $from);
        $to = min($to, $pageCount);

        if ($from > $to) {
            throw new \InvalidArgumentException("Invalid range: $from to $to");
        }

        return $this->extractPages(range($from, $to));
    }
}
