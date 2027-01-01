<?php

declare(strict_types=1);

namespace PdfLib\Export\Xlsx;

use PdfLib\Exception\ParseException;
use PdfLib\Export\PageSelection;
use PdfLib\Extraction\PositionedText;
use PdfLib\Extraction\TableDetector;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Extraction\TextLine;
use PdfLib\Extraction\TextTable;

/**
 * PDF to XLSX Converter.
 *
 * Extracts tabular data from PDF documents and creates XLSX files. Rows and
 * columns are found from the positions of the text.
 *
 * Plain numbers become numbers. All other text stays text, also if it starts
 * with "=", so a document cannot place formulas in the workbook.
 *
 * @example
 * ```php
 * // Simple conversion - extract all tables
 * $converter = new PdfToXlsxConverter();
 * $converter->convert('document.pdf', 'output.xlsx');
 *
 * // With options
 * $converter = PdfToXlsxConverter::create()
 *     ->setSheetPerPage(true)
 *     ->detectTables(true);
 *
 * $converter->convert('document.pdf', 'output.xlsx');
 *
 * // Get XLSX content as binary
 * $content = $converter->convertToString('document.pdf');
 * ```
 */
class PdfToXlsxConverter
{
    private bool $sheetPerPage = false;
    private bool $detectTables = true;

    /** @var array<int>|null */
    private ?array $pageRange = null;
    private ?string $password = null;
    private ?float $columnTolerance = null;  // Points, null to use the font size
    private ?float $rowTolerance = null;     // Points, null to use a part of the font size

    /**
     * Create a new converter instance.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Create one sheet per PDF page.
     */
    public function setSheetPerPage(bool $sheetPerPage = true): self
    {
        $this->sheetPerPage = $sheetPerPage;

        return $this;
    }

    /**
     * Put the cells of tables into columns. Otherwise every line is one cell.
     */
    public function detectTables(bool $detect = true): self
    {
        $this->detectTables = $detect;

        return $this;
    }

    /**
     * Set pages to convert.
     *
     * @param array<int>|null $pages Array of page numbers (1-based) or null for all
     */
    public function setPages(?array $pages): self
    {
        $this->pageRange = $pages;

        return $this;
    }

    /**
     * Set column detection tolerance in points.
     *
     * Texts in a row that are closer to each other belong to the same cell. By
     * default this is the font size.
     */
    public function setColumnTolerance(float $tolerance): self
    {
        $this->columnTolerance = $tolerance;

        return $this;
    }

    /**
     * Set row detection tolerance in points.
     *
     * Texts whose height differs by no more than this are in the same row. By
     * default this is a part of the font size.
     */
    public function setRowTolerance(float $tolerance): self
    {
        $this->rowTolerance = $tolerance;

        return $this;
    }

