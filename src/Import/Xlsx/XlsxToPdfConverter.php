<?php

declare(strict_types=1);

namespace PdfLib\Import\Xlsx;

use PdfLib\Document\PdfDocument;
use PdfLib\Font\Font;
use PdfLib\Html\ConversionException;
use PdfLib\Html\FontResolver;
use PdfLib\Html\LayoutElement;
use PdfLib\Html\LayoutEngine;
use PdfLib\Html\LayoutPage;
use PdfLib\Html\LayoutRenderer;
use PdfLib\Html\LineBreaker;
use PdfLib\Html\TextLine;
use PdfLib\Html\TextRun;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\OfficePackage;
use PdfLib\Page\PageSize;

/**
 * XLSX to PDF Converter.
 *
 * Converts Microsoft Excel XLSX files to PDF format using pure PHP.
 * XLSX files are ZIP archives containing XML files following the
 * SpreadsheetML specification.
 *
 * Values are converted, not the formatting. Dates, times and percentages are
 * recognized. Text wraps in its column, and sheets that are too wide continue on
 * further pages. Longer runs of empty rows and columns are left out. Merged
 * cells, charts and pictures are not supported. Files that exceed OfficeLimits
 * or contain a DOCTYPE are refused.
 */
class XlsxToPdfConverter
{
    private const MAX_EMPTY_ROWS = 20;
    private const MAX_EMPTY_COLUMNS = 3;
    private const MAX_COLUMN_WIDTH = 200.0;
    private const PADDING = 3.0;
    private const GRAY = [0.5, 0.5, 0.5];

    private PageSize $pageSize;
    private float $marginTop = 50;
    private float $marginRight = 50;
    private float $marginBottom = 50;
    private float $marginLeft = 50;
    private string $defaultFontFamily = 'Helvetica';
    private float $defaultFontSize = 10;
    private bool $landscape = false;
    private bool $sheetPerPage = false;
    private bool $showGridlines = true;
    private bool $showHeaders = true;

    /** @var array<int> Sheets to convert (empty = all, 1-based) */
    private array $sheets = [];

    private FontResolver $fonts;
    private OfficeLimits $limits;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct()
    {
        $this->pageSize = PageSize::a4();
        $this->fonts = new FontResolver();
        $this->limits = new OfficeLimits();
    }

    /**
     * Create a new converter instance.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Convert XLSX file to PDF file.
     */
    public function convert(string $xlsxPath, string $pdfPath): void
    {
        $pdf = $this->toPdfDocument($xlsxPath);
        $pdf->save($pdfPath);
    }

    /**
     * Convert XLSX file to PDF and return as binary string.
     */
    public function convertToString(string $xlsxPath): string
    {
        return $this->toPdfDocument($xlsxPath)->render();
    }

    /**
     * Convert XLSX file to PdfDocument object.
     *
     * @throws ConversionException If the file is not valid or exceeds a limit
     */
    public function toPdfDocument(string $xlsxPath): PdfDocument
    {
        $reader = new XlsxReader(OfficePackage::open($xlsxPath, 'XLSX', $this->limits), $this->limits);
        $sheets = $reader->read($this->sheets);
        if ($sheets === [] && $this->sheets !== []) {
            throw new \InvalidArgumentException('The workbook has none of the selected sheets');
        }

        return $this->renderToPdf($sheets);
    }

    /**
     * Set page size.
     *
     * @param string|PageSize $size Page size name or PageSize object
     */
    public function setPageSize(string|PageSize $size): self
    {
        if (is_string($size)) {
            $this->pageSize = match (strtolower($size)) {
                'a3' => PageSize::a3(),
                'a4' => PageSize::a4(),
                'a5' => PageSize::a5(),
                'letter' => PageSize::letter(),
                'legal' => PageSize::legal(),
                default => PageSize::a4(),
            };
        } else {
            $this->pageSize = $size;
        }

        return $this;
    }

    /**
     * Set landscape orientation.
     */
    public function setLandscape(bool $landscape = true): self
    {
        $this->landscape = $landscape;

        return $this;
    }

