<?php

declare(strict_types=1);

namespace PdfLib\Export\Docx;

use PdfLib\Exception\ParseException;
use PdfLib\Export\PageSelection;
use PdfLib\Extraction\PositionedText;
use PdfLib\Extraction\TableDetector;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Extraction\TextLine;
use PdfLib\Extraction\TextTable;

/**
 * PDF to DOCX Converter.
 *
 * Extracts text content from PDF documents and creates DOCX files. Wrapped lines
 * are joined to paragraphs, and text in common columns becomes a table. Images
 * and drawings are not converted.
 *
 * @example
 * ```php
 * // Simple conversion
 * $converter = new PdfToDocxConverter();
 * $converter->convert('document.pdf', 'output.docx');
 *
 * // With options
 * $converter = PdfToDocxConverter::create()
 *     ->setPageSize('A4')
 *     ->setFont('Times New Roman', 12)
 *     ->preserveLayout(true);
 *
 * $converter->convert('document.pdf', 'output.docx');
 *
 * // Get DOCX content as binary
 * $content = $converter->convertToString('document.pdf');
 * ```
 */
class PdfToDocxConverter
{
    private string $pageSize = 'A4';
    private string $fontName = 'Arial';
    private int $fontSize = 12;
    private bool $preserveLayout = false;

    /** @var array<int>|null */
    private ?array $pageRange = null;
    private ?string $password = null;

    /**
     * Create a new converter instance.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Set page size.
     *
     * @param string $size "A4" or "Letter"
     */
    public function setPageSize(string $size): self
    {
        $this->pageSize = match (strtoupper($size)) {
            'A4' => 'A4',
            'LETTER' => 'Letter',
            default => throw new \InvalidArgumentException("Unsupported page size: $size"),
        };

        return $this;
    }

    /**
     * Set default font.
     */
    public function setFont(string $name, int $size = 12): self
    {
        $this->fontName = $name;
        $this->fontSize = $size;

        return $this;
    }

    /**
     * Keep the line breaks, indentation and gaps of the PDF instead of joining
     * lines to paragraphs (experimental).
     */
    public function preserveLayout(bool $preserve = true): self
    {
        $this->preserveLayout = $preserve;

        return $this;
    }