    /**
     * Set the user or owner password for encrypted documents.
     */
    public function setPassword(#[\SensitiveParameter] ?string $password): self
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Convert PDF file to XLSX file.
     *
     * @throws \InvalidArgumentException If the PDF file does not exist
     * @throws ParseException If the document is damaged, or encrypted with another password
     * @throws \RuntimeException If the XLSX file cannot be written
     */
    public function convert(string $pdfPath, string $xlsxPath): void
    {
        if (!file_exists($pdfPath)) {
            throw new \InvalidArgumentException("PDF file not found: $pdfPath");
        }

        $writer = $this->createXlsxWriter(TextExtractor::fromFile($pdfPath, $this->password));
        $writer->save($xlsxPath);
    }

    /**
     * Convert PDF file to XLSX binary string.
     */
    public function convertToString(string $pdfPath): string
    {
        if (!file_exists($pdfPath)) {
            throw new \InvalidArgumentException("PDF file not found: $pdfPath");
        }

        $writer = $this->createXlsxWriter(TextExtractor::fromFile($pdfPath, $this->password));

        return $writer->getContent();
    }

    /**
     * Convert PDF content to XLSX binary string.
     */
    public function convertContent(string $pdfContent): string
    {
        return $this->createXlsxWriter(TextExtractor::fromString($pdfContent, $this->password))->getContent();
    }

    /**
     * Create XLSX writer with content from PDF.
     */
    private function createXlsxWriter(TextExtractor $extractor): XlsxWriter
    {
        $writer = new XlsxWriter();
        $sheet = $this->sheetPerPage ? null : $writer->addSheet('Sheet1');
        $nextRow = 1;
        $done = [];

        foreach (PageSelection::indexes($extractor, $this->pageRange) as $page) {
            $number = $page + 1;
            if ($this->sheetPerPage) {
                // A page can be selected twice, but sheet names are unique.
                if (!isset($done[$page])) {
                    $done[$page] = true;
                    $this->addPage($extractor, $page, $writer->addSheet("Page {$number}"), 1);
                }
                continue;
            }

            if ($sheet !== null) {
                // Add page header if not first page
                if ($nextRow > 1) {
                    $nextRow++; // Empty row
                    $sheet->setText($nextRow++, 1, "--- Page {$number} ---", XlsxSheet::STYLE_BOLD);
                }
                $nextRow = $this->addPage($extractor, $page, $sheet, $nextRow);
            }
        }

        return $writer;
    }

    /**
     * Add the text of a page to a sheet.
     *
     * @return int Next available row number
     */
    private function addPage(TextExtractor $extractor, int $page, XlsxSheet $sheet, int $row): int
    {
        if (!$this->detectTables) {
            foreach ($extractor->extractLines($page, $this->rowTolerance) as $line) {
                $sheet->setText($row++, 1, $line->getText());
            }

            return $row;
        }

        foreach ($extractor->extractBlocks($page, $this->columnTolerance, $this->rowTolerance) as $block) {
            $row = $block instanceof TextTable
                ? $this->addTable($block, $sheet, $row)
                : $this->addLine($block, $sheet, $row);
        }
        $sheet->autoSizeColumns();

        return $row;
    }

    private function addTable(TextTable $table, XlsxSheet $sheet, int $row): int
    {
        for ($i = 0; $i < $table->getRowCount(); $i++) {
            for ($column = 0; $column < $table->getColumnCount(); $column++) {
                $this->setCell($sheet, $row, $column + 1, $table->getCell($i, $column));
            }
            $row++;
        }

        return $row;
    }

    private function addLine(TextLine $line, XlsxSheet $sheet, int $row): int
    {
        foreach (TableDetector::splitCells($line, $this->columnTolerance) as $column => $cell) {
            $this->setCell($sheet, $row, $column + 1, $cell);
        }

        return $row + 1;
    }

    /**
     * Write a cell. This is the only place where text becomes a number, and
     * nothing becomes a formula.
     *
     * @param list<PositionedText> $runs
     */
    private function setCell(XlsxSheet $sheet, int $row, int $column, array $runs): void
    {
        $text = trim(TextLine::join($runs));
        if ($text === '') {
            return;
        }

        if (XlsxSheet::isPlainNumber($text)) {
            $sheet->setCell($row, $column, $text);

            return;
        }

        // Amounts such as "10.50" keep their last digit through the number format.
        if (preg_match('/^-?(0|[1-9]\d{0,12})\.\d\d$/D', $text) === 1 && $text !== '-0.00') {
            $sheet->setCell($row, $column, (float) $text, XlsxSheet::STYLE_TWO_DECIMALS);

            return;
        }

        $bold = !in_array(false, array_map(static fn(PositionedText $run): bool => $run->bold, $runs), true);
        $formulaLike = preg_match('/^[=+\-@]/', $text) === 1;
        $sheet->setText($row, $column, $text, $bold && !$formulaLike ? XlsxSheet::STYLE_BOLD : 0);
    }
}
