<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Archive\XmpMetadata;
use PdfLib\Content\Image\Image;
use PdfLib\Exception\ParseException;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Font\Font;
use PdfLib\Form\FormWriter;
use PdfLib\Page\ContentScanner;
use PdfLib\Page\Page;
use PdfLib\Page\PageLayer;
use PdfLib\Page\PageTree;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\StreamParser;
use PdfLib\Writer\ObjectCopier;
use PdfLib\Writer\ObjectWriter;
use PdfLib\Writer\PdfWriter;

/**
 * Puts pages from any number of documents, and new pages, into a PdfWriter.
 *
 * Pages keep their content, resources and annotations. From all documents the
 * form fields, bookmarks and layers that belong to the pages are combined. All
 * other document-level entries come from the primary document only, which is the
 * one that the caller opened for editing; see PRIMARY_ENTRIES.
 *
 * @internal
 */
final class DocumentAssembler
{
    /**
     * Catalog entries taken over from the primary document.
     */
    private const PRIMARY_ENTRIES = [
        'Extensions', 'Names', 'Dests', 'ViewerPreferences', 'PageLayout', 'PageMode', 'OpenAction', 'AA',
        'URI', 'Lang', 'OutputIntents', 'Collection', 'Requirements', 'AF',
    ];

    /**
     * Largest amount of encoded page content that is checked for balanced q and Q.
     */
    private const MAX_CHECKED_CONTENT = 16 * 1024 * 1024;

    private PdfReference $pageTree;

    /**
     * References to the new pages, in the order of the pages.
     *
     * @var array<int, PdfReference>
     */
    private array $references = [];

    /** @var list<DocumentSource> */
    private array $sources = [];

    /** @var array<int, PdfReference> Fonts by object id */
    private array $fonts = [];

    /** @var array<string, PdfReference> Fonts by their serialized dictionary */
    private array $standardFonts = [];

    /** @var array<int, PdfReference> Images by object id */
    private array $images = [];

    /** @var array<string, PdfReference> */
    private array $graphicsStates = [];

    /** @var array<string, PdfReference> Streams with nothing but q or Q, by content */
    private array $brackets = [];

    /**
     * @param list<Page> $pages
     * @param PdfParser|null $primary Document whose document-level entries are kept
     * @param list<FormSource> $forms
     * @param list<DocumentExtension> $extensions
     * @param bool $isTagged Whether content without a tag has to be marked as decoration
     */
    public function __construct(
        private readonly PdfWriter $writer,
        private readonly array $pages,
        private readonly ?PdfParser $primary,
        private readonly array $forms,
        private readonly bool $compress,
        private readonly bool $keepMetadata,
        private readonly array $extensions = [],
        private readonly bool $isTagged = false,
    ) {
        $this->pageTree = $writer->reserveObject();
    }

    /**
     * Write all objects except for the info dictionary.
     */
    public function assemble(): void
    {
        $this->copyPages();

        foreach ($this->pages as $index => $page) {
            $this->completePage($page, $index);
        }

        $catalog = new PdfDictionary();
        $catalog->set('Pages', $this->pageTree);
        $this->copyDocumentEntries($catalog);

        $outline = new OutlineBuilder($this->writer);
        foreach ($this->sources as $source) {
            $this->replaceNamedDestinations($source);
            $outline->add($source);
        }
        $outlineReference = $outline->build();
        if ($outlineReference !== null) {
            $catalog->set('Outlines', $outlineReference);
        }

        $layers = $this->combineLayers();
        if ($layers !== null) {
            $catalog->set('OCProperties', $layers);
        }

        $form = $this->combineForms();
        if ($form !== null) {
            $catalog->set('AcroForm', $form);
            $this->addFormScripts($catalog);
        }

        $this->writer->setObject($this->pageTree, PdfDictionary::fromValues([
            'Type' => PdfName::create('Pages'),
            'Kids' => new PdfArray($this->getPageReferences()),
            'Count' => PdfNumber::int(count($this->pages)),
        ]));

        foreach ($this->extensions as $extension) {
            $extension->extend($this->writer, $catalog, $this->pages, $this->getPageReferences());
        }
        $this->writer->setCatalog($catalog);
    }

