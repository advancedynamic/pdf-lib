<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Archive\Attachment;
use PdfLib\Archive\AttachmentWriter;
use PdfLib\Archive\PdfAChecker;
use PdfLib\Archive\PdfAConformance;
use PdfLib\Archive\PdfAException;
use PdfLib\Archive\PdfAOutput;
use PdfLib\Exception\WriteException;
use PdfLib\Form\AcroForm;
use PdfLib\Form\CheckboxField;
use PdfLib\Form\DropdownField;
use PdfLib\Form\ListBoxField;
use PdfLib\Form\RadioButtonGroup;
use PdfLib\Form\TextField;
use PdfLib\Page\Page;
use PdfLib\Page\PageCollection;
use PdfLib\Page\PageSize;
use PdfLib\Page\PageTree;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\PdfParser;
use PdfLib\Structure\StructureElement;
use PdfLib\Structure\StructureTree;
use PdfLib\Structure\StructureWriter;
use PdfLib\Writer\PdfWriter;

/**
 * Main PDF document class - the primary interface for creating and manipulating PDFs.
 *
 * Supports both fluent API for simple use cases and explicit object API for complex scenarios.
 *
 * @example Simple fluent API:
 * ```php
 * $pdf = PdfDocument::create()
 *     ->setTitle('My Document')
 *     ->addPage(PageSize::a4())
 *     ->save('output.pdf');
 * ```
 *
 * @example Loading existing PDF:
 * ```php
 * $pdf = PdfDocument::load('input.pdf');
 * echo $pdf->getPageCount();
 * $pdf->getPage(0)->setRotation(90);
 * $pdf->save('rotated.pdf');
 * ```
 *
 * A loaded document is written as a new file, not as an update of the old one.
 * Page content, resources, inherited attributes, annotations, form fields,
 * bookmarks and layers are kept, and so are attachments, scripts, viewer
 * settings, output intents and, as long as no page is removed or repeated, the
 * structure tree. Page labels are kept as long as the order of pages is the
 * same. Text and images added to a loaded page are drawn over its content, or
 * behind it with Page::drawBehind().
 *
 * Not kept:
 * - Digital signatures. They cover the bytes of the old file, so their values are
 *   removed; the signature fields stay. Use an incremental update to change a
 *   signed file.
 * - XMP metadata, once the metadata of the document is changed, because the two
 *   would contradict each other.
 * - Article threads, XFA forms if fields or pages are added or removed, and the
 *   labels and structure of documents added with merge().
 *
 * Encrypted documents can be loaded and read, but not changed: render() returns
 * the file as it was, and throws rather than drop its protection if there are
 * changes to write. Call removeEncryption() to write them without protection.
 */
final class PdfDocument
{
    private Metadata $metadata;
    private PageCollection $pages;
    private ?PdfParser $parser = null;
    private string $version = '1.7';
    private bool $hasExplicitVersion = false;
    private ?AcroForm $acroForm = null;

    /**
     * Forms of documents that were merged into this one.
     *
     * @var list<FormSource>
     */
    private array $mergedForms = [];

    /** The file this document was loaded from. */
    private string $originalContent = '';

    /** @var list<Page> */
    private array $originalPages = [];

    private ?Metadata $originalMetadata = null;

    private ?PdfAConformance $pdfAConformance = null;

    private ?StructureTree $structure = null;

    /** @var list<Attachment> */
    private array $attachments = [];

    private bool $compress = true;
    private int $compressionLevel = 6;

    public function __construct()
    {
        $this->metadata = new Metadata();
        $this->pages = new PageCollection();
    }