    /**
     * Set page margins.
     */
    public function setMargins(float $top, float $right, float $bottom, float $left): self
    {
        $this->marginTop = $top;
        $this->marginRight = $right;
        $this->marginBottom = $bottom;
        $this->marginLeft = $left;

        return $this;
    }

    /**
     * Set default font.
     */
    public function setDefaultFont(string $family, float $size = 10): self
    {
        $this->defaultFontFamily = $family;
        $this->defaultFontSize = $size;

        return $this;
    }

    /**
     * Create a new page for each sheet. Otherwise a sheet follows the one before
     * on the same page if there is space for its name and first rows.
     */
    public function setSheetPerPage(bool $perPage = true): self
    {
        $this->sheetPerPage = $perPage;

        return $this;
    }

    /**
     * Show or hide gridlines.
     */
    public function showGridlines(bool $show = true): self
    {
        $this->showGridlines = $show;

        return $this;
    }

    /**
     * Show or hide row/column headers.
     */
    public function showHeaders(bool $show = true): self
    {
        $this->showHeaders = $show;

        return $this;
    }

    /**
     * Set specific sheets to convert.
     *
     * @param array<int> $sheets Sheet numbers (1-based)
     */
    public function setSheets(array $sheets): self
    {
        $this->sheets = $sheets;

        return $this;
    }

    /**
     * Register a font for a family name used in the file.
     *
     * Other families are mapped to Helvetica, Times or Courier. These only have
     * the characters of Western European languages.
     */
    public function registerFont(
        string $family,
        Font $regular,
        ?Font $bold = null,
        ?Font $italic = null,
        ?Font $boldItalic = null,
    ): self {
        $this->fonts->register($family, $regular, $bold, $italic, $boldItalic);

        return $this;
    }

    /**
     * Set limits for the size of the file and the result.
     */
    public function setLimits(OfficeLimits $limits): self
    {
        $this->limits = $limits;

        return $this;
    }