    /**
     * Copy the pages of all sources and create the new ones.
     */
    private function copyPages(): void
    {
        $parsers = [];
        $selected = [];
        if ($this->primary !== null) {
            $parsers[spl_object_id($this->primary)] = $this->primary;
        }

        foreach ($this->pages as $index => $page) {
            $parser = $page->getSourceParser();
            if ($parser === null) {
                $this->references[$index] = $this->writer->addObject(
                    $page->toDictionary()->set('Parent', $this->pageTree),
                );
                continue;
            }
            $parsers[spl_object_id($parser)] = $parser;
            $selected[spl_object_id($parser)][$index] = $page->getSourceIndex();
        }

        foreach ($parsers as $id => $parser) {
            $copier = new ObjectCopier($parser, $this->writer);
            $indexes = $selected[$id] ?? [];

            // All pages of a source at once, so that links between them are kept.
            $copies = $copier->copyPages(array_values($indexes), $this->pageTree);
            foreach (array_keys($indexes) as $position => $index) {
                $this->references[$index] = $copies[$position];
            }

            $pageCount = $copier->getPageCount();
            $isComplete = $pageCount > 0 && count($indexes) === $pageCount
                && count(array_unique($indexes)) === $pageCount;
            $isPrimary = $parser === $this->primary;

            $this->sources[] = new DocumentSource(
                $parser,
                $copier,
                $isComplete,
                $isPrimary,
                $isComplete && $isPrimary && $parser->getCatalog()?->has('StructTreeRoot') === true,
            );
        }
    }

    /**
     * Apply everything that was changed or added with the Page object.
     */
    private function completePage(Page $page, int $index): void
    {
        $dictionary = $this->getPage($index);
        $source = $this->findSource($page);

        if ($source !== null) {
            foreach ($page->getChangedEntries() as $key => $value) {
                if ($value === null) {
                    $dictionary->remove($key);
                } else {
                    $dictionary->set($key, $value);
                }
            }

            $resources = $page->getResources();
            if ($resources !== null && $page->hasReplacedResources()) {
                $dictionary->set('Resources', $source->copier->copyObject($resources));
            }

            $structure = $page->getSourceDictionary()?->get('StructParents');
            if ($source->keepsStructure && $structure !== null) {
                $dictionary->set('StructParents', $source->copier->copyObject($structure));
            }
            if (!$source->keepsStructure) {
                foreach ($this->getAnnotations($dictionary) as $annotation) {
                    $annotation->remove('StructParent');
                }
            }
        }

        $links = $page->createLinkAnnotations();
        if ($links !== []) {
            $dictionary->set('Annots', new PdfArray([
                ...$this->getItems($dictionary->get('Annots')),
                ...array_map($this->writer->addObject(...), $links),
            ]));
        }

        $background = $page->getBackgroundLayer();
        $foreground = $page->getForegroundLayer();
        $added = [];
        foreach ($page->getContentStreams() as $stream) {
            // The stream belongs to the page, and may be used in several documents.
            $added[] = clone $stream;
        }
        if ($background === null && $foreground === null && $added === []) {
            return;
        }

        $resources = new PdfDictionary($this->getEntries($dictionary->get('Resources')));
        $before = $background === null ? '' : $this->importLayer($background, $resources);
        $after = $foreground === null ? '' : $this->importLayer($foreground, $resources);
        $dictionary->set('Resources', $resources);

        $contents = [];
        if ($before !== '') {
            $contents[] = $this->addContent(ContentScanner::isolate($before));
        }

        $original = $this->getContents($dictionary);
        $decoded = $source === null ? null : $this->decodeContents(
            PageTree::contentStreams($source->parser, $page->getSourceDictionary() ?? new PdfDictionary()),
            $source->parser->decodeStream(...),
        );
        array_push($contents, ...$this->isolateStreams($original, $decoded, $added !== [] || $after !== ''));

        $decoded = $this->decodeContents($added, (new StreamParser())->decode(...));
        $references = array_map($this->writer->addObject(...), $added);
        array_push($contents, ...$this->isolateStreams($references, $decoded, $after !== ''));

        if ($after !== '') {
            $contents[] = $this->addContent($after);
        }

        if ($contents === []) {
            return;
        }
        $dictionary->set('Contents', count($contents) === 1 ? $contents[0] : new PdfArray($contents));
    }

