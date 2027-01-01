<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

use PdfLib\Document\PdfDocument;
use PdfLib\Font\Font;
use PdfLib\Font\Type1Font;
use PdfLib\Page\Page;

/**
 * PDF Stamper - Add watermarks, page numbers, headers/footers.
 *
 * Stamps are added to the pages of the document, over their content or, with
 * LAYER_BACKGROUND, behind it. A stamp behind a page that paints its whole area,
 * such as a scan, cannot be seen. Everything else in the document is kept as
 * described in PdfLib\Document\PdfDocument.
 *
 * Positions, and the x and y of a stamp, are measured from the lower left corner
 * of the page as it is displayed: cropped and rotated.
 *
 * All methods that add stamps accept these options: font (a PdfLib\Font\Font),
 * fontSize, color, opacity (0 to 1), rotation (degrees counter-clockwise),
 * position, margin, x, y, pages and layer.
 *
 * @example
 * ```php
 * $stamper = new Stamper('document.pdf');
 * $stamper->addWatermark('CONFIDENTIAL', rotation: 45, opacity: 0.3)
 *         ->addPageNumbers('Page {page} of {total}', position: 'bottom-center')
 *         ->save('stamped.pdf');
 * ```
 */
final class Stamper
{
    use LoadsDocument;

    // Position constants
    public const POSITION_TOP_LEFT = 'top-left';
    public const POSITION_TOP_CENTER = 'top-center';
    public const POSITION_TOP_RIGHT = 'top-right';
    public const POSITION_CENTER_LEFT = 'center-left';
    public const POSITION_CENTER = 'center';
    public const POSITION_CENTER_RIGHT = 'center-right';
    public const POSITION_BOTTOM_LEFT = 'bottom-left';
    public const POSITION_BOTTOM_CENTER = 'bottom-center';
    public const POSITION_BOTTOM_RIGHT = 'bottom-right';

    // Layer constants
    public const LAYER_FOREGROUND = 'foreground';
    public const LAYER_BACKGROUND = 'background';

    /** @var list<array{type: string, config: array<string, mixed>, layer: string}> */
    private array $stamps = [];

    /**
     * Add a text stamp.
     *
     * @param array<string, mixed> $config Options, see above
     */
    public function addTextStamp(
        string $text,
        array $config = [],
        string $layer = self::LAYER_FOREGROUND,
    ): self {
        $this->stamps[] = [
            'type' => 'text',
            'config' => array_merge(['text' => $text], $config),
            'layer' => self::getLayerName($config['layer'] ?? $layer),
        ];

        return $this;
    }

    /**
     * Add a watermark (centered, rotated text).
     *
     * @param array<string, mixed> $config Options, see above
     */
    public function addWatermark(
        string $text,
        float $rotation = 45.0,
        float $opacity = 0.3,
        array $config = [],
    ): self {
        return $this->addTextStamp($text, array_merge([
            'position' => self::POSITION_CENTER,
            'rotation' => $rotation,
            'opacity' => $opacity,
            'fontSize' => 72.0,
        ], $config), self::LAYER_BACKGROUND);
    }

    /**
     * Add a "DRAFT" watermark.
     *
     * @param array<int>|string $pages
     */
    public function addDraftWatermark(array|string $pages = 'all'): self
    {
        return $this->addWatermark('DRAFT', 45.0, 0.3, [
            'color' => [0.8, 0.0, 0.0],
            'pages' => $pages,
        ]);
    }

    /**
     * Add a "CONFIDENTIAL" watermark.
     *
     * @param array<int>|string $pages
     */
    public function addConfidentialWatermark(array|string $pages = 'all'): self
    {
        return $this->addWatermark('CONFIDENTIAL', 45.0, 0.3, [
            'color' => [0.8, 0.0, 0.0],
            'pages' => $pages,
        ]);
    }

    /**
     * Add a "COPY" watermark.
     *
     * @param array<int>|string $pages
     */
    public function addCopyWatermark(array|string $pages = 'all'): self
    {
        return $this->addWatermark('COPY', 45.0, 0.3, [
            'color' => [0.5, 0.5, 0.5],
            'pages' => $pages,
        ]);
    }

    /**
     * Add page numbers.
     *
     * @param string $format Format string with {page} and {total} placeholders
     * @param array<string, mixed> $config Options, see above
     */
    public function addPageNumbers(
        string $format = 'Page {page} of {total}',
        string $position = self::POSITION_BOTTOM_CENTER,
        array $config = [],
    ): self {
        $this->stamps[] = [
            'type' => 'page_number',
            'config' => array_merge([
                'format' => $format,
                'position' => $position,
                'fontSize' => 10.0,
            ], $config),
            'layer' => self::getLayerName($config['layer'] ?? self::LAYER_FOREGROUND),
        ];

        return $this;
    }

