<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

/**
 * PDF Rotator - Rotate PDF pages.
 *
 * Rotations are added to the one that a page already has, and a later call for
 * the same page replaces an earlier one. The rest of the document is kept as
 * described in PdfLib\Document\PdfDocument.
 *
 * @example
 * ```php
 * $rotator = new Rotator('document.pdf');
 * $rotator->rotatePages(90)  // Rotate all pages 90° clockwise
 *         ->save('rotated.pdf');
 *
 * // Or rotate specific pages
 * $rotator->rotatePage(1, 90)
 *         ->rotatePage(3, 180)
 *         ->save('rotated.pdf');
 * ```
 */
final class Rotator
{
    use LoadsDocument;

    /** @var array<int, int> Page number => degrees to add */
    private array $rotations = [];

    /** @var array<int, true> Pages whose existing rotation is ignored */
    private array $resetPages = [];

    /**
     * Rotate a single page.
     *
     * @param int $pageNum 1-indexed page number
     * @param int $degrees Rotation in degrees (0, 90, 180, 270)
     */
    public function rotatePage(int $pageNum, int $degrees): self
    {
        $this->getPage($pageNum);

        $this->rotations[$pageNum] = $this->normalizeRotation($degrees);
        return $this;
    }

    /**
     * Rotate multiple pages.
     *
     * @param int $degrees Rotation in degrees
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function rotatePages(int $degrees, array|string $pages = 'all'): self
    {
        $pageNumbers = PageSelection::resolve($pages, $this->getPageCount());
        $normalizedDegrees = $this->normalizeRotation($degrees);

        foreach ($pageNumbers as $pageNum) {
            $this->rotations[$pageNum] = $normalizedDegrees;
        }

        return $this;
    }

    /**
     * Rotate all pages 90° clockwise.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function rotateClockwise(array|string $pages = 'all'): self
    {
        return $this->rotatePages(90, $pages);
    }

    /**
     * Rotate all pages 90° counter-clockwise (270°).
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function rotateCounterClockwise(array|string $pages = 'all'): self
    {
        return $this->rotatePages(270, $pages);
    }

    /**
     * Rotate all pages 180° (upside down).
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function rotateUpsideDown(array|string $pages = 'all'): self
    {
        return $this->rotatePages(180, $pages);
    }

    /**
     * Rotate odd pages only.
     */
    public function rotateOddPages(int $degrees): self
    {
        $pageCount = $this->getPageCount();
        $normalizedDegrees = $this->normalizeRotation($degrees);

        for ($i = 1; $i <= $pageCount; $i += 2) {
            $this->rotations[$i] = $normalizedDegrees;
        }

        return $this;
    }

    /**
     * Rotate even pages only.
     */
    public function rotateEvenPages(int $degrees): self
    {
        $pageCount = $this->getPageCount();
        $normalizedDegrees = $this->normalizeRotation($degrees);

        for ($i = 2; $i <= $pageCount; $i += 2) {
            $this->rotations[$i] = $normalizedDegrees;
        }

        return $this;
    }

    /**
     * Reset rotation for a specific page to 0, whatever the document says.
     */
    public function resetPageRotation(int $pageNum): self
    {
        $this->getPage($pageNum);

        $this->rotations[$pageNum] = 0;
        $this->resetPages[$pageNum] = true;
        return $this;
    }

    /**
     * Reset all rotations to 0.
     */
    public function resetAllRotations(): self
    {
        $pageCount = $this->getPageCount();
        for ($i = 1; $i <= $pageCount; $i++) {
            $this->resetPageRotation($i);
        }

        return $this;
    }

    /**
     * Get the rotation that a page will have, including pending changes.
     *
     * @param int $pageNum 1-indexed page number
     * @return int Rotation in degrees
     */
    public function getPageRotation(int $pageNum): int
    {
        $existing = isset($this->resetPages[$pageNum]) ? 0 : $this->getPage($pageNum)->getRotation();

        return ($existing + ($this->rotations[$pageNum] ?? 0)) % 360;
    }

    /**
     * Get all pending rotations.
     *
     * @return array<int, int> Page number => degrees
     */
    public function getAllRotations(): array
    {
        return $this->rotations;
    }

    /**
     * Clear pending rotations.
     */
    public function clearRotations(): self
    {
        $this->reset();
        return $this;
    }

    /**
     * Apply rotations and return result.
     */
    public function apply(): SplitResult
    {
        $document = $this->openDocument();

        foreach (array_keys($this->rotations) as $pageNum) {
            $document->getPage($pageNum - 1)?->setRotation($this->getPageRotation($pageNum));
        }

        return new SplitResult($document->render());
    }

    /**
     * Apply rotations and save to file.
     */
    public function save(string $outputPath): bool
    {
        return $this->apply()->save($outputPath);
    }

    /**
     * Apply rotations and save to file (alias for save).
     */
    public function applyToFile(string $outputPath): bool
    {
        return $this->save($outputPath);
    }

    /**
     * Normalize rotation to valid PDF values (0, 90, 180, 270).
     */
    private function normalizeRotation(int $degrees): int
    {
        // Normalize to 0-359
        $degrees = $degrees % 360;
        if ($degrees < 0) {
            $degrees += 360;
        }

        // Round to nearest 90
        if ($degrees < 45) {
            return 0;
        }
        if ($degrees < 135) {
            return 90;
        }
        if ($degrees < 225) {
            return 180;
        }
        if ($degrees < 315) {
            return 270;
        }

        return 0;
    }

    private function reset(): void
    {
        $this->rotations = [];
        $this->resetPages = [];
    }
}