    /**
     * Create a new empty document.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Load a PDF from file.
     *
     * @param string|null $password User or owner password of an encrypted file
     */
    public static function load(string $path, #[\SensitiveParameter] ?string $password = null): self
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new \RuntimeException("Could not read file: $path");
        }
        return self::loadFromString($content, $password);
    }

    /**
     * Load a PDF from string content.
     *
     * @param string|null $password User or owner password of an encrypted file. Files
     *                              with an empty user password open without one.
     *
     * @throws \PdfLib\Security\Encryption\InvalidPasswordException if the password is missing or wrong
     */
    public static function loadFromString(string $content, #[\SensitiveParameter] ?string $password = null): self
    {
        $document = new self();
        $parser = PdfParser::parseString($content, $password);
        $document->parser = $parser;
        $document->originalContent = $content;
        $document->version = self::readVersion($parser);

        $infoDict = PageTree::resolve($parser, $parser->getTrailer()?->get('Info'));
        if ($infoDict instanceof PdfDictionary) {
            $info = new PdfDictionary();
            foreach ($infoDict->getValue() as $key => $value) {
                $value = PageTree::resolve($parser, $value);
                if ($value !== null) {
                    $info->set((string) $key, $value);
                }
            }
            $document->metadata = Metadata::fromDictionary($info);
        }
        $document->originalMetadata = clone $document->metadata;

        $document->originalPages = Page::fromParser($parser);
        foreach ($document->originalPages as $page) {
            $document->pages->add($page);
        }

        return $document;
    }

    /**
     * Get the PDF version from the catalog or the file header, whichever is higher.
     */
    private static function readVersion(PdfParser $parser): string
    {
        $version = $parser->getVersion();
        $newer = PageTree::resolve($parser, $parser->getCatalog()?->get('Version'));
        if ($newer instanceof PdfName && preg_match('/^\d\.\d$/D', $newer->getValue()) === 1
            && version_compare($newer->getValue(), $version, '>')) {
            return $newer->getValue();
        }

        return $version;
    }

    // Metadata methods

    /**
     * Get document metadata.
     */
    public function getMetadata(): Metadata
    {
        return $this->metadata;
    }

    /**
     * Set document metadata.
     */
    public function setMetadata(Metadata $metadata): self
    {
        $this->metadata = $metadata;
        return $this;
    }

    /**
     * Set document title.
     */
    public function setTitle(string $title): self
    {
        $this->metadata->setTitle($title);
        return $this;
    }

    /**
     * Get document title.
     */
    public function getTitle(): ?string
    {
        return $this->metadata->getTitle();
    }

    /**
     * Set document author.
     */
    public function setAuthor(string $author): self
    {
        $this->metadata->setAuthor($author);
        return $this;
    }

    /**
     * Get document author.
     */
    public function getAuthor(): ?string
    {
        return $this->metadata->getAuthor();
    }

    /**
     * Set document subject.
     */
    public function setSubject(string $subject): self
    {
        $this->metadata->setSubject($subject);
        return $this;
    }

    /**
     * Set document keywords.
     */
    public function setKeywords(string $keywords): self
    {
        $this->metadata->setKeywords($keywords);
        return $this;
    }

    /**
     * Set document creator.
     */
    public function setCreator(string $creator): self
    {
        $this->metadata->setCreator($creator);
        return $this;
    }

    // Page methods

    /**
     * Get all pages.
     */
    public function getPages(): PageCollection
    {
        return $this->pages;
    }

    /**
     * Get page count.
     */
    public function getPageCount(): int
    {
        return count($this->pages);
    }

    /**
     * Get a specific page (0-indexed).
     */
    public function getPage(int $index): ?Page
    {
        return $this->pages->get($index);
    }

    /**
     * Add a new page.
     */
    public function addPage(?PageSize $size = null): self
    {
        $page = new Page($size ?? PageSize::a4());
        $this->pages->add($page);
        return $this;
    }

    /**
     * Add an existing page object.
     */
    public function addPageObject(Page $page): self
    {
        $this->pages->add($page);
        return $this;
    }

    /**
     * Insert a page at a specific position.
     */
    public function insertPage(int $index, ?PageSize $size = null): self
    {
        $page = new Page($size ?? PageSize::a4());
        $this->pages->insertAt($index, $page);
        return $this;
    }

    /**
     * Remove a page at a specific position.
     */
    public function removePage(int $index): self
    {
        $this->pages->removeAt($index);
        return $this;
    }

    /**
     * Move a page from one position to another.
     */
    public function movePage(int $from, int $to): self
    {
        $this->pages->move($from, $to);
        return $this;
    }

    // Form methods

    /**
     * Get the form for new fields, creating it if it doesn't exist.
     *
     * The fields of a loaded file are not part of it. They are kept as they are;
     * use PdfLib\Form\FormFiller to change them.
     */
    public function getAcroForm(): AcroForm
    {
        if ($this->acroForm === null) {
            $this->acroForm = AcroForm::create();
        }
        return $this->acroForm;
    }

    /**
     * Set the AcroForm.
     */
    public function setAcroForm(AcroForm $acroForm): self
    {
        $this->acroForm = $acroForm;
        return $this;
    }

    /**
     * Check if document has form fields, either new ones or in the loaded file.
     */
    public function hasForm(): bool
    {
        if (($this->acroForm !== null && !$this->acroForm->isEmpty()) || $this->mergedForms !== []) {
            return true;
        }
        if ($this->parser === null) {
            return false;
        }

        $form = PageTree::resolve($this->parser, $this->parser->getCatalog()?->get('AcroForm'));
        $fields = $form instanceof PdfDictionary ? PageTree::resolve($this->parser, $form->get('Fields')) : null;

        return $fields instanceof PdfArray && !$fields->isEmpty();
    }

    /**
     * Add a text field to the document.
     *
     * @param string $name Field name
     * @param int $page Page number (1-indexed)
     */
    public function addTextField(string $name, int $page = 1): TextField
    {
        $field = $this->getAcroForm()->createTextField($name);
        $field->setPage($page);
        return $field;
    }

    /**
     * Add a checkbox to the document.
     *
     * @param string $name Field name
     * @param int $page Page number (1-indexed)
     */
    public function addCheckbox(string $name, int $page = 1): CheckboxField
    {
        $field = $this->getAcroForm()->createCheckbox($name);
        $field->setPage($page);
        return $field;
    }

    /**
     * Add a dropdown (combo box) to the document.
     *
     * @param string $name Field name
     * @param int $page Page number (1-indexed)
     */
    public function addDropdown(string $name, int $page = 1): DropdownField
    {
        $field = $this->getAcroForm()->createDropdown($name);
        $field->setPage($page);
        return $field;
    }

    /**
     * Add a list box to the document.
     *
     * @param string $name Field name
     * @param int $page Page number (1-indexed)
     */
    public function addListBox(string $name, int $page = 1): ListBoxField
    {
        $field = $this->getAcroForm()->createListBox($name);
        $field->setPage($page);
        return $field;
    }

    /**
     * Add a radio button group to the document.
     *
     * @param string $name Group name
     * @param int $page Page number (1-indexed)
     */
    public function addRadioGroup(string $name, int $page = 1): RadioButtonGroup
    {
        $group = $this->getAcroForm()->createRadioGroup($name);
        $group->setPage($page);
        return $group;
    }

    // Version methods

    /**
     * Get PDF version.
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * Set PDF version.
     */
    public function setVersion(string $version): self
    {
        $this->version = $version;
        $this->hasExplicitVersion = true;
        return $this;
    }

    // Options methods

    /**
     * Enable or disable compression.
     */
    public function setCompression(bool $enabled): self
    {
        $this->compress = $enabled;
        return $this;
    }

    /**
     * Set compression level (0-9).
     */
    public function setCompressionLevel(int $level): self
    {
        $this->compressionLevel = max(0, min(9, $level));
        return $this;
    }

    // Archiving and accessibility methods

    /**
     * Write the document as PDF/A, or as an ordinary PDF if null is given.
     *
     * The output gets XMP metadata with the same values as the document metadata,
     * and an sRGB output intent. Anything that PDF/A does not allow makes render()
     * throw, most notably fonts that are not embedded: use FontFactory::fromFile()
     * instead of the standard fonts. Form fields, CMYK colors and pages from
     * existing files are not supported in this mode.
     */
    public function setPdfA(?PdfAConformance $conformance): self
    {
        $this->pdfAConformance = $conformance;
        return $this;
    }

    public function getPdfA(): ?PdfAConformance
    {
        return $this->pdfAConformance;
    }

    /**
     * Attach a file to the document.
     *
     * In PDF/A this needs PdfAConformance::PdfA3b.
     */
    public function attachFile(Attachment $attachment): self
    {
        foreach ($this->attachments as $existing) {
            if ($existing->getName() === $attachment->getName()) {
                throw new \InvalidArgumentException("There is an attachment named {$attachment->getName()} already");
            }
        }
        $this->attachments[] = $attachment;
        return $this;
    }

    /**
     * Get the attachments added with attachFile().
     *
     * @return list<Attachment>
     */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    /**
     * Make the document a tagged PDF, which assistive technology can read.
     *
     * Draw content through the returned element to give it a place in the
     * structure. Everything else that is drawn with the methods of Page is marked
     * as decoration. Only documents created with this library can be tagged.
     *
     * @param string $language Main language of the text, such as "id" or "en-GB"
     * @return StructureElement The element that contains all others
     */
    public function enableTagging(string $language): StructureElement
    {
        $this->structure = $this->structure?->setLanguage($language) ?? new StructureTree($language);
        return $this->structure->getRoot();
    }

    /**
     * Get the structure of a tagged document, or null if it is not tagged.
     */
    public function getStructure(): ?StructureTree
    {
        return $this->structure;
    }

    // Output methods

    /**
     * Save the document to a file.
     */
    public function save(string $path): self
    {
        $content = $this->render();
        $result = file_put_contents($path, $content);
        if ($result === false) {
            throw new \RuntimeException("Could not write to file: $path");
        }
        return $this;
    }

    /**
     * Save the document to a local file without holding the whole output in memory.
     *
     * The result is the same as that of save(). An existing file is replaced once
     * the new one is complete, so an error leaves it as it was.
     *
     * @throws WriteException if the file cannot be written
     */
    public function saveStreaming(string $path): self
    {
        $writer = $this->createWriter();
        if ($writer !== null) {
            $writer->streamToFile($path);
            return $this;
        }

        PdfWriter::replaceFile($path, fn($handle) => PdfWriter::writeBytes($handle, $this->originalContent));

        return $this;
    }

    /**
     * Write the document to an open stream, object by object.
     *
     * The stream gets what render() returns, but the output is never held in
     * memory as a whole. The stream does not have to be seekable, so this also
     * works with "php://output" or a socket. It is left open.
     *
     * @param resource $handle Writable stream, for example from fopen()
     * @return int Number of bytes written
     *
     * @throws WriteException if the stream does not accept the data; part of it may
     *                        have been written
     */
    public function writeToStream($handle): int
    {
        $writer = $this->createWriter();
        if ($writer !== null) {
            return $writer->writeToStream($handle);
        }
        PdfWriter::writeBytes($handle, $this->originalContent);

        return strlen($this->originalContent);
    }

    /**
     * Render the document to a string.
     *
     * @throws \PdfLib\Exception\WriteException if pages of an encrypted file are used
     * @throws \PdfLib\Exception\FormException if a new form field has the name of one
     *                                         in the loaded file
     */
    public function render(): string
    {
        return $this->createWriter()?->write() ?? $this->originalContent;
    }

    /**
     * Put the whole document into a writer.
     *
     * @return PdfWriter|null Null if the original file has to be used, because it is
     *                        encrypted and was not changed
     */
    private function createWriter(): ?PdfWriter
    {
        if ($this->isEncrypted() && !$this->isModified()) {
            return null;
        }
        if ($this->pdfAConformance !== null && $this->parser !== null) {
            throw new PdfAException(
                'Only documents created with this library can be written as PDF/A; existing files are not converted',
            );
        }
        if ($this->pdfAConformance?->allowsAttachments() === false && $this->attachments !== []) {
            throw new PdfAException('PDF/A-2 cannot have attachments; use PdfAConformance::PdfA3b');
        }
        if ($this->structure !== null && $this->parser !== null) {
            throw new WriteException('Only documents created with this library can be tagged');
        }

        $extensions = [];
        if ($this->structure !== null) {
            $extensions[] = new StructureWriter($this->structure, ($this->metadata->getTitle() ?? '') !== '');
        }
        if ($this->attachments !== []) {
            $extensions[] = new AttachmentWriter($this->attachments);
        }
        if ($this->pdfAConformance !== null) {
            $extensions[] = new PdfAOutput($this->pdfAConformance, $this->metadata);
        }

        $writer = new PdfWriter();
        $writer->setVersion($this->version);
        $writer->setCompression($this->compress);
        $writer->setCompressionLevel($this->compressionLevel);

        $forms = $this->mergedForms;
        if ($this->acroForm !== null && !$this->acroForm->isEmpty()) {
            array_unshift($forms, new FormSource($this->acroForm));
        }

        $assembler = new DocumentAssembler(
            $writer,
            array_values($this->pages->all()),
            $this->parser,
            $forms,
            $this->compress,
            $this->metadata == $this->originalMetadata,
            $extensions,
            $this->structure !== null,
        );
        $assembler->assemble();

        $writer->setInfo($this->metadata->toDictionary());
        if ($this->pdfAConformance !== null) {
            (new PdfAChecker($writer))->check();
        }

        return $writer;
    }

    /**
     * Check if a loaded document differs from its file.
     */
    private function isModified(): bool
    {
        if ($this->pages->all() !== $this->originalPages || $this->metadata != $this->originalMetadata
            || $this->hasExplicitVersion || $this->mergedForms !== [] || $this->attachments !== []
            || $this->pdfAConformance !== null || $this->structure !== null
            || ($this->acroForm !== null && !$this->acroForm->isEmpty())) {
            return true;
        }

        foreach ($this->originalPages as $page) {
            if ($page->isModified()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Output the document directly to browser with appropriate headers.
     *
     * @param string $filename Suggested file name; anything unsafe in it is removed
     */
    public function output(string $filename = 'document.pdf', bool $download = false): void
    {
        $content = $this->render();

        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($content));

        header('Content-Disposition: ' . ContentDisposition::create($filename, $download));

        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');

        echo $content;
    }

    // Utility methods

    /**
     * Clone the document.
     */
    public function clone(): self
    {
        return clone $this;
    }

    /**
     * Check if document was loaded from an existing PDF.
     */
    public function isLoaded(): bool
    {
        return $this->parser !== null;
    }

    /**
     * Get the underlying parser (if document was loaded).
     */
    public function getParser(): ?PdfParser
    {
        return $this->parser;
    }

    /**
     * Check if document is encrypted.
     */
    public function isEncrypted(): bool
    {
        return $this->parser !== null && $this->parser->isEncrypted() && !$this->parser->isProtectionRemoved();
    }

    /**
     * Write an encrypted document without its protection from now on.
     *
     * Needed before it can be changed or its pages be used elsewhere. The password
     * was given when it was loaded. Use Encryptor to protect the result again.
     */
    public function removeEncryption(): self
    {
        $this->parser?->removeProtection();

        return $this;
    }

    /**
     * Merge another document into this one.
     *
     * The pages are added at the end, with their form fields, bookmarks and
     * layers. A field whose name is taken already gets a new name, such as
     * "name_2", since fields of the same name would share their value.
     * Attachments and metadata of the other document are not taken over. Its
     * structure is, if both documents are tagged with enableTagging().
     */
    public function merge(self $other): self
    {
        if ($other->structure !== null) {
            $this->structure?->append($other->structure);
        }
        $this->addForms($other, array_values($other->pages->all()));
        $this->pages->append($other->pages);
        $this->raiseVersion($other);

        return $this;
    }

    /**
     * Extract specific pages into a new document.
     *
     * Form fields, bookmarks and layers that belong to these pages are included.
     * Metadata, attachments and other document-level entries are not, except for
     * the structure of a document that is tagged with enableTagging().
     *
     * @param array<int, int> $pageNumbers 0-indexed page numbers
     */
    public function extractPages(array $pageNumbers): self
    {
        $document = new self();
        $document->version = $this->version;
        $document->hasExplicitVersion = $this->hasExplicitVersion;
        $document->compress = $this->compress;
        $document->compressionLevel = $this->compressionLevel;
        // The elements are shared. Those on other pages are left out when the tree is written.
        $document->structure = $this->structure === null ? null : clone $this->structure;

        foreach ($this->pages->extract($pageNumbers)->all() as $page) {
            $document->pages->add($page);
        }
        $document->addForms($this, array_values($document->pages->all()));

        return $document;
    }

    /**
     * Split document into chunks.
     *
     * @param int $pagesPerChunk Number of pages per chunk
     * @return array<int, self>
     */
    public function split(int $pagesPerChunk): array
    {
        if ($pagesPerChunk < 1) {
            throw new \InvalidArgumentException('Pages per chunk must be at least 1');
        }

        $chunks = [];
        foreach (array_chunk(array_keys($this->pages->all()), $pagesPerChunk) as $pageNumbers) {
            $chunks[] = $this->extractPages($pageNumbers);
        }

        return $chunks;
    }

    /**
     * Take over the new form fields of another document that are on some pages.
     *
     * @param list<Page> $pages
     */
    private function addForms(self $other, array $pages): void
    {
        $forms = $other->mergedForms;
        if ($other->acroForm !== null && !$other->acroForm->isEmpty()) {
            // Field page numbers refer to the other document, so its pages are remembered.
            array_unshift($forms, new FormSource($other->acroForm, array_values($other->pages->all())));
        }

        foreach ($forms as $form) {
            foreach ($form->pages ?? [] as $page) {
                if (in_array($page, $pages, true)) {
                    $this->mergedForms[] = $form;
                    break;
                }
            }
        }
    }

    private function raiseVersion(self $other): void
    {
        if (!$this->hasExplicitVersion && version_compare($other->version, $this->version, '>')) {
            $this->version = $other->version;
        }
    }
}