    /**
     * Get messages about characters that are missing in the last document.
     *
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Render parsed sheets to PDF.
     *
     * @param list<array{name: string, rows: array<int, array<int, array{text: string, number: bool}>>}> $sheets
     */
    private function renderToPdf(array $sheets): PdfDocument
    {
        $pageSize = $this->landscape ? $this->pageSize->landscape() : $this->pageSize;
        $width = $pageSize->getWidth() - $this->marginLeft - $this->marginRight;
        $height = $pageSize->getHeight() - $this->marginTop - $this->marginBottom;
        $lineHeight = $this->defaultFontSize * 1.3;
        $rowPadding = $this->defaultFontSize * 0.4;
        $headerWidth = $this->showHeaders ? 30.0 : 0.0;
        if ($width - $headerWidth < 40 || $height < 5 * ($lineHeight + $rowPadding) || $this->defaultFontSize <= 0) {
            throw new \InvalidArgumentException('The margins leave no space for content');
        }

        $pages = [];
        $page = null;
        $y = 0.0;
        $newPage = function () use (&$pages, &$page, &$y, $pageSize): LayoutPage {
            if (count($pages) >= $this->limits->maxPages) {
                throw new ConversionException("The document has more than {$this->limits->maxPages} pages");
            }
            $page = new LayoutPage(count($pages) + 1, $pageSize->getWidth(), $pageSize->getHeight());
            $pages[] = $page;
            $y = $pageSize->getHeight() - $this->marginTop;

            return $page;
        };

        $breaker = new LineBreaker();
        $font = $this->fonts->resolve($this->defaultFontFamily);
        $titleFont = $this->fonts->resolve($this->defaultFontFamily, true);
        $run = fn(string $text, float $size, bool $bold = false, array $color = [0.0, 0.0, 0.0]): TextRun => new TextRun(
            $text,
            $bold ? $titleFont : $font,
            $this->defaultFontFamily,
            $size,
            $bold,
            color: [(float) ($color[0] ?? 0), (float) ($color[1] ?? 0), (float) ($color[2] ?? 0)],
            lineHeight: 1.3,
            preserve: true,
        );
        $draw = function (LayoutPage $page, TextLine $line, float $x, float $top): void {
            foreach ($line->segments as $segment) {
                foreach (LayoutEngine::createSegment($segment, $x, 0.0) as $element) {
                    $page->addElement($element->setY($top - $line->ascent - $element->getY()));
                }
            }
        };

        foreach ($sheets as $sheet) {
            $rows = self::addGaps($sheet['rows']);
            if ($rows === []) {
                continue;
            }

            /** @var array<int, array<int, list<TextLine>>> $cells */
            $cells = [];
            $rowLines = [];
            [$columnWidths, $runs] = $this->measureColumns($sheet['rows'], $breaker, $run, $width - $headerWidth);
            foreach ($runs as $row => $cellRuns) {
                foreach ($cellRuns as $column => $cellRun) {
                    $cells[$row][$column] = $breaker->break([$cellRun], $columnWidths[$column] - 2 * self::PADDING);
                    $rowLines[$row] = max($rowLines[$row] ?? 1, count($cells[$row][$column]));
                }
            }
            unset($runs);

            $titleHeight = ($this->defaultFontSize + 2) * 2;
            foreach (self::splitColumns($columnWidths, $width - $headerWidth) as $index => $columns) {
                $needed = $titleHeight + 4 * ($lineHeight + $rowPadding);
                if ($page === null || $index > 0 || $this->sheetPerPage || $y - $needed < $this->marginBottom) {
                    $page = $newPage();
                } else {
                    $y -= $lineHeight;
                }

                foreach (array_slice($breaker->break([$run($sheet['name'], $this->defaultFontSize + 2, true)], $width), 0, 1) as $line) {
                    $draw($page, $line, $this->marginLeft, $y);
                }
                $y -= $titleHeight;
                $this->drawColumnNames($page, $columns, $y, $lineHeight, $breaker, $run, $draw);
                $y -= $this->showHeaders ? $lineHeight + $rowPadding : 0;

                foreach ($rows as $row) {
                    $total = $rowLines[$row] ?? 1;
                    $fullHeight = $total * $lineHeight + $rowPadding;

                    // A row stays on one page if it fits, otherwise its lines are spread
                    for ($first = 0; $first < $total; $first += $count) {
                        $count = (int) floor(($y - $this->marginBottom - $rowPadding + 0.001) / $lineHeight);
                        $topOfPage = $pageSize->getHeight() - $this->marginTop - ($this->showHeaders ? $lineHeight + $rowPadding : 0);
                        $fitsOnNext = $fullHeight <= $topOfPage - $this->marginBottom;
                        if ($count < 1 || ($first === 0 && $count < $total && $fitsOnNext)) {
                            $page = $newPage();
                            $this->drawColumnNames($page, $columns, $y, $lineHeight, $breaker, $run, $draw);
                            $y -= $this->showHeaders ? $lineHeight + $rowPadding : 0;
                            $count = (int) floor(($y - $this->marginBottom - $rowPadding + 0.001) / $lineHeight);
                        }
                        $count = max(1, min($count, $total - $first));
                        $rowHeight = $count * $lineHeight + $rowPadding;

                        if ($this->showHeaders && $first === 0) {
                            foreach ($breaker->break([$run((string) $row, $this->defaultFontSize * 0.8, false, self::GRAY)], 100) as $line) {
                                $draw($page, $line, $this->marginLeft, $y - $rowPadding / 2);
                            }
                        }

                        $x = $this->marginLeft + $headerWidth;
                        foreach ($columns as $column => $columnWidth) {
                            if ($this->showGridlines) {
                                $page->addElement(
                                    LayoutElement::rectangle($x, $y - $rowHeight, $columnWidth, $rowHeight)
                                        ->setBorderColor([0.78, 0.78, 0.78])
                                        ->setLineWidth(0.5),
                                );
                            }
                            $isNumber = $sheet['rows'][$row][$column]['number'] ?? false;
                            foreach (array_slice($cells[$row][$column] ?? [], $first, $count) as $number => $line) {
                                $offset = $line->getOffset($columnWidth - 2 * self::PADDING, $isNumber ? 'right' : 'left');
                                $draw($page, $line, $x + self::PADDING + $offset, $y - $rowPadding / 2 - $number * $lineHeight);
                            }
                            $x += $columnWidth;
                        }
                        $y -= $rowHeight;
                    }
                }
            }
        }

        $this->warnings = FontResolver::describeMissing($breaker->getMissingCharacters());
        if ($pages === []) {
            // All sheets are empty
            $newPage();
        }

        return (new LayoutRenderer($this->fonts))->render($pages, $pageSize);
    }

