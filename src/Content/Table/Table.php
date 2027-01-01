<?php

declare(strict_types=1);

namespace PdfLib\Content\Table;

use PdfLib\Color\ColorFactory;
use PdfLib\Color\RgbColor;
use PdfLib\Content\Text\TextStyle;
use PdfLib\Content\Text\TextWrapper;
use PdfLib\Font\Font;
use PdfLib\Font\FontFactory;
use PdfLib\Font\Type1Font;
use PdfLib\Page\Page;

/**
 * Table layout and rendering for PDF.
 *
 * Cell text is UTF-8. It is wrapped to the width of the cell.
 *
 * @example
 * ```php
 * $table = new Table();
 * $table->setWidth(500)
 *       ->setPosition(50, 700)
 *       ->addHeaderRow(['Name', 'Age', 'City'])
 *       ->addRow(['John', '30', 'New York'])
 *       ->addRow(['Jane', '25', 'Los Angeles']);
 *
 * $table->render($page);
 * ```
 */
final class Table
{
    /** @var array<int, array<int, TableCell>> */
    private array $rows = [];

    /** @var array<int, float> Column widths */
    private array $columnWidths = [];

    /** @var array<int, float> Row heights */
    private array $rowHeights = [];

    /** @var array<int, int> First row that is not covered by a rowspan, by column */
    private array $freeRows = [];

    private float $x = 0;
    private float $y = 0;
    private float $tableWidth = 0;
    private int $numColumns = 0;

    // Default styling
    private float $cellPadding = 2.0;
    private float $borderWidth = 0.2;
    private string $borderColor = '#000000';
    private float $fontSize = 10.0;
    private Font $font;
    private ?Font $headerFont = null;

    // Header styling
    private string $headerBackgroundColor = '#E0E0E0';
    private string $headerTextColor = '#000000';
    private bool $headerBold = true;

    // Auto-sizing
    private bool $autoSize = true;

    public function __construct()
    {
        $this->font = Type1Font::helvetica();
    }

    /**
     * Create a new table.
     */
    public static function create(): self
    {
        return new self();
    }

    // Position methods

    public function setPosition(float $x, float $y): self
    {
        $this->x = $x;
        $this->y = $y;
        return $this;
    }

    public function getX(): float
    {
        return $this->x;
    }

    public function setX(float $x): self
    {
        $this->x = $x;
        return $this;
    }

    public function getY(): float
    {
        return $this->y;
    }

    public function setY(float $y): self
    {
        $this->y = $y;
        return $this;
    }

    // Dimension methods

    public function getWidth(): float
    {
        return $this->tableWidth;
    }

    public function setWidth(float $width): self
    {
        $this->tableWidth = $width;
        return $this;
    }

    public function getRowCount(): int
    {
        return count($this->rows);
    }

    public function getColumnCount(): int
    {
        return $this->numColumns;
    }

    // Style methods

    /**
     * Set the padding of cells that do not set their own.
     */
    public function setCellPadding(float $padding): self
    {
        $this->cellPadding = $padding;
        return $this;
    }

    public function setBorderWidth(float $width): self
    {
        $this->borderWidth = $width;
        return $this;
    }

    public function setBorderColor(string $color): self
    {
        $this->borderColor = $color;
        return $this;
    }

    public function setFontSize(float $size): self
    {
        $this->fontSize = $size;
        return $this;
    }

    /**
     * Use a standard font by name or alias, for example "Times" or "Arial".
     *
     * @throws \InvalidArgumentException if the font is unknown; for a font
     *                                   file, use setFont()
     */
    public function setFontFamily(string $family): self
    {
        return $this->setFont(FontFactory::create($family));
    }

    /**
     * Use a font for all cells that do not have their own font family.
     */
    public function setFont(Font $font): self
    {
        $this->font = $font;
        return $this;
    }

