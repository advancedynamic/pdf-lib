<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

use PdfLib\Document\PdfDocument;
use PdfLib\Page\Page;

/**
 * Loading of the document that a manipulation class works on.
 *
 * @internal
 */
trait LoadsDocument
{
    private string $content = '';
    private ?PdfDocument $document = null;

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null) {
            $this->loadFile($filePath);
        }
    }

    /**
     * Load PDF from file.
     */
    public function loadFile(string $filePath): self
    {
        if (!is_file($filePath)) {
            throw new \InvalidArgumentException("PDF file not found: $filePath");
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $filePath");
        }

        return $this->loadContent($content);
    }

    /**
     * Load PDF from string content.
     *
     * An encrypted document can be inspected, but the operation itself throws a
     * WriteException, because the encryption is never dropped silently. Files
     * that need a password to be opened are refused here already.
     */
    public function loadContent(string $content): self
    {
        if (!str_starts_with($content, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF content');
        }

        $this->document = PdfDocument::loadFromString($content);
        $this->content = $content;
        $this->reset();

        return $this;
    }

    /**
     * Get total page count.
     */
    public function getPageCount(): int
    {
        return $this->getDocument()->getPageCount();
    }

    /**
     * Forget the changes that were requested for the previous document.
     */
    private function reset(): void {}

    /**
     * Get the loaded document. It is never changed.
     */
    private function getDocument(): PdfDocument
    {
        return $this->document
            ?? throw new \RuntimeException('No PDF loaded. Call loadFile() or loadContent() first.');
    }

    /**
     * Get another instance of the loaded document that can be changed.
     */
    private function openDocument(): PdfDocument
    {
        $this->getDocument();

        return PdfDocument::loadFromString($this->content);
    }

    /**
     * @param int $pageNum 1-indexed page number
     */
    private function getPage(int $pageNum): Page
    {
        return $this->getDocument()->getPage($pageNum - 1)
            ?? throw new \InvalidArgumentException("Invalid page number: $pageNum");
    }
}
