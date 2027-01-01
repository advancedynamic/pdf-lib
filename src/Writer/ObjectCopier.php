<?php

declare(strict_types=1);

namespace PdfLib\Writer;

use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\StandardDecryptor;

/**
 * Deep-copies objects from a parsed document into a PdfWriter.
 *
 * Everything reachable from the copied object comes along and is renumbered. An
 * object is copied once per ObjectCopier, however often it is referenced, so
 * shared fonts and images stay shared: use one copier for each pair of source
 * and target. Cycles are fine. Streams are copied as they are, still encoded.
 * References to missing objects become null.
 *
 * Pages are copied with copyPages(). It does not follow references out of the
 * selected pages: a link to a page that is not copied gets a null destination
 * instead of dragging that page into the target. From the first copyPages() call
 * on, this boundary also applies to copyReference() and copyObject(). Select all
 * pages in a single call if they link to each other.
 *
 * @example
 * ```php
 * $writer = new PdfWriter();
 * $pagesRef = $writer->reserveObject();
 * $copier = new ObjectCopier($parser, $writer);
 * $kids = $copier->copyPages([0, 2], $pagesRef);
 * $writer->setObject($pagesRef, PdfDictionary::fromValues([
 *     'Type' => PdfName::create('Pages'),
 *     'Kids' => new PdfArray($kids),
 *     'Count' => count($kids),
 * ]));
 * ```
 */
final class ObjectCopier
{
    /**
     * Maximum nesting of direct arrays and dictionaries.
     */
    private const MAX_DEPTH = 500;

    /**
     * Maximum length of a chain of references to references.
     */
    private const MAX_REFERENCE_CHAIN = 32;

    /**
     * Page attributes that are inherited from the page tree.
     */
    private const INHERITABLE = ['Resources', 'MediaBox', 'CropBox', 'Rotate'];

    /**
     * Page entries that only make sense together with parts that are not copied:
     * the page tree, the structure tree and article threads.
     */
    private const DROPPED_PAGE_KEYS = ['Parent', 'StructParents', 'B', 'Annots'];

    /**
     * Target references by source object ("number_generation"). Null means that
     * the reference is replaced with the null object.
     *
     * @var array<string, PdfReference|null>
     */
    private array $mapping = [];

    /**
     * Objects that have a target number but are not copied yet.
     *
     * @var list<array{target: PdfReference, object: PdfObject}>
     */
    private array $queue = [];

    /**
     * Target references of copied pages by source object number.
     *
     * @var array<int, PdfReference>
     */
    private array $copiedPages = [];

    /**
     * Pages of the source in order, filled on first use.
     *
     * @var list<array{reference: PdfReference|null, dictionary: PdfDictionary, inherited: array<string, PdfObject>}>|null
     */
    private ?array $sourcePages = null;

    /**
     * Object numbers of the pages on which an annotation appears.
     *
     * @var array<int, array<int, true>>
     */
    private array $annotationPages = [];

    /**
     * Direct dictionaries inherited by several pages, and their copies.
     *
     * @var array<int, array{source: PdfObject, target: PdfReference}>
     */
    private array $sharedInherited = [];

    /**
     * Form fields whose /Kids are completed once it is known what was copied.
     *
     * @var list<array{target: PdfDictionary, kids: PdfArray}>
     */
    private array $pendingFields = [];

    /**
     * @throws WriteException if the source is encrypted
     */
    public function __construct(
        private readonly PdfParser $source,
        private readonly PdfWriter $target,
    ) {
        if ($source->isEncrypted() && !$source->isProtectionRemoved()) {
            throw new WriteException('Cannot copy objects out of an encrypted file');
        }
    }

    /**
     * Copy an indirect object with everything it refers to.
     *
     * @throws WriteException if the object does not exist or belongs to a page
     *                        that is not copied
     */
    public function copyReference(PdfReference $reference): PdfReference
    {
        $target = $this->mapReference($reference);
        $this->processQueue();

        return $target ?? throw new WriteException("Cannot copy object {$reference->getObjectNumber()}");
    }

    /**
     * Copy a direct object, such as a dictionary value, with everything it
     * refers to. The result is not added to the writer.
     *
     * For a reference the result is a reference, or null if its object is missing.
     */
    public function copyObject(PdfObject $object): PdfObject
    {
        $copy = $this->copyValue($object, 0);
        $this->processQueue();

        return $copy;
    }