    /**
     * Use a font for header cells.
     *
     * By default, headers use the bold variant of the table font if it is a
     * standard font, and the table font itself otherwise.
     */
    public function setHeaderFont(?Font $font): self
    {
        $this->headerFont = $font;
        return $this;
    }

    public function setHeaderBackgroundColor(string $color): self
    {
        $this->headerBackgroundColor = $color;
        return $this;
    }

    public function setHeaderTextColor(string $color): self
    {
        $this->headerTextColor = $color;
        return $this;
    }

    /**
     * Use the bold variant of a standard font for header cells.
     */
    public function setHeaderBold(bool $bold): self
    {
        $this->headerBold = $bold;
        return $this;
    }

    public function setAutoSize(bool $autoSize): self
    {
        $this->autoSize = $autoSize;
        return $this;
    }

    /**
     * Set column widths manually.
     *
     * @param array<int, float> $widths
     */
    public function setColumnWidths(array $widths): self
    {
        $this->columnWidths = $widths;
        $this->autoSize = false;
        return $this;
    }

    // Row methods

    /**
     * Add a header row.
     *
     * @param array<int, string|TableCell> $cells
     * @param array<string, mixed> $style
     */
    public function addHeaderRow(array $cells, array $style = []): self
    {
        return $this->addRow($cells, $style, true);
    }

    /**
     * Add a data row.
     *
     * @param array<int, string|TableCell> $cells
     * @param array<string, mixed> $style
     */
    public function addRow(array $cells, array $style = [], bool $isHeader = false): self
    {
        $rowIndex = count($this->rows);
        $row = [];
        $colIndex = 0;

        foreach ($cells as $cell) {
            // Skip occupied cells
            while ($this->isCellOccupied($rowIndex, $colIndex)) {
                $colIndex++;
            }

            // Convert string to TableCell
            if (is_string($cell)) {
                $cell = new TableCell($cell);
            }

            // Apply row style
            if (!empty($style)) {
                $cell->mergeStyle($style);
            }

            // Set header properties
            if ($isHeader) {
                $cell->setIsHeader(true);
                $cell->mergeStyle([
                    'backgroundColor' => $this->headerBackgroundColor,
                    'textColor' => $this->headerTextColor,
                ]);
            }

            // Set position
            $cell->setRowIndex($rowIndex);
            $cell->setColIndex($colIndex);

            // Mark cells as occupied for colspan/rowspan
            $this->markCellOccupied($rowIndex, $colIndex, $cell->getColspan(), $cell->getRowspan());

            $row[$colIndex] = $cell;
            $colIndex += $cell->getColspan();
        }

        $this->rows[$rowIndex] = $row;
        $this->numColumns = max($this->numColumns, $colIndex);

        return $this;
    }

    /**
     * Get a specific row.
     *
     * @return array<int, TableCell>|null
     */
    public function getRow(int $index): ?array
    {
        return $this->rows[$index] ?? null;
    }

    /**
     * Get a specific cell.
     */
    public function getCell(int $row, int $col): ?TableCell
    {
        return $this->rows[$row][$col] ?? null;
    }

    // Calculation methods

    /**
     * Calculate table layout.
     */
    public function calculate(): void
    {
        foreach ($this->rows as $row) {
            foreach ($row as $cell) {
                $cell->setDefaultPadding($this->cellPadding);
            }
        }

        if ($this->autoSize) {
            $this->calculateColumnWidths();
        }
        $this->calculateRowHeights();
        $this->calculateCellPositions();
    }