    /**
     * Put streams between q and Q, if something follows that must not see their
     * graphics state. The streams themselves are not changed.
     *
     * @param list<PdfReference> $streams
     * @param string|null $decoded The content, or null if it is not known
     * @return list<PdfReference>
     */
    private function isolateStreams(array $streams, ?string $decoded, bool $isFollowed): array
    {
        if ($streams === [] || !$isFollowed) {
            return $streams;
        }

        [$before, $after] = ContentScanner::isolation($decoded ?? '');

        // Most pages need the same two streams, which they can share.
        $this->brackets[$before] ??= $this->addContent($before);
        $this->brackets[$after] ??= $this->addContent($after);

        return [$this->brackets[$before], ...$streams, $this->brackets[$after]];
    }

    /**
     * Decode content streams to find out if they balance q and Q.
     *
     * @param list<PdfStream> $streams
     * @param callable(PdfStream): string $decode
     * @return string|null Null if the content is too large or cannot be decoded
     */
    private function decodeContents(array $streams, callable $decode): ?string
    {
        $size = 0;
        foreach ($streams as $stream) {
            $size += strlen($stream->getData());
        }
        if ($size > self::MAX_CHECKED_CONTENT) {
            return null;
        }

        try {
            return implode("\n", array_map($decode, $streams));
        } catch (\Exception) {
            // The page is not worse off than before; readers will complain on their own.
            return null;
        }
    }

    private function addContent(string $content): PdfReference
    {
        return $this->writer->addObject(
            $this->writer->getStreamWriter()->createContentStream($content, $this->compress),
        );
    }

    /**
     * Add the resources of a layer to those of its page.
     *
     * @return string The content, with other resource names where they clash
     */
    private function importLayer(PageLayer $layer, PdfDictionary $resources): string
    {
        $added = [
            'Font' => array_map($this->addFont(...), $layer->getFonts()),
            'XObject' => array_map($this->addImage(...), $layer->getImages()),
            'ExtGState' => array_map($this->addGraphicsState(...), $layer->getGraphicsStates()),
        ];
        $renamed = [];

        foreach (array_filter($added) as $category => $references) {
            // A new dictionary, because the old one may be shared between pages.
            $entries = new PdfDictionary($this->getEntries($resources->get($category)));

            foreach ($references as $name => $reference) {
                $existing = $entries->get($name);
                if ($existing instanceof PdfReference && $existing->equals($reference)) {
                    continue;
                }
                if ($existing !== null) {
                    for ($i = 2; $entries->has("{$name}x$i") || isset($references["{$name}x$i"]); $i++);
                    $renamed[$category][$name] = "{$name}x$i";
                    $name = "{$name}x$i";
                }
                $entries->set($name, $reference);
            }
            $resources->set($category, $entries);
        }

        $content = ContentScanner::renameResources($layer->getStream()->getBytes(), $renamed);

        return $this->isTagged ? ContentScanner::markArtifacts($content) : $content;
    }

    private function addFont(Font $font): PdfReference
    {
        $id = spl_object_id($font);
        if (isset($this->fonts[$id])) {
            return $this->fonts[$id];
        }

        // All content exists by now, so the font knows every glyph that is used.
        if ($font instanceof EmbeddableFont) {
            return $this->fonts[$id] = $font->writeTo($this->writer);
        }

        $dictionary = $font->toDictionary();
        $key = (new ObjectWriter())->write($dictionary);

        return $this->fonts[$id] = $this->standardFonts[$key] ??= $this->writer->addObject($dictionary);
    }

    private function addImage(Image $image): PdfReference
    {
        $id = spl_object_id($image);
        if (isset($this->images[$id])) {
            return $this->images[$id];
        }

        $mask = $image->createSoftMaskStream();
        $maskReference = $mask === null ? null : $this->writer->addObject($mask);

        // Raw pixels are compressed here, so the result is made when it is needed.
        return $this->images[$id] = $this->writer->deferObject(
            static function () use ($image, $maskReference): PdfStream {
                $stream = $image->toPdfStream();
                if ($maskReference !== null) {
                    $stream->getDictionary()->set('SMask', $maskReference);
                }

                return $stream;
            },
        );
    }