    /**
     * Add a header.
     *
     * @param array<string, mixed> $config Options, see above
     */
    public function addHeader(string $text, array $config = []): self
    {
        return $this->addTextStamp($text, array_merge([
            'position' => self::POSITION_TOP_CENTER,
            'fontSize' => 10.0,
            'margin' => 36.0, // 0.5 inch
        ], $config), self::LAYER_FOREGROUND);
    }

    /**
     * Add a footer.
     *
     * @param array<string, mixed> $config Options, see above
     */
    public function addFooter(string $text, array $config = []): self
    {
        return $this->addTextStamp($text, array_merge([
            'position' => self::POSITION_BOTTOM_CENTER,
            'fontSize' => 10.0,
            'margin' => 36.0,
        ], $config), self::LAYER_FOREGROUND);
    }

    /**
     * Add a date stamp.
     *
     * @param string $format PHP date format
     * @param array<string, mixed> $config Options, see above
     */
    public function addDateStamp(
        string $format = 'Y-m-d',
        string $position = self::POSITION_TOP_RIGHT,
        array $config = [],
    ): self {
        return $this->addTextStamp(date($format), array_merge([
            'position' => $position,
            'fontSize' => 10.0,
            'margin' => 36.0,
        ], $config), self::LAYER_FOREGROUND);
    }

    /**
     * Add a "VOID" stamp.
     *
     * @param array<int>|string $pages
     */
    public function addVoidStamp(array|string $pages = 'all'): self
    {
        return $this->addTextStamp('VOID', [
            'position' => self::POSITION_CENTER,
            'fontSize' => 144.0,
            'color' => [1.0, 0.0, 0.0],
            'opacity' => 0.5,
            'rotation' => 0.0,
            'pages' => $pages,
        ], self::LAYER_FOREGROUND);
    }

    /**
     * Clear all stamps.
     */
    public function clearStamps(): self
    {
        $this->stamps = [];
        return $this;
    }

    /**
     * Apply all stamps and return PDF document.
     */
    public function apply(): PdfDocument
    {
        $document = $this->openDocument();
        $totalPages = $document->getPageCount();

        foreach ($document->getPages()->all() as $index => $page) {
            foreach ($this->stamps as $stamp) {
                if (!$this->stampAppliesToPage($stamp['config']['pages'] ?? 'all', $index + 1, $totalPages)) {
                    continue;
                }

                $draw = fn(Page $page) => $this->drawStamp($page, $stamp, $index + 1, $totalPages);
                if ($stamp['layer'] === self::LAYER_BACKGROUND) {
                    $page->drawBehind($draw);
                } else {
                    $draw($page);
                }
            }
        }

        return $document;
    }

    /**
     * Apply stamps and save to file.
     */
    public function save(string $outputPath): bool
    {
        $document = $this->apply();
        return file_put_contents($outputPath, $document->render()) !== false;
    }

    /**
     * Apply stamps and save to file (alias for save).
     */
    public function applyToFile(string $outputPath): bool
    {
        return $this->save($outputPath);
    }

    private static function getLayerName(mixed $layer): string
    {
        if ($layer !== self::LAYER_FOREGROUND && $layer !== self::LAYER_BACKGROUND) {
            throw new \InvalidArgumentException('Layer must be one of the LAYER constants');
        }

        return $layer;
    }