    /**
     * Get the width of each column and the text of each cell.
     *
     * @param array<int, array<int, array{text: string, number: bool}>> $rows
     * @param \Closure(string, float, bool=, array<float>=): TextRun $run
     * @return array{array<int, float>, array<int, array<int, TextRun>>}
     */
    private function measureColumns(array $rows, LineBreaker $breaker, \Closure $run, float $available): array
    {
        $widths = $runs = [];
        $limit = min(self::MAX_COLUMN_WIDTH, $available);

        foreach ($rows as $row => $cells) {
            foreach ($cells as $column => $cell) {
                $cellRun = $run($cell['text'], $this->defaultFontSize);
                $runs[$row][$column] = $cellRun;
                $width = $breaker->measure([$cellRun])[1] + 2 * self::PADDING + 0.01;
                // Numbers are not broken
                $widths[$column] = max($widths[$column] ?? 24.0, min($width, $cell['number'] ? $available : $limit));
            }
        }

        ksort($widths);
        $previous = 0;
        foreach (array_keys($widths) as $column) {
            if ($column - $previous - 1 <= self::MAX_EMPTY_COLUMNS) {
                for ($empty = $previous + 1; $empty < $column; $empty++) {
                    $widths[$empty] = min(50.0, $available);
                }
            }
            $previous = $column;
        }
        ksort($widths);

        return [$widths, $runs];
    }

    /**
     * Split columns into groups that fit on a page.
     *
     * @param array<int, float> $widths
     * @return list<array<int, float>>
     */
    private static function splitColumns(array $widths, float $available): array
    {
        $groups = [];
        $group = [];
        $used = 0.0;

        foreach ($widths as $column => $width) {
            if ($group !== [] && $used + $width > $available) {
                $groups[] = $group;
                $group = [];
                $used = 0.0;
            }
            $group[$column] = $width;
            $used += $width;
        }
        if ($group !== []) {
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * Get the numbers of the rows to draw, with short gaps.
     *
     * @param array<int, mixed> $rows
     * @return list<int>
     */
    private static function addGaps(array $rows): array
    {
        $numbers = [];
        $previous = 0;

        foreach (array_keys($rows) as $row) {
            if ($row - $previous - 1 <= self::MAX_EMPTY_ROWS) {
                for ($empty = $previous + 1; $empty < $row; $empty++) {
                    $numbers[] = $empty;
                }
            }
            $numbers[] = $row;
            $previous = $row;
        }

        return $numbers;
    }

    /**
     * @param array<int, float> $columns
     * @param \Closure(string, float, bool=, array<float>=): TextRun $run
     * @param \Closure(LayoutPage, TextLine, float, float): void $draw
     */
    private function drawColumnNames(
        LayoutPage $page,
        array $columns,
        float $top,
        float $lineHeight,
        LineBreaker $breaker,
        \Closure $run,
        \Closure $draw,
    ): void {
        if (!$this->showHeaders) {
            return;
        }

        $x = $this->marginLeft + 30.0;
        foreach ($columns as $column => $width) {
            $name = $run(self::getColumnName($column), $this->defaultFontSize * 0.8, false, self::GRAY);
            foreach ($breaker->break([$name], $width) as $line) {
                $draw($page, $line, $x + self::PADDING, $top - ($lineHeight - $line->getHeight()));
            }
            $x += $width;
        }
    }

    private static function getColumnName(int $number): string
    {
        $name = '';
        for (; $number > 0; $number = intdiv($number - 1, 26)) {
            $name = chr(65 + ($number - 1) % 26) . $name;
        }

        return $name;
    }
}