    private function addGraphicsState(PdfDictionary $state): PdfReference
    {
        $key = (new ObjectWriter())->write($state);

        return $this->graphicsStates[$key] ??= $this->writer->addObject(clone $state);
    }

    /**
     * Take over document-level entries of the primary document.
     */
    private function copyDocumentEntries(PdfDictionary $catalog): void
    {
        $source = $this->sources[0] ?? null;
        $original = $source?->parser->getCatalog();
        if ($source === null || !$source->isPrimary || $original === null) {
            return;
        }

        $entries = new PdfDictionary();
        $keys = self::PRIMARY_ENTRIES;
        if ($source->keepsStructure) {
            array_push($keys, 'StructTreeRoot', 'MarkInfo');
        }
        if ($this->keepMetadata && !$this->replaceMetadata($source->parser, $catalog)) {
            $keys[] = 'Metadata';
        }
        if ($this->hasOriginalPageOrder($source->parser)) {
            $keys[] = 'PageLabels';
        }

        foreach ($keys as $key) {
            $value = $original->get($key);
            if ($value === null) {
                continue;
            }
            // Without a copied page, the copier would follow these to the old pages.
            if (!$this->hasPagesOf($source->parser) && in_array($key, ['Names', 'Dests', 'OpenAction', 'AA'], true)) {
                continue;
            }
            $entries->set($key, $value);
        }

        $copy = $source->copier->copyObject($entries);
        foreach ($copy instanceof PdfDictionary ? $copy->getValue() : [] as $key => $value) {
            if (!$value instanceof PdfNull) {
                $catalog->set((string) $key, $value);
            }
        }
    }

