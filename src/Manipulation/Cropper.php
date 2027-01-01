<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

use PdfLib\Page\PageBox;

/**
 * PDF Cropper - Modify page boxes (MediaBox, CropBox, BleedBox, TrimBox, ArtBox).
 *
 * Boxes are in the coordinates of the page before its rotation. Cropping hides
 * content, it does not remove it from the file. The rest of the document is kept
 * as described in PdfLib\Document\PdfDocument.
 *
 * @example
 * ```php
 * $cropper = new Cropper('document.pdf');
 * $cropper->setCropBox(50, 50, 545, 742)  // Add 50pt margins
 *         ->save('cropped.pdf');
 *
 * // Or resize to standard size
 * $cropper->resizeTo('A4')
 *         ->save('resized.pdf');
 * ```
 */
final class Cropper
{
    use LoadsDocument;

    // Standard page sizes in points (72 points = 1 inch)
    public const SIZE_A0 = [2384, 3370];
    public const SIZE_A1 = [1684, 2384];
    public const SIZE_A2 = [1191, 1684];
    public const SIZE_A3 = [842, 1191];
    public const SIZE_A4 = [595, 842];
    public const SIZE_A5 = [420, 595];
    public const SIZE_A6 = [298, 420];
    public const SIZE_LETTER = [612, 792];
    public const SIZE_LEGAL = [612, 1008];
    public const SIZE_TABLOID = [792, 1224];

    // Position constants for cropping alignment
    public const POSITION_CENTER = 'center';
    public const POSITION_TOP_LEFT = 'top-left';
    public const POSITION_TOP_RIGHT = 'top-right';
    public const POSITION_BOTTOM_LEFT = 'bottom-left';
    public const POSITION_BOTTOM_RIGHT = 'bottom-right';

    /** @var array<int, array<string, array{float, float, float, float}>> Page number => box type => [llx, lly, urx, ury] */
    private array $pageBoxes = [];

    /** @var array<string, array{float, float}> Named sizes */
    private static array $sizes = [
        'A0' => [2384, 3370],
        'A1' => [1684, 2384],
        'A2' => [1191, 1684],
        'A3' => [842, 1191],
        'A4' => [595, 842],
        'A5' => [420, 595],
        'A6' => [298, 420],
        'LETTER' => [612, 792],
        'LEGAL' => [612, 1008],
        'TABLOID' => [792, 1224],
    ];

    /**
     * Set MediaBox for pages.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function setMediaBox(
        float $llx,
        float $lly,
        float $urx,
        float $ury,
        array|string $pages = 'all',
    ): self {
        return $this->setBox('MediaBox', $llx, $lly, $urx, $ury, $pages);
    }

    /**
     * Set CropBox for pages.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function setCropBox(
        float $llx,
        float $lly,
        float $urx,
        float $ury,
        array|string $pages = 'all',
    ): self {
        return $this->setBox('CropBox', $llx, $lly, $urx, $ury, $pages);
    }

    /**
     * Set BleedBox for pages.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function setBleedBox(
        float $llx,
        float $lly,
        float $urx,
        float $ury,
        array|string $pages = 'all',
    ): self {
        return $this->setBox('BleedBox', $llx, $lly, $urx, $ury, $pages);
    }

    /**
     * Set TrimBox for pages.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function setTrimBox(
        float $llx,
        float $lly,
        float $urx,
        float $ury,
        array|string $pages = 'all',
    ): self {
        return $this->setBox('TrimBox', $llx, $lly, $urx, $ury, $pages);
    }

    /**
     * Set ArtBox for pages.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function setArtBox(
        float $llx,
        float $lly,
        float $urx,
        float $ury,
        array|string $pages = 'all',
    ): self {
        return $this->setBox('ArtBox', $llx, $lly, $urx, $ury, $pages);
    }

    /**
     * Crop to specific dimensions.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function cropTo(
        float $width,
        float $height,
        array|string $pages = 'all',
        string $position = self::POSITION_CENTER,
    ): self {
        $pageNumbers = PageSelection::resolve($pages, $this->getPageCount());

        foreach ($pageNumbers as $pageNum) {
            [$left, $bottom, $right, $top] = $this->getMediaBox($pageNum);

            [$llx, $lly] = $this->calculateCropPosition(
                $position,
                $right - $left,
                $top - $bottom,
                $width,
                $height,
            );
            $llx += $left;
            $lly += $bottom;

            $this->setBox('CropBox', $llx, $lly, $llx + $width, $lly + $height, [$pageNum]);
        }

        return $this;
    }

    /**
     * Crop to standard size.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function cropToSize(
        string $size,
        array|string $pages = 'all',
        string $position = self::POSITION_CENTER,
    ): self {
        $dimensions = $this->getPageSizeDimensions($size);
        if ($dimensions === null) {
            throw new \InvalidArgumentException("Unknown page size: $size");
        }

        return $this->cropTo($dimensions[0], $dimensions[1], $pages, $position);
    }

    /**
     * Resize pages to standard size (changes MediaBox).
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function resizeTo(string $size, array|string $pages = 'all'): self
    {
        $dimensions = $this->getPageSizeDimensions($size);
        if ($dimensions === null) {
            throw new \InvalidArgumentException("Unknown page size: $size");
        }

        return $this->resizeToCustom($dimensions[0], $dimensions[1], $pages);
    }

    /**
     * Resize pages to custom dimensions (changes MediaBox).
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function resizeToCustom(float $width, float $height, array|string $pages = 'all'): self
    {
        return $this->setMediaBox(0, 0, $width, $height, $pages);
    }

    /**
     * Add uniform margin to all sides.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function addMargin(float $margin, array|string $pages = 'all'): self
    {
        return $this->addMargins($margin, $margin, $margin, $margin, $pages);
    }

    /**
     * Add different margins to each side.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function addMargins(
        float $top,
        float $right,
        float $bottom,
        float $left,
        array|string $pages = 'all',
    ): self {
        $pageNumbers = PageSelection::resolve($pages, $this->getPageCount());

        foreach ($pageNumbers as $pageNum) {
            [$llx, $lly, $urx, $ury] = $this->getMediaBox($pageNum);

            $this->setBox('CropBox', $llx + $left, $lly + $bottom, $urx - $right, $ury - $top, [$pageNum]);
        }

        return $this;
    }

    /**
     * Remove margins by expanding CropBox to MediaBox.
     *
     * @param array<int>|string $pages Page numbers or 'all'
     */
    public function removeMargins(array|string $pages = 'all'): self
    {
        $pageNumbers = PageSelection::resolve($pages, $this->getPageCount());

        foreach ($pageNumbers as $pageNum) {
            $this->setBox('CropBox', ...[...$this->getMediaBox($pageNum), [$pageNum]]);
        }

        return $this;
    }