    /**
     * Calculate column widths based on content.
     *
     * Columns share the table width in proportion to their content, but each is
     * wide enough for its longest word as long as all of them fit.
     */
    private function calculateColumnWidths(): void
    {
        $this->columnWidths = [];
        if ($this->numColumns === 0) {
            return;
        }
        if ($this->tableWidth <= 0) {
            $this->tableWidth = 500; // Default width
        }

        $contentWidths = $this->collectColumnWidths($this->measureCellWidth(...));
        $wordWidths = $this->collectColumnWidths($this->measureWordWidth(...));
        if (array_sum($wordWidths) >= $this->tableWidth) {
            $this->columnWidths = $this->shareWidth($this->tableWidth, $wordWidths);
            return;
        }

        $freeWidth = $this->tableWidth;
        do {
            $widths = $this->shareWidth($freeWidth, $contentWidths);
            $narrow = array_filter(
                $widths,
                static fn(float $width, int $column): bool => $width < $wordWidths[$column],
                ARRAY_FILTER_USE_BOTH,
            );
            foreach (array_keys($narrow) as $column) {
                $this->columnWidths[$column] = $wordWidths[$column];
                $freeWidth -= $wordWidths[$column];
                unset($contentWidths[$column]);
            }
        } while ($narrow !== []);

        $this->columnWidths += $widths;
    }

    /**
     * Collect the width that each column needs for its cells.
     *
     * @param callable(TableCell): float $measure
     *
     * @return array<int, float>
     */
    private function collectColumnWidths(callable $measure): array
    {
        $widths = array_fill(0, $this->numColumns, 0.0);
        $spanningCells = [];
        foreach ($this->rows as $row) {
            foreach ($row as $column => $cell) {
                if ($cell->getColspan() === 1) {
                    $widths[$column] = max($widths[$column], $measure($cell));
                } else {
                    $spanningCells[] = [$column, $cell];
                }
            }
        }

        // Widen columns evenly for cells that span them
        foreach ($spanningCells as [$column, $cell]) {
            $colspan = $cell->getColspan();
            $missing = $measure($cell) - array_sum(array_slice($widths, $column, $colspan));
            for ($i = 0; $i < $colspan && $missing > 0; $i++) {
                $widths[$column + $i] += $missing / $colspan;
            }
        }

        return $widths;
    }

    /**
     * Divide a width in proportion to the given widths, or evenly if all are 0.
     *
     * @param array<int, float> $widths
     *
     * @return array<int, float>
     */
    private function shareWidth(float $total, array $widths): array
    {
        $sum = array_sum($widths);

        return array_map(
            static fn(float $width): float => $sum > 0 ? $width * $total / $sum : $total / count($widths),
            $widths,
        );
    }

    /**
     * Calculate row heights based on content.
     */
    private function calculateRowHeights(): void
    {
        $this->rowHeights = [];
        $spanningCells = [];

        // First pass: calculate heights for non-spanned cells
        foreach ($this->rows as $rowIndex => $row) {
            $height = $this->fontSize + $this->cellPadding * 2;
            foreach ($row as $cell) {
                if ($this->getVisibleRowspan($cell) === 1) {
                    $height = max($height, $this->measureCellHeight($cell));
                } else {
                    $spanningCells[] = [$rowIndex, $cell];
                }
            }
            $this->rowHeights[$rowIndex] = $height;
        }

        // Second pass: distribute the extra height of rowspan cells
        foreach ($spanningCells as [$rowIndex, $cell]) {
            $rowspan = $this->getVisibleRowspan($cell);
            $extra = $this->measureCellHeight($cell) - array_sum(array_slice($this->rowHeights, $rowIndex, $rowspan));
            for ($i = 0; $i < $rowspan && $extra > 0; $i++) {
                $this->rowHeights[$rowIndex + $i] += $extra / $rowspan;
            }
        }
    }

    /**
     * Calculate cell positions.
     */
    private function calculateCellPositions(): void
    {
        $columnX = [$this->x];
        for ($column = 0; $column < $this->numColumns; $column++) {
            $columnX[] = $columnX[$column] + ($this->columnWidths[$column] ?? 0.0);
        }

        $currentY = $this->y;
        foreach ($this->rows as $rowIndex => $row) {
            foreach ($row as $column => $cell) {
                $cell->setX($columnX[$column]);
                $cell->setY($currentY);
                $cell->setWidth($this->getSpanWidth($cell));
                $cell->setHeight(array_sum(
                    array_slice($this->rowHeights, $rowIndex, $this->getVisibleRowspan($cell)),
                ));
            }

            $currentY -= $this->rowHeights[$rowIndex];
        }
    }