    /**
     * Check if the new document shows anything else than a source.
     */
    private function isChanged(PdfParser $parser): bool
    {
        if (!$this->hasOriginalPageOrder($parser) || count($this->pages) !== $parser->getPageCount()
            || $this->forms !== [] || $this->extensions !== [] || $this->writer->isEncrypted()) {
            return true;
        }
        foreach ($this->pages as $page) {
            if ($page->isModified()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Do not claim that a changed document still conforms to PDF/A. Nothing here
     * checks that, and setPdfA() writes new metadata if it is wanted.
     *
     * @return bool False if the metadata can stay as it is
     */
    private function replaceMetadata(PdfParser $parser, PdfDictionary $catalog): bool
    {
        $metadata = PageTree::resolve($parser, $parser->getCatalog()?->get('Metadata'));
        if (!$metadata instanceof PdfStream || !$this->isChanged($parser)) {
            return false;
        }

        try {
            $xmp = $parser->decodeStream($metadata);
            $changed = XmpMetadata::removeConformance($xmp);
        } catch (ParseException) {
            return true;
        }
        if ($changed === $xmp) {
            return false;
        }
        if ($changed !== null) {
            $catalog->set('Metadata', $this->writer->addObject(PdfStream::fromData($changed, new PdfDictionary([
                'Type' => PdfName::create('Metadata'),
                'Subtype' => PdfName::create('XML'),
            ]))));
        }

        return true;
    }

    private function hasPagesOf(PdfParser $parser): bool
    {
        foreach ($this->pages as $page) {
            if ($page->getSourceParser() === $parser) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the new document has exactly the pages of a source.
     */
    private function hasOriginalPageOrder(PdfParser $parser): bool
    {
        foreach ($this->pages as $index => $page) {
            if ($page->getSourceParser() !== $parser || $page->getSourceIndex() !== $index) {
                return false;
            }
        }

        return true;
    }

    /**
     * Make links independent of the named destinations of their document, which
     * are only taken over from the primary document.
     */
    private function replaceNamedDestinations(DocumentSource $source): void
    {
        if ($source->isPrimary) {
            return;
        }

        $targets = [];
        $destinations = new PdfDictionary();

        foreach ($this->pages as $index => $page) {
            if ($page->getSourceParser() !== $source->parser) {
                continue;
            }
            foreach ($this->getAnnotations($this->getPage($index)) as $annotation) {
                $action = $this->resolve($annotation->get('A'));
                foreach ([[$annotation, 'Dest'], [$action, 'D']] as [$holder, $key]) {
                    $name = $holder instanceof PdfDictionary ? $this->resolve($holder->get($key)) : null;
                    if (!$holder instanceof PdfDictionary || ($key === 'D' && !self::isGoTo($holder))
                        || !($name instanceof PdfString || $name instanceof PdfName)) {
                        continue;
                    }
                    $destination = $source->getDestination($name->getValue());
                    if ($destination !== null) {
                        $targets[] = [$holder, $key, $name->getValue()];
                        $destinations->set($name->getValue(), $destination);
                    }
                }
            }
        }

        $copies = $source->copier->copyObject($destinations);
        assert($copies instanceof PdfDictionary);
        foreach ($targets as [$holder, $key, $name]) {
            $copy = $copies->get($name);
            if ($copy !== null) {
                $holder->set($key, $copy);
            }
        }
    }

    private static function isGoTo(PdfDictionary $action): bool
    {
        $type = $action->get('S');

        return $type instanceof PdfName && $type->getValue() === 'GoTo';
    }

    /**
     * Combine the layers (optional content) of all sources. Losing them would
     * make hidden content visible.
     */
    private function combineLayers(): ?PdfObject
    {
        $found = [];
        foreach ($this->sources as $source) {
            $properties = PageTree::resolve($source->parser, $source->parser->getCatalog()?->get('OCProperties'));
            if ($properties instanceof PdfDictionary) {
                $found[] = $this->resolve($source->copier->copyObject($properties));
            }
        }

        if (count($found) < 2) {
            return $found[0] ?? null;
        }

        $groups = [];
        $lists = ['ON' => [], 'OFF' => [], 'Order' => [], 'AS' => [], 'RBGroups' => [], 'Locked' => []];

        foreach ($found as $properties) {
            if (!$properties instanceof PdfDictionary) {
                continue;
            }
            $own = $this->getItems($properties->get('OCGs'));
            $config = new PdfDictionary($this->getEntries($properties->get('D')));
            array_push($groups, ...$own);

            // The base state applies to all groups, so it has to be spelled out.
            $state = $this->resolve($config->get('BaseState'));
            if ($state instanceof PdfName && $state->getValue() === 'OFF') {
                $on = array_map(
                    static fn(PdfObject $group): string => $group->toPdfString(),
                    $this->getItems($config->get('ON')),
                );
                foreach ($own as $group) {
                    if (!in_array($group->toPdfString(), $on, true)) {
                        $lists['OFF'][] = $group;
                    }
                }
            }

            foreach (array_keys($lists) as $key) {
                array_push($lists[$key], ...$this->getItems($config->get($key)));
            }
        }

        $config = new PdfDictionary();
        foreach (array_filter($lists) as $key => $items) {
            $config->set($key, new PdfArray($items));
        }

        return PdfDictionary::fromValues(['OCGs' => new PdfArray($groups), 'D' => $config]);
    }

    /**
     * Combine copied form fields with those created with this library.
     */
    private function combineForms(): ?PdfObject
    {
        $parts = [];
        foreach ($this->sources as $source) {
            $part = $this->readForm($source);
            if ($part !== null) {
                $parts[$source->isPrimary ? 0 : count($parts) + count($this->forms) + 1] = $part;
            }
        }

        $created = [];
        foreach ($this->forms as $position => $form) {
            $reference = $this->writeForm($form);
            $dictionary = $reference === null ? null : $this->resolve($reference);
            if ($reference === null || !$dictionary instanceof PdfDictionary) {
                continue;
            }
            $created[] = $reference;
            /** @var list<PdfReference> $fields */
            $fields = $this->getItems($dictionary->get('Fields'));
            $flag = $dictionary->get('NeedAppearances');
            $parts[$position + 1] = new FormPart(
                $fields,
                $dictionary,
                [],
                $flag instanceof PdfBoolean && $flag->getValue(),
                $form->pages === null,
            );
        }

        ksort($parts);
        $merger = new FormMerger($this->writer);
        foreach ($parts as $part) {
            $merger->add($part);
        }
        $form = $merger->build();

        // The form dictionaries of the parts are not used any more.
        foreach ($created as $reference) {
            $this->writer->setObject($reference, clone PdfNull::instance());
        }
        if ($form === null) {
            return null;
        }

        $reference = array_shift($created);
        if ($reference === null) {
            return $this->writer->addObject($form);
        }
        $this->writer->setObject($reference, $form);

        return $reference;
    }

    /**
     * Get the form of a source, with the fields that are on copied pages.
     */
    private function readForm(DocumentSource $source): ?FormPart
    {
        $form = PageTree::resolve($source->parser, $source->parser->getCatalog()?->get('AcroForm'));
        if (!$form instanceof PdfDictionary) {
            return null;
        }

        $fields = [];
        $missing = [];
        foreach ($this->getSourceReferences($source, $form, 'Fields') as $reference) {
            $copy = $source->copier->getCopiedReference($reference);
            if ($copy !== null) {
                $fields[$copy->getKey()] = $copy;
            } elseif ($source->isComplete) {
                $missing[] = $reference;
            }
        }

        // Fields without a widget, such as hidden totals, are not on any page.
        $copies = $missing === [] ? null : $source->copier->copyObject(new PdfArray($missing));
        foreach ($copies instanceof PdfArray ? $copies->getValue() : [] as $copy) {
            if ($copy instanceof PdfReference) {
                $fields[$copy->getKey()] = $copy;
            }
        }
        if ($fields === []) {
            return null;
        }

        $order = [];
        foreach ($this->getSourceReferences($source, $form, 'CO') as $reference) {
            $copy = $source->copier->getCopiedReference($reference);
            if ($copy !== null) {
                $order[] = $copy;
            }
        }

        $entries = new PdfDictionary();
        $keys = ['DR', 'DA', 'Q'];
        if ($source->isComplete && $source->isPrimary && count($this->sources) === 1 && $this->forms === []) {
            $keys[] = 'XFA';
        }
        foreach ($keys as $key) {
            $value = $form->get($key);
            if ($value !== null) {
                $entries->set($key, $value);
            }
        }
        $defaults = $source->copier->copyObject($entries);
        assert($defaults instanceof PdfDictionary);

        $flag = PageTree::resolve($source->parser, $form->get('NeedAppearances'));

        return new FormPart(
            array_values($fields),
            $defaults,
            $order,
            $flag instanceof PdfBoolean && $flag->getValue(),
        );
    }

    /**
     * @return list<PdfReference>
     */
    private function getSourceReferences(DocumentSource $source, PdfDictionary $form, string $key): array
    {
        $array = PageTree::resolve($source->parser, $form->get($key));

        return array_values(array_filter(
            $array instanceof PdfArray ? $array->getValue() : [],
            static fn(PdfObject $item): bool => $item instanceof PdfReference,
        ));
    }

    /**
     * Write the fields of a form and place them on their pages.
     *
     * @return PdfReference|null The form dictionary, or null if no field is left
     */
    private function writeForm(FormSource $source): ?PdfReference
    {
        $form = $source->form;
        $pages = $source->pages ?? $this->pages;
        $hasPage = fn(int $number): bool => $source->pages === null
            || (isset($pages[$number - 1]) && in_array($pages[$number - 1], $this->pages, true));

        $formWriter = new FormWriter($this->writer);
        $formWriter->setNeedsAppearances($form->needsAppearances());
        foreach ($form->getFields()->all() as $field) {
            if ($hasPage($field->getPage())) {
                $formWriter->addField($field);
            }
        }
        foreach ($form->getRadioGroups() as $group) {
            foreach ($group->getOptions() as $option) {
                if ($hasPage($option->getPage())) {
                    $formWriter->addRadioGroup($group);
                    break;
                }
            }
        }
        if (!$formWriter->hasFields()) {
            return null;
        }

        $reference = $formWriter->buildAcroForm();

        foreach ($formWriter->getPageAnnotations() as $number => $annotations) {
            $index = isset($pages[$number - 1]) ? array_search($pages[$number - 1], $this->pages, true) : false;
            if ($index === false) {
                continue;
            }
            if ($source->pages === null) {
                $index = $number - 1;
            }

            $page = $this->getPage($index);
            $page->set('Annots', new PdfArray([...$this->getItems($page->get('Annots')), ...$annotations]));
            foreach ($annotations as $annotation) {
                $widget = $this->resolve($annotation);
                if ($widget instanceof PdfDictionary) {
                    $widget->set('P', $this->references[$index]);
                }
            }
        }

        return $reference;
    }

    /**
     * Keep the document-level scripts that form fields of other documents use.
     */
    private function addFormScripts(PdfDictionary $catalog): void
    {
        $scripts = [];
        foreach ($this->sources as $source) {
            if ($source->isPrimary || !$source->parser->getCatalog()?->has('AcroForm')) {
                continue;
            }
            $found = NameTree::read($source->parser, 'JavaScript');
            $copies = $source->copier->copyObject(new PdfArray(array_values($found)));
            foreach (array_keys($found) as $position => $name) {
                $copy = $copies instanceof PdfArray ? $copies->get($position) : null;
                if ($copy !== null && !$copy instanceof PdfNull) {
                    $scripts[] = [(string) $name, $copy];
                }
            }
        }
        if ($scripts === []) {
            return;
        }

        $names = new PdfDictionary($this->getEntries($catalog->get('Names')));
        $entries = [];
        if ($this->primary !== null) {
            $found = NameTree::read($this->primary, 'JavaScript');
            $copies = $this->sources[0]->copier->copyObject(new PdfArray(array_values($found)));
            foreach (array_keys($found) as $position => $name) {
                $entries[$name] = $copies instanceof PdfArray ? $copies->get($position) : null;
            }
        }
        foreach ($scripts as [$name, $script]) {
            for ($unique = $name, $i = 2; isset($entries[$unique]); $i++) {
                $unique = "{$name}_$i";
            }
            $entries[$unique] = $script;
        }

        ksort($entries, SORT_STRING);
        $pairs = [];
        foreach (array_filter($entries) as $name => $script) {
            array_push($pairs, PdfString::hex((string) $name), $script);
        }
        $names->set('JavaScript', PdfDictionary::fromValues(['Names' => new PdfArray($pairs)]));
        $catalog->set('Names', $names);
    }

    /**
     * @return list<PdfReference>
     */
    private function getPageReferences(): array
    {
        $references = [];
        foreach (array_keys($this->pages) as $index) {
            $references[] = $this->references[$index];
        }

        return $references;
    }

    private function getPage(int $index): PdfDictionary
    {
        $page = $this->resolve($this->references[$index]);
        assert($page instanceof PdfDictionary);

        return $page;
    }

    private function findSource(Page $page): ?DocumentSource
    {
        foreach ($this->sources as $source) {
            if ($source->parser === $page->getSourceParser()) {
                return $source;
            }
        }

        return null;
    }

    /**
     * Get the content streams of a page in the new document.
     *
     * @return list<PdfReference>
     */
    private function getContents(PdfDictionary $page): array
    {
        $contents = $page->get('Contents');
        $items = $this->resolve($contents) instanceof PdfArray ? $this->getItems($contents) : [$contents];

        return array_values(array_filter(
            $items,
            fn(?PdfObject $item): bool => $item instanceof PdfReference && $this->resolve($item) instanceof PdfStream,
        ));
    }

    /**
     * @return list<PdfDictionary>
     */
    private function getAnnotations(PdfDictionary $page): array
    {
        return array_values(array_filter(
            array_map($this->resolve(...), $this->getItems($page->get('Annots'))),
            static fn(?PdfObject $annotation): bool => $annotation instanceof PdfDictionary,
        ));
    }

    /**
     * Get the items of an array in the new document.
     *
     * @return list<PdfObject>
     */
    private function getItems(?PdfObject $object): array
    {
        $array = $this->resolve($object);

        return $array instanceof PdfArray ? array_values($array->getValue()) : [];
    }

    /**
     * Get the entries of a dictionary in the new document.
     *
     * @return array<string, PdfObject>
     */
    private function getEntries(?PdfObject $object): array
    {
        $dictionary = $this->resolve($object);

        return $dictionary instanceof PdfDictionary ? $dictionary->getValue() : [];
    }

    private function resolve(?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference && $i < 32; $i++) {
            $object = $this->writer->getObject($object->getObjectNumber());
        }

        return $object;
    }
}