    /**
     * Get MediaBox for a specific page.
     *
     * @return array{float, float, float, float}
     */
    public function getMediaBox(int $pageNum): array
    {
        return $this->getBox(PageBox::MEDIA_BOX, $pageNum) ?? $this->getPage($pageNum)->getMediaBox()->toArray();
    }

    /**
     * Get all boxes for a specific page.
     *
     * @return array<string, array{float, float, float, float}>
     */
    public function getAllBoxes(int $pageNum): array
    {
        $boxes = [];
        foreach (['MediaBox', 'CropBox', 'BleedBox', 'TrimBox', 'ArtBox'] as $boxType) {
            $box = $this->getBox($boxType, $pageNum);
            if ($box !== null) {
                $boxes[$boxType] = $box;
            }
        }

        return $boxes;
    }

    /**
     * Get supported standard sizes.
     *
     * @return array<string, array{float, float}>
     */
    public static function getSupportedSizes(): array
    {
        return self::$sizes;
    }

    /**
     * Get dimensions for a standard size.
     *
     * @return array{float, float}|null
     */
    public static function getPageSizeDimensions(string $size): ?array
    {
        $size = strtoupper($size);
        return self::$sizes[$size] ?? null;
    }

    /**
     * Clear all pending box modifications.
     */
    public function clearBoxes(): self
    {
        $this->pageBoxes = [];
        return $this;
    }

    /**
     * Apply box modifications and return result.
     */
    public function apply(): SplitResult
    {
        $document = $this->openDocument();

        foreach ($this->pageBoxes as $pageNum => $boxes) {
            foreach ($boxes as $boxType => $box) {
                $document->getPage($pageNum - 1)?->setBox($boxType, PageBox::fromArray($box));
            }
        }

        return new SplitResult($document->render());
    }

    /**
     * Apply box modifications and save to file.
     */
    public function save(string $outputPath): bool
    {
        return $this->apply()->save($outputPath);
    }

    /**
     * Apply box modifications and save to file (alias for save).
     */
    public function applyToFile(string $outputPath): bool
    {
        return $this->save($outputPath);
    }

    /**
     * Set a specific box type.
     *
     * @param array<int>|string $pages
     */
    private function setBox(
        string $boxType,
        float $llx,
        float $lly,
        float $urx,
        float $ury,
        array|string $pages,
    ): self {
        $pageNumbers = PageSelection::resolve($pages, $this->getPageCount());

        if (!is_finite($llx + $lly + $urx + $ury) || $llx >= $urx || $lly >= $ury) {
            throw new \InvalidArgumentException("$boxType must enclose an area: [$llx $lly $urx $ury]");
        }

        foreach ($pageNumbers as $pageNum) {
            $this->pageBoxes[$pageNum][$boxType] = [$llx, $lly, $urx, $ury];
        }

        return $this;
    }

    /**
     * Get a specific box for a page, including pending changes.
     *
     * @return array{float, float, float, float}|null Null if the page does not define it
     */
    private function getBox(string $boxType, int $pageNum): ?array
    {
        $page = $this->getPage($pageNum);

        return $this->pageBoxes[$pageNum][$boxType] ?? $page->getBox($boxType)?->toArray();
    }

    private function reset(): void
    {
        $this->pageBoxes = [];
    }

    /**
     * Calculate crop position based on alignment.
     *
     * @return array{float, float}
     */
    private function calculateCropPosition(
        string $position,
        float $currentWidth,
        float $currentHeight,
        float $newWidth,
        float $newHeight,
    ): array {
        return match ($position) {
            self::POSITION_TOP_LEFT => [0, $currentHeight - $newHeight],
            self::POSITION_TOP_RIGHT => [$currentWidth - $newWidth, $currentHeight - $newHeight],
            self::POSITION_BOTTOM_LEFT => [0, 0],
            self::POSITION_BOTTOM_RIGHT => [$currentWidth - $newWidth, 0],
            default => [ // center
                ($currentWidth - $newWidth) / 2,
                ($currentHeight - $newHeight) / 2,
            ],
        };
    }
}