    /**
     * Copy pages.
     *
     * /Parent is set to $parent; inherited Resources, MediaBox, CropBox and
     * Rotate are written into the page itself. The pages can be changed
     * afterwards through PdfWriter::getObject(). The caller builds the page tree.
     *
     * Form fields above a copied widget are copied with only those /Kids that
     * are copied too. Use getCopiedReference() on the entries of the source's
     * /AcroForm /Fields to find the top-level fields for a new form.
     *
     * A page that is selected again becomes a page object of its own that shares
     * content and resources with the first copy. Its form fields are left out,
     * because a widget can be on one page only.
     *
     * @param array<int, int> $pageIndexes Zero-based page indexes, in output order
     * @param PdfReference $parent Page tree node in the target
     * @return list<PdfReference> References to the new pages, in the same order
     *
     * @throws \OutOfRangeException if a page does not exist
     */
    public function copyPages(array $pageIndexes, PdfReference $parent): array
    {
        $pages = $this->getSourcePages();
        $selected = [];

        // Number all pages first, so that links between them can be mapped.
        foreach ($pageIndexes as $pageIndex) {
            $page = $pages[$pageIndex]
                ?? throw new \OutOfRangeException("Page index $pageIndex does not exist");

            $target = $this->target->reserveObject();
            $number = $page['reference']?->getObjectNumber();
            $isRepeated = $number !== null && isset($this->copiedPages[$number]);

            if ($number !== null && !$isRepeated) {
                $this->copiedPages[$number] = $target;
            }
            $selected[] = ['page' => $page, 'target' => $target, 'repeated' => $isRepeated];
        }

        // Objects left out earlier may belong to pages that are copied now.
        $this->mapping = array_filter($this->mapping);

        $references = [];
        foreach ($selected as $entry) {
            $this->target->setObject(
                $entry['target'],
                $this->copyPageDictionary($entry['page'], $entry['target'], $parent, $entry['repeated']),
            );
            $references[] = $entry['target'];
        }

        $this->processQueue();

        return $references;
    }

    /**
     * Copy a single page. See copyPages().
     *
     * @param int $pageIndex Zero-based page index
     */
    public function copyPage(int $pageIndex, PdfReference $parent): PdfReference
    {
        return $this->copyPages([$pageIndex], $parent)[0];
    }

    /**
     * Get the number of pages found in the source's page tree.
     */
    public function getPageCount(): int
    {
        return count($this->getSourcePages());
    }

    /**
     * Get the target reference of an object that has been copied already.
     */
    public function getCopiedReference(PdfReference $source): ?PdfReference
    {
        return $this->mapping[$source->getKey()] ?? $this->copiedPages[$source->getObjectNumber()] ?? null;
    }

    /**
     * Use an existing target object in place of a source object.
     *
     * Applies to references that have not been copied yet.
     */
    public function mapTo(PdfReference $source, PdfReference $target): self
    {
        $this->mapping[$source->getKey()] = $target;

        return $this;
    }

    /**
     * Copy queued objects until nothing new is referenced.
     */
    private function processQueue(): void
    {
        while (($item = array_pop($this->queue)) !== null) {
            $copy = $this->copyValue($item['object'], 0);
            // Scalars are shared instances; the writer stores numbers on them.
            $this->target->setObject($item['target'], $copy === $item['object'] ? clone $copy : $copy);
        }

        foreach ($this->pendingFields as $field) {
            $kids = [];
            foreach ($field['kids']->getValue() as $kid) {
                $target = $kid instanceof PdfReference ? $this->getCopiedReference($kid) : null;
                if ($target !== null) {
                    $kids[] = $target;
                }
            }
            $field['target']->set('Kids', new PdfArray($kids));
        }
    }

    /**
     * Get the target of a source reference and queue the object for copying.
     *
     * @return PdfReference|null Null if the reference must not be followed
     */
    private function mapReference(PdfReference $reference): ?PdfReference
    {
        $key = $reference->getKey();
        if (array_key_exists($key, $this->mapping)) {
            return $this->mapping[$key];
        }

        // An indirect object can be a reference itself.
        $object = $reference;
        for ($i = 0; $object instanceof PdfReference; $i++) {
            if ($i === self::MAX_REFERENCE_CHAIN) {
                return $this->mapping[$key] = null;
            }
            $last = $object;
            $object = $this->source->resolveReference($object);
        }

        if ($last !== $reference) {
            return $this->mapping[$key] = $this->mapReference($last);
        }

        $number = $reference->getObjectNumber();
        if (isset($this->copiedPages[$number])) {
            return $this->mapping[$key] = $this->copiedPages[$number];
        }

        if ($object === null || $object instanceof PdfNull || $this->isOutsideSelection($number, $object)) {
            return $this->mapping[$key] = null;
        }

        $target = $this->target->reserveObject();
        $this->mapping[$key] = $target;
        $this->queue[] = ['target' => $target, 'object' => $object];

        return $target;
    }