    /**
     * Draw one stamp on a page.
     *
     * @param array{type: string, config: array<string, mixed>, layer: string} $stamp
     */
    private function drawStamp(Page $page, array $stamp, int $pageNum, int $totalPages): void
    {
        $config = $stamp['config'];
        $text = self::stringOption($config, 'text', '');
        if ($stamp['type'] === 'page_number') {
            $text = strtr(self::stringOption($config, 'format', 'Page {page} of {total}'), [
                '{page}' => (string) $pageNum,
                '{total}' => (string) $totalPages,
            ]);
        }

        $font = $config['font'] ?? Type1Font::helvetica();
        if (!$font instanceof Font) {
            throw new \InvalidArgumentException('Option "font" must be a ' . Font::class);
        }
        $fontSize = self::numberOption($config, 'fontSize', 12.0);
        $rotation = self::numberOption($config, 'rotation', 0.0);

        // Only the part of the page inside the MediaBox is displayed.
        $box = $page->getCropBox()->intersection($page->getMediaBox()) ?? $page->getMediaBox();
        $isSideways = $page->getRotation() % 180 !== 0;
        $width = $isSideways ? $box->getHeight() : $box->getWidth();
        $height = $isSideways ? $box->getWidth() : $box->getHeight();

        $textWidth = $font->getTextWidth($text, $fontSize);
        [$x, $y] = $this->calculatePosition(
            self::stringOption($config, 'position', self::POSITION_CENTER),
            $width,
            $height,
            self::numberOption($config, 'margin', 36.0),
            $fontSize,
            $textWidth,
        );

        // Turn the text around its center, so that it stays at its position.
        $angle = deg2rad($rotation);
        $middle = $fontSize * 0.35;
        $x += $textWidth / 2 - cos($angle) * $textWidth / 2 + sin($angle) * $middle;
        $y += $middle - sin($angle) * $textWidth / 2 - cos($angle) * $middle;

        // An explicit position is that of the start of the text.
        $x = self::numberOption($config, 'x', $x);
        $y = self::numberOption($config, 'y', $y);

        [$pageX, $pageY] = match ($page->getRotation()) {
            90 => [$box->getUrx() - $y, $box->getLly() + $x],
            180 => [$box->getUrx() - $x, $box->getUry() - $y],
            270 => [$box->getLlx() + $y, $box->getUry() - $x],
            default => [$box->getLlx() + $x, $box->getLly() + $y],
        };

        $page->addText($text, $pageX, $pageY, [
            'font' => $font,
            'fontSize' => $fontSize,
            'color' => $config['color'] ?? [0.0, 0.0, 0.0],
            'rotation' => $rotation + $page->getRotation(),
            'opacity' => self::numberOption($config, 'opacity', 1.0),
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function numberOption(array $config, string $name, float $default): float
    {
        $value = $config[$name] ?? $default;
        if (!is_numeric($value) || !is_finite((float) $value)) {
            throw new \InvalidArgumentException("Option \"$name\" must be a number");
        }

        return (float) $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $name, string $default): string
    {
        $value = $config[$name] ?? $default;

        return is_string($value)
            ? $value
            : throw new \InvalidArgumentException("Option \"$name\" must be a string");
    }

    /**
     * Check if stamp applies to a specific page.
     *
     * @param mixed $pages Page numbers, 'all', 'first', 'last', 'odd', 'even' or a range such as '2-5'
     */
    private function stampAppliesToPage(mixed $pages, int $pageNum, int $totalPages): bool
    {
        if ($pages === 'all') {
            return true;
        }

        if ($pages === 'first') {
            return $pageNum === 1;
        }

        if ($pages === 'last') {
            return $pageNum === $totalPages;
        }

        if ($pages === 'odd') {
            return $pageNum % 2 === 1;
        }

        if ($pages === 'even') {
            return $pageNum % 2 === 0;
        }

        if (is_array($pages)) {
            return in_array($pageNum, $pages, true);
        }

        if (!is_string($pages)) {
            throw new \InvalidArgumentException('Option "pages" must be an array or a string');
        }

        return in_array($pageNum, PageSelection::resolve($pages, $totalPages), true);
    }

    /**
     * Calculate position based on position constant.
     *
     * @return array{float, float}
     */
    private function calculatePosition(
        string $position,
        float $width,
        float $height,
        float $margin,
        float $fontSize,
        float $textWidth,
    ): array {
        // Capital letters are about 0.7 of the font size high.
        $middle = $height / 2 - $fontSize * 0.35;

        return match ($position) {
            self::POSITION_TOP_LEFT => [$margin, $height - $margin],
            self::POSITION_TOP_CENTER => [($width - $textWidth) / 2, $height - $margin],
            self::POSITION_TOP_RIGHT => [$width - $margin - $textWidth, $height - $margin],
            self::POSITION_CENTER_LEFT => [$margin, $middle],
            self::POSITION_CENTER => [($width - $textWidth) / 2, $middle],
            self::POSITION_CENTER_RIGHT => [$width - $margin - $textWidth, $middle],
            self::POSITION_BOTTOM_LEFT => [$margin, $margin + $fontSize],
            self::POSITION_BOTTOM_CENTER => [($width - $textWidth) / 2, $margin + $fontSize],
            self::POSITION_BOTTOM_RIGHT => [$width - $margin - $textWidth, $margin + $fontSize],
            default => [($width - $textWidth) / 2, $middle],
        };
    }
}
