<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

use PdfLib\Document\PdfDocument;

/**
 * PDF Merger - Combine multiple PDFs into one.
 *
 * Kept from every source: page content with its resources and annotations, form
 * fields that are on the selected pages, bookmarks and links to these pages,
 * and layers. Objects shared by several pages are written once.
 *
 * Forms: fields of the same name would share one value, so a field whose name is
 * taken by an earlier source is renamed ("name" becomes "name_2"). Scripts that
 * look up a renamed field by name have to be adapted. Values, appearances,
 * calculation order and document scripts stay. Digital signatures are removed,
 * as they are not valid for the new file; XFA data is dropped.
 *
 * Not kept: metadata, attachments, structure tree (tags), page labels, viewer
 * settings and open actions. To add pages to a document and keep these, use
 * PdfDocument::load() and PdfDocument::merge().
 *
 * Encrypted sources are refused with a WriteException.
 *
 * @example
 * ```php
 * $merger = new Merger();
 * $merger->addFile('doc1.pdf')
 *        ->addFile('doc2.pdf', pages: [1, 3, 5])
 *        ->addFile('doc3.pdf', pages: '1-10')
 *        ->save('merged.pdf');
 * ```
 */
final class Merger
{
    /** @var array<int, array{content: string, pages: array<int>|string}> */
    private array $sources = [];

    private ?string $version = null;

    /**
     * Add a PDF file to merge.
     *
     * @param string $filePath Path to PDF file
     * @param array<int>|string $pages Page numbers (1-indexed) or 'all'
     */
    public function addFile(string $filePath, array|string $pages = 'all'): self
    {
        if (!is_file($filePath)) {
            throw new \InvalidArgumentException("PDF file not found: $filePath");
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $filePath");
        }

        return $this->addContent($content, $pages);
    }

    /**
     * Add PDF content to merge.
     *
     * @param string $content Raw PDF content
     * @param array<int>|string $pages Page numbers (1-indexed) or 'all'
     */
    public function addContent(string $content, array|string $pages = 'all'): self
    {
        if (!str_starts_with($content, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF content');
        }

        $this->sources[] = [
            'content' => $content,
            'pages' => $pages,
        ];

        return $this;
    }

    /**
     * Add a PdfDocument to merge.
     *
     * @param array<int>|string $pages Page numbers (1-indexed) or 'all'
     */
    public function addDocument(PdfDocument $document, array|string $pages = 'all'): self
    {
        return $this->addContent($document->render(), $pages);
    }

    /**
     * Set output PDF version.
     *
     * By default it is 1.7 or the highest version of the sources.
     */
    public function setVersion(string $version): self
    {
        $this->version = $version;
        return $this;
    }

    /**
     * Merge all sources and return PDF content.
     */
    public function merge(): string
    {
        if (empty($this->sources)) {
            throw new \RuntimeException('No PDF sources to merge');
        }

        $merged = PdfDocument::create();
        $merged->getMetadata()->setProducer('PdfLib Merger');
        $count = 0;

        foreach ($this->sources as $source) {
            $document = PdfDocument::loadFromString($source['content']);
            $pages = PageSelection::resolve($source['pages'], $document->getPageCount());
            $count += count($pages);
            $merged->merge($document->extractPages(array_map(static fn(int $page): int => $page - 1, $pages)));
        }

        if ($count === 0) {
            throw new \InvalidArgumentException('None of the selected pages exists');
        }
        if ($this->version !== null) {
            $merged->setVersion($this->version);
        }

        return $merged->render();
    }

    /**
     * Merge and save to file.
     */
    public function save(string $outputPath): bool
    {
        $content = $this->merge();
        return file_put_contents($outputPath, $content) !== false;
    }

    /**
     * Merge and save to file (alias for save).
     */
    public function mergeToFile(string $outputPath): bool
    {
        return $this->save($outputPath);
    }

    /**
     * Get source count.
     */
    public function getSourceCount(): int
    {
        return count($this->sources);
    }

    /**
     * Clear all sources.
     */
    public function clear(): self
    {
        $this->sources = [];
        return $this;
    }
}