    /**
     * Render the table to a page.
     */
    public function render(Page $page): void
    {
        $this->calculate();

        foreach ($this->rows as $row) {
            foreach ($row as $cell) {
                $this->renderCell($page, $cell);
            }
        }
    }

    /**
     * Render a single cell of this table. Needs calculate() before.
     *
     * render() does this for all cells. It is for callers that do something else
     * around each of them.
     */
    public function renderCell(Page $page, TableCell $cell): void
    {
        $x = $cell->getX();
        $y = $cell->getY();
        $width = $cell->getWidth();
        $height = $cell->getHeight();

        // Draw background
        $bgColor = $cell->getBackgroundColor();
        if ($bgColor !== null && strtolower($bgColor) !== 'transparent') {
            $page->addRectangle($x, $y - $height, $width, $height, [
                'fill' => true,
                'fillColor' => $this->parseColor($bgColor),
            ]);
        }

        // Draw borders
        $borderWidth = $cell->getBorderWidth() ?? $this->borderWidth;
        $borderColor = $cell->getBorderColor() ?? $this->borderColor;

        if ($borderWidth > 0) {
            $colorRgb = $this->parseColor($borderColor);

            if ($cell->hasBorderTop()) {
                $page->addLine($x, $y, $x + $width, $y, [
                    'lineWidth' => $borderWidth,
                    'color' => $colorRgb,
                ]);
            }

            if ($cell->hasBorderBottom()) {
                $page->addLine($x, $y - $height, $x + $width, $y - $height, [
                    'lineWidth' => $borderWidth,
                    'color' => $colorRgb,
                ]);
            }

            if ($cell->hasBorderLeft()) {
                $page->addLine($x, $y, $x, $y - $height, [
                    'lineWidth' => $borderWidth,
                    'color' => $colorRgb,
                ]);
            }

            if ($cell->hasBorderRight()) {
                $page->addLine($x + $width, $y, $x + $width, $y - $height, [
                    'lineWidth' => $borderWidth,
                    'color' => $colorRgb,
                ]);
            }
        }

        // Draw text
        if ($cell->getContent() === '') {
            return;
        }

        $style = $this->createTextStyle($cell);
        $fontSize = $style->getFontSize();
        $wrapper = new TextWrapper($style);
        $lines = $this->wrapContent($cell, $style);
        $availableWidth = $width - $cell->getHorizontalPadding();
        $extraLines = (count($lines) - 1) * $style->getLeading();

        // Baseline of the first line
        $textY = match ($cell->getVAlign()) {
            TableCell::VALIGN_MIDDLE => $y - ($height + $fontSize - $extraLines) / 2,
            TableCell::VALIGN_BOTTOM => $y - $height + $cell->getPaddingBottom() + $extraLines,
            default => $y - $cell->getPaddingTop() - $fontSize,
        };

        foreach ($lines as ['text' => $line, 'endsParagraph' => $endsParagraph]) {
            if ($line !== '') {
                $textWidth = $style->getTextWidth($line);
                $textX = match ($cell->getHAlign()) {
                    TableCell::ALIGN_CENTER => $x + ($width - $textWidth) / 2,
                    TableCell::ALIGN_RIGHT => $x + $width - $cell->getPaddingRight() - $textWidth,
                    default => $x + $cell->getPaddingLeft(),
                };
                $isJustified = $cell->getHAlign() === TableCell::ALIGN_JUSTIFY && !$endsParagraph;
                $page->addText($line, $textX, $textY, $isJustified ? $wrapper->justify($line, $availableWidth) : $style);
            }
            $textY -= $style->getLeading();
        }
    }