    /**
     * Check whether an object belongs to a part of the source that is not copied.
     */
    private function isOutsideSelection(int $objectNumber, PdfObject $object): bool
    {
        if ($this->copiedPages === [] || !$object instanceof PdfDictionary) {
            return false;
        }

        if (in_array($object->getType(), ['Page', 'Pages', 'Catalog'], true)) {
            return true;
        }

        $onPages = $this->annotationPages[$objectNumber] ?? null;

        return $onPages !== null && array_intersect_key($onPages, $this->copiedPages) === [];
    }

    /**
     * Copy a value, replacing the references in it.
     */
    private function copyValue(PdfObject $object, int $depth): PdfObject
    {
        if ($depth > self::MAX_DEPTH) {
            throw new WriteException('Cannot copy objects nested deeper than ' . self::MAX_DEPTH . ' levels');
        }

        if ($object instanceof PdfReference) {
            return $this->mapReference($object) ?? PdfNull::instance();
        }

        if ($object instanceof PdfArray) {
            $items = [];
            foreach ($object->getValue() as $item) {
                $items[] = $this->copyValue($item, $depth + 1);
            }
            return new PdfArray($items);
        }

        if ($object instanceof PdfDictionary) {
            return $this->copyDictionary($object, $depth);
        }

        if ($object instanceof PdfStream) {
            // The length may be indirect; the writer sets it from the data.
            $dictionary = $this->source->isEncrypted()
                ? StandardDecryptor::withoutCryptFilter($object, $this->source)
                : $object->getDictionary();
            $dictionary = (clone $dictionary)->remove('Length');

            return PdfStream::fromEncoded($this->copyDictionary($dictionary, $depth), $object->getData());
        }

        return $object;
    }

    private function copyDictionary(PdfDictionary $object, int $depth): PdfDictionary
    {
        $copy = new PdfDictionary();
        $isField = $this->copiedPages !== [] && ($object->has('T') || $object->has('FT'));

        foreach ($object->getValue() as $key => $value) {
            $key = (string) $key;

            if ($key === 'Kids' && $isField) {
                // Following the kids would reach the fields of all other pages.
                $kids = $this->resolve($value);
                if ($kids instanceof PdfArray) {
                    $this->pendingFields[] = ['target' => $copy, 'kids' => $kids];
                }
                continue;
            }

            $copy->set($key, $this->copyValue($value, $depth + 1));
        }

        return $copy;
    }

    /**
     * @param array{reference: PdfReference|null, dictionary: PdfDictionary, inherited: array<string, PdfObject>} $page
     */
    private function copyPageDictionary(
        array $page,
        PdfReference $target,
        PdfReference $parent,
        bool $isRepeated,
    ): PdfDictionary {
        $copy = new PdfDictionary();
        $copy->set('Type', PdfName::create('Page'));
        $copy->set('Parent', $parent);

        foreach ($page['dictionary']->getValue() as $key => $value) {
            $key = (string) $key;
            if ($key !== 'Type' && !in_array($key, self::DROPPED_PAGE_KEYS, true)) {
                $copy->set($key, $this->copyValue($value, 1));
            }
        }

        foreach ($page['inherited'] as $key => $value) {
            $copy->set($key, $this->copyInherited($value));
        }

        // Both are required. Letter is what readers assume for a missing MediaBox.
        if (!$copy->has('Resources')) {
            $copy->set('Resources', new PdfDictionary());
        }
        if (!$copy->has('MediaBox')) {
            $copy->set('MediaBox', PdfArray::fromValues([0, 0, 612, 792]));
        }

        $annotations = $this->resolve($page['dictionary']->get('Annots'));
        if ($annotations instanceof PdfArray) {
            $copies = $this->copyAnnotations($annotations, $target, $isRepeated);
            if ($copies !== []) {
                $copy->set('Annots', new PdfArray($copies));
            }
        }

        return $copy;
    }

