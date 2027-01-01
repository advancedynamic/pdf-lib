<?php

declare(strict_types=1);

namespace PdfLib\Import\Docx;

use PdfLib\Document\PdfDocument;
use PdfLib\Font\Font;
use PdfLib\Html\ConversionException;
use PdfLib\Html\FontResolver;
use PdfLib\Html\LayoutEngine;
use PdfLib\Html\LayoutPage;
use PdfLib\Html\LayoutRenderer;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\OfficePackage;
use PdfLib\Page\PageSize;

/**
 * DOCX to PDF Converter.
 *
 * Converts Microsoft Word DOCX files to PDF format using pure PHP.
 * DOCX files are ZIP archives containing XML files following the
 * Office Open XML (OOXML) specification.
 *
 * Text, lists, tables, text boxes and JPEG and PNG pictures are converted. The
 * page size and margins are the ones set here, not those of the document.
 * Headers, footers, notes, comments, deleted text, charts and columns are left
 * out. Files that exceed OfficeLimits or contain a DOCTYPE are refused.
 */
class DocxToPdfConverter
{
    private PageSize $pageSize;
    private float $marginTop = 50;
    private float $marginRight = 50;
    private float $marginBottom = 50;
    private float $marginLeft = 50;
    private string $defaultFontFamily = 'Helvetica';
    private float $defaultFontSize = 12;

    /** @var array<int> Pages to convert (empty = all) */
    private array $pages = [];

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
     * Convert DOCX file to PDF file.
     */
    public function convert(string $docxPath, string $pdfPath): void
    {
        $pdf = $this->toPdfDocument($docxPath);
        $pdf->save($pdfPath);
    }

    /**
     * Convert DOCX file to PDF and return as binary string.
     */
    public function convertToString(string $docxPath): string
    {
        return $this->toPdfDocument($docxPath)->render();
    }

    /**
     * Convert DOCX file to PdfDocument object.
     *
     * @throws ConversionException If the file is not valid or exceeds a limit
     */
    public function toPdfDocument(string $docxPath): PdfDocument
    {
        $package = OfficePackage::open($docxPath, 'DOCX', $this->limits);
        $reader = new DocxReader($package, $this->limits);
        $elements = $reader->read();

        $engine = new LayoutEngine($this->pageSize, $this->marginTop, $this->marginRight, $this->marginBottom, $this->marginLeft);
        $engine->setDefaultFont($this->defaultFontFamily, $this->defaultFontSize)
            ->setFontResolver($this->fonts)
            ->setMaxPages($this->limits->maxPages)
            ->setImageLoader($reader->loadImage(...));

        $pages = $engine->layout($elements);
        $this->warnings = [...$package->getWarnings(), ...FontResolver::describeMissing($engine->getMissingCharacters())];

        if ($this->pages !== []) {
            $pages = array_filter($pages, fn(LayoutPage $page): bool => in_array($page->getPageNumber(), $this->pages, true));
            if ($pages === []) {
                throw new \InvalidArgumentException('The document has none of the selected pages');
            }
        }

        return (new LayoutRenderer($this->fonts))->render($pages, $this->pageSize);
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
    public function setDefaultFont(string $family, float $size = 12): self
    {
        $this->defaultFontFamily = $family;
        $this->defaultFontSize = $size;

        return $this;
    }

    /**
     * Set specific pages of the result to keep.
     *
     * @param array<int> $pages Page numbers (1-based)
     */
    public function setPages(array $pages): self
    {
        $this->pages = $pages;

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
     * Get messages about pictures and characters that are missing in the last document.
     *
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }
}