    /**
     * Get the total table height.
     */
    public function getTotalHeight(): float
    {
        $this->calculate();
        return array_sum($this->rowHeights);
    }

    /**
     * Mark cells as occupied for colspan/rowspan tracking.
     */
    private function markCellOccupied(int $rowIndex, int $colIndex, int $colspan, int $rowspan): void
    {
        for ($i = 0; $i < $colspan; $i++) {
            $this->freeRows[$colIndex + $i] = max($this->freeRows[$colIndex + $i] ?? 0, $rowIndex + $rowspan);
        }
    }

    /**
     * Check if a cell position is occupied.
     */
    private function isCellOccupied(int $rowIndex, int $colIndex): bool
    {
        return ($this->freeRows[$colIndex] ?? 0) > $rowIndex;
    }

    /**
     * Get the number of existing rows that a cell covers.
     */
    private function getVisibleRowspan(TableCell $cell): int
    {
        return min($cell->getRowspan(), count($this->rows) - $cell->getRowIndex());
    }

    /**
     * Get the width of the columns that a cell covers.
     */
    private function getSpanWidth(TableCell $cell): float
    {
        $width = 0.0;
        for ($i = 0; $i < $cell->getColspan(); $i++) {
            $width += $this->columnWidths[$cell->getColIndex() + $i] ?? 0.0;
        }

        return $width;
    }

    private function createTextStyle(TableCell $cell): TextStyle
    {
        $family = $cell->getFontFamily();
        $font = $family !== null ? FontFactory::create($family) : $this->font;
        if ($cell->isHeader() && $family === null && $this->headerFont !== null) {
            $font = $this->headerFont;
        } elseif ($cell->isHeader() && $this->headerBold && $font instanceof Type1Font) {
            $font = $font->toBold();
        }

        return new TextStyle(
            $font,
            $cell->getFontSize() ?? $this->fontSize,
            new RgbColor(...$this->parseColor($cell->getTextColor() ?? '#000000')),
        );
    }

    /**
     * @return list<array{text: string, endsParagraph: bool}>
     */
    private function wrapContent(TableCell $cell, TextStyle $style): array
    {
        // The smallest positive width still wraps, 0 would turn wrapping off.
        $width = max(0.001, $this->getSpanWidth($cell) - $cell->getHorizontalPadding());

        return (new TextWrapper($style))->wrap($cell->getContent(), $width);
    }

    /**
     * Measure the width of a cell whose content is not wrapped.
     */
    private function measureCellWidth(TableCell $cell): float
    {
        $style = $this->createTextStyle($cell);
        $width = 0.0;
        foreach ((new TextWrapper($style))->wrap($cell->getContent(), 0) as $line) {
            $width = max($width, $style->getTextWidth($line['text']));
        }

        return $width + $cell->getHorizontalPadding();
    }

    /**
     * Measure the width of a cell whose content is wrapped after each word.
     */
    private function measureWordWidth(TableCell $cell): float
    {
        $style = $this->createTextStyle($cell);
        $width = 0.0;
        foreach (preg_split('/[ \t\r\n\f\x0B]+/', $cell->getContent()) ?: [] as $word) {
            $width = max($width, $style->getTextWidth($word));
        }

        return $width + $cell->getHorizontalPadding();
    }

    /**
     * Measure cell height based on content.
     */
    private function measureCellHeight(TableCell $cell): float
    {
        $style = $this->createTextStyle($cell);

        return count($this->wrapContent($cell, $style)) * $style->getLeading() + $cell->getVerticalPadding();
    }

    /**
     * Parse color string to RGB array. Unknown colors are shown as black.
     *
     * @return array{float, float, float}
     */
    private function parseColor(string $color): array
    {
        try {
            $rgb = ColorFactory::parse($color)->toRgb();
        } catch (\InvalidArgumentException) {
            $rgb = RgbColor::black();
        }

        return [$rgb->getRed(), $rgb->getGreen(), $rgb->getBlue()];
    }
}