    /**
     * Extract images from PDF. This is not supported.
     *
     * @throws ParseException If extraction is switched on
     */
    public function extractImages(bool $extract = true): self
    {
        if ($extract) {
            throw ParseException::unsupportedFeature('Image extraction for DOCX');
        }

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
     * Set the user or owner password for encrypted documents.
     */
    public function setPassword(#[\SensitiveParameter] ?string $password): self
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Convert PDF file to DOCX file.
     *
     * @throws \InvalidArgumentException If the PDF file does not exist
     * @throws ParseException If the document is damaged, or encrypted with another password
     * @throws \RuntimeException If the DOCX file cannot be written
     */
    public function convert(string $pdfPath, string $docxPath): void
    {
        if (!file_exists($pdfPath)) {
            throw new \InvalidArgumentException("PDF file not found: $pdfPath");
        }

        $writer = $this->createDocxWriter(TextExtractor::fromFile($pdfPath, $this->password));
        $writer->save($docxPath);
    }

    /**
     * Convert PDF file to DOCX binary string.
     */
    public function convertToString(string $pdfPath): string
    {
        if (!file_exists($pdfPath)) {
            throw new \InvalidArgumentException("PDF file not found: $pdfPath");
        }

        $writer = $this->createDocxWriter(TextExtractor::fromFile($pdfPath, $this->password));

        return $writer->getContent();
    }

    /**
     * Convert PDF content to DOCX binary string.
     */
    public function convertContent(string $pdfContent): string
    {
        return $this->createDocxWriter(TextExtractor::fromString($pdfContent, $this->password))->getContent();
    }

    /**
     * Create DOCX writer with content from PDF.
     */
    private function createDocxWriter(TextExtractor $extractor): DocxWriter
    {
        $writer = new DocxWriter();
        if ($this->pageSize === 'A4') {
            $writer->setPageSizeA4();
        } else {
            $writer->setPageSizeLetter();
        }
        $writer->setDefaultFont($this->fontName, $this->fontSize);

        $first = true;
        foreach (PageSelection::indexes($extractor, $this->pageRange) as $page) {
            if (!$first) {
                $writer->addPageBreak();
            }
            $first = false;
            $this->addPage($extractor->extractBlocks($page), $writer);
        }

        return $writer;
    }

    /**
     * @param list<TextLine|TextTable> $blocks
     */
    private function addPage(array $blocks, DocxWriter $writer): void
    {
        $margin = INF;
        foreach ($blocks as $block) {
            if ($block instanceof TextLine) {
                $margin = min($margin, $block->x);
            }
        }

        $group = [];
        foreach ($blocks as $block) {
            if ($block instanceof TextLine && !$this->preserveLayout
                && ($group === [] || self::isContinued($group[count($group) - 1], $group[0], $block))) {
                $group[] = $block;
                continue;
            }

            $this->addGroup($group, $writer);
            $group = [];
            if ($block instanceof TextTable) {
                $writer->addTable($this->createTable($block));
            } elseif ($this->preserveLayout) {
                $writer->addParagraph($this->createLayoutParagraph($block, $margin));
            } else {
                $group = [$block];
            }
        }
        $this->addGroup($group, $writer);
    }

    /**
     * Check if a line follows another one in the same column and size.
     */
    private static function isContinued(TextLine $previous, TextLine $first, TextLine $line): bool
    {
        $size = $previous->fontSize;
        $distance = $previous->y - $line->y;
        // The first line of a paragraph may be indented.
        $indent = $previous === $first ? 4.0 : 0.5;

        return $line->block === $previous->block
            && $line->angle === 0.0 && $previous->angle === 0.0
            && abs($line->fontSize - $size) < 0.05 * $size
            && $distance > 0 && $distance <= 1.7 * $size
            && $previous->x - $line->x <= $indent * $size
            && $previous->x - $line->x >= -0.5 * $size;
    }

    /**
     * Turn lines of the same column into paragraphs.
     *
     * Two lines belong together if the first word of the second would not have
     * fitted on the first.
     *
     * @param list<TextLine> $lines
     */
    private function addGroup(array $lines, DocxWriter $writer): void
    {
        if ($lines === []) {
            return;
        }

        $right = max(array_map(static fn(TextLine $line): float => $line->x + $line->width, $lines));
        $isText = self::isRunningText($lines, $right);

        $paragraph = null;
        $previous = null;
        foreach ($lines as $line) {
            $join = $paragraph !== null && $previous !== null && $isText
                && self::isFull($previous, $line, $right)
                && preg_match('/^(?:[•◦▪‣●○*–-]|\d{1,3}[.)])\s/u', $line->getText()) !== 1;

            if (!$join) {
                // Lines that were close to each other stay close.
                $paragraph?->setSpacingAfter(0);
                $paragraph = new DocxParagraph();
                $writer->addParagraph($paragraph);
            }
            $this->addRuns($paragraph, $line->runs, $join ? self::separator($previous) : '');
            $previous = $line;
        }
    }

    /**
     * Check if lines are running text and not, for example, an address or a list.
     *
     * @param non-empty-list<TextLine> $lines
     */
    private static function isRunningText(array $lines, float $right): bool
    {
        $width = ($right - $lines[count($lines) - 1]->x) / max($lines[0]->fontSize, 0.001);
        if ($width > 18) {
            return true;
        }
        if ($width <= 12 || count($lines) < 4) {
            return false;
        }

        // In a narrow column nearly all lines have to reach the right margin.
        $full = 0;
        for ($i = 1; $i < count($lines); $i++) {
            $full += self::isFull($lines[$i - 1], $lines[$i], $right) ? 1 : 0;
        }

        return $full >= 0.75 * (count($lines) - 1);
    }

    /**
     * Check if the first word of the next line would not have fitted on a line.
     */
    private static function isFull(TextLine $line, TextLine $next, float $right): bool
    {
        return $line->x + $line->width + self::firstWordWidth($next) + 0.25 * $line->fontSize > $right;
    }

    private static function firstWordWidth(TextLine $line): float
    {
        $run = $line->runs[0];
        $length = mb_strlen($run->text, 'UTF-8');

        return $length === 0 ? 0.0 : $run->width * mb_strlen(explode(' ', $run->text, 2)[0], 'UTF-8') / $length;
    }

    /**
     * Get the text between two joined lines: none after a hyphen.
     */
    private static function separator(?TextLine $line): string
    {
        return $line !== null && preg_match('/\pL-$/u', $line->getText()) === 1 ? '' : ' ';
    }

    /**
     * Keep the indentation and the wide gaps of a line.
     */
    private function createLayoutParagraph(TextLine $line, float $margin): DocxParagraph
    {
        $paragraph = new DocxParagraph();
        $paragraph->setSpacingAfter(0);
        $indent = $line->angle === 0.0 ? min(max(0.0, $line->x - $margin), 1000.0) : 0.0;
        if ($indent > 1) {
            $paragraph->setIndentLeft($indent);
        }

        foreach (TableDetector::splitCells($line) as $i => $cell) {
            if ($i > 0) {
                $paragraph->addTabStop(min(max(0.0, $cell[0]->x - $margin), 1000.0));
            }
            $this->addRuns($paragraph, $cell, $i > 0 ? "\t" : '');
        }

        return $paragraph;
    }

    private function createTable(TextTable $table): DocxTable
    {
        $result = new DocxTable();
        for ($row = 0; $row < $table->getRowCount(); $row++) {
            $cells = [];
            for ($column = 0; $column < $table->getColumnCount(); $column++) {
                $paragraph = new DocxParagraph();
                $paragraph->setSpacingAfter(0);
                $this->addRuns($paragraph, $table->getCell($row, $column), '');
                $cells[] = $paragraph;
            }
            $result->addRow($cells);
        }

        return $result;
    }

    /**
     * @param list<PositionedText> $runs
     * @param string $prefix Text before the first run
     */
    private function addRuns(DocxParagraph $paragraph, array $runs, string $prefix): void
    {
        foreach ($runs as $i => $text) {
            $separator = $i === 0 ? $prefix : ($text->spaceBefore ? ' ' : '');
            $run = new DocxRun($separator . $text->text);
            $run->setBold($text->bold);
            $run->setItalic($text->italic);
            // The format allows 1 to 1638 points, in steps of half a point.
            $run->setFontSizeHalfPoints((int) max(2, min(3276, round($text->fontSize * 2))));
            $paragraph->addRunObject($run);
        }
    }
}