    /**
     * @return list<PdfObject>
     */
    private function copyAnnotations(PdfArray $annotations, PdfReference $page, bool $isRepeated): array
    {
        $copies = [];

        foreach ($annotations->getValue() as $annotation) {
            if (!$isRepeated) {
                $copy = $this->copyValue($annotation, 1);
                if (!$copy instanceof PdfNull) {
                    $copies[] = $copy;
                }
                continue;
            }

            $dictionary = $this->resolve($annotation);
            if (!$dictionary instanceof PdfDictionary || in_array($dictionary->getSubtype(), ['Widget', 'Popup'], true)) {
                continue;
            }

            $dictionary = clone $dictionary;
            foreach (['P', 'Popup', 'IRT', 'StructParent'] as $key) {
                $dictionary->remove($key);
            }
            $copy = $this->copyDictionary($dictionary, 1);
            $copy->set('P', $page);
            $copies[] = $this->target->addObject($copy);
        }

        return $copies;
    }

    /**
     * Copy an inherited attribute. A direct dictionary becomes an indirect
     * object, so that it is not repeated in every page below the node.
     */
    private function copyInherited(PdfObject $value): PdfObject
    {
        if (!$value instanceof PdfDictionary) {
            return $this->copyValue($value, 1);
        }

        $id = spl_object_id($value);
        if (!isset($this->sharedInherited[$id])) {
            $target = $this->target->reserveObject();
            $this->sharedInherited[$id] = ['source' => $value, 'target' => $target];
            $this->queue[] = ['target' => $target, 'object' => $value];
        }

        return $this->sharedInherited[$id]['target'];
    }

    /**
     * Collect all pages with the attributes they inherit.
     *
     * @return list<array{reference: PdfReference|null, dictionary: PdfDictionary, inherited: array<string, PdfObject>}>
     */
    private function getSourcePages(): array
    {
        if ($this->sourcePages !== null) {
            return $this->sourcePages;
        }

        $pages = [];
        $visited = [];
        $stack = [['node' => $this->source->getCatalog()?->get('Pages'), 'inherited' => []]];

        while (($item = array_pop($stack)) !== null) {
            $reference = $item['node'] instanceof PdfReference ? $item['node'] : null;
            $node = $this->resolve($item['node']);
            if (!$node instanceof PdfDictionary) {
                continue;
            }

            $isPage = $node->getType() === 'Page' || !$node->has('Kids');
            if ($isPage && $node->getType() === 'Pages') {
                continue;
            }

            $own = [];
            foreach (self::INHERITABLE as $key) {
                $value = $node->get($key);
                $resolved = $this->resolve($value);
                if ($value !== null && $resolved !== null && !$resolved instanceof PdfNull) {
                    $own[$key] = $value;
                }
            }

            if ($isPage) {
                $pages[] = [
                    'reference' => $reference,
                    'dictionary' => $node,
                    'inherited' => array_diff_key($item['inherited'], $own),
                ];
                $this->indexAnnotations($node, $reference);
                continue;
            }

            // A node may appear only once, which also stops cycles.
            $id = spl_object_id($node);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = $node;

            $kids = $this->resolve($node->get('Kids'));
            if ($kids instanceof PdfArray) {
                foreach (array_reverse($kids->getValue()) as $kid) {
                    $stack[] = ['node' => $kid, 'inherited' => $own + $item['inherited']];
                }
            }
        }

        return $this->sourcePages = $pages;
    }

    /**
     * Remember which page the annotations belong to.
     */
    private function indexAnnotations(PdfDictionary $page, ?PdfReference $reference): void
    {
        $annotations = $this->resolve($page->get('Annots'));
        if (!$annotations instanceof PdfArray) {
            return;
        }

        foreach ($annotations->getValue() as $annotation) {
            if ($annotation instanceof PdfReference) {
                $this->annotationPages[$annotation->getObjectNumber()][$reference?->getObjectNumber() ?? 0] = true;
            }
        }
    }

    /**
     * Follow references until a direct object is found.
     */
    private function resolve(?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference; $i++) {
            if ($i === self::MAX_REFERENCE_CHAIN) {
                return null;
            }
            $object = $this->source->resolveReference($object);
        }

        return $object;
    }
}
