<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Page\PageTree;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Writer\PdfWriter;

/**
 * Builds the bookmarks of a new document from those of its sources.
 *
 * Bookmarks that lead to a page that was not copied are left out, unless they
 * have children that stay.
 *
 * @internal
 */
final class OutlineBuilder
{
    private const MAX_DEPTH = 64;

    /** @var list<PdfReference> Items of the top level */
    private array $items = [];

    private int $visibleCount = 0;

    public function __construct(private readonly PdfWriter $writer) {}

    /**
     * Add the bookmarks of a source whose pages have been copied already.
     */
    public function add(DocumentSource $source): void
    {
        $outline = PageTree::resolve($source->parser, $source->parser->getCatalog()?->get('Outlines'));
        if (!$outline instanceof PdfDictionary) {
            return;
        }

        $visited = [];
        $entries = [];
        $tree = $this->read($source, $outline, $visited, $entries, 0);
        if ($tree === []) {
            return;
        }

        // Copied in one go: every copy call has a cost of its own.
        $copies = $source->copier->copyObject(new PdfArray($entries));
        assert($copies instanceof PdfArray);

        $this->visibleCount += $this->write($tree, $copies, null, $this->items);
    }

    /**
     * Write the outline dictionary.
     *
     * @return PdfReference|null Null if there are no bookmarks
     */
    public function build(): ?PdfReference
    {
        if ($this->items === []) {
            return null;
        }

        $outline = PdfDictionary::fromValues(['Type' => PdfName::create('Outlines')]);
        $reference = $this->writer->addObject($outline);
        $this->link($outline, $reference, $this->items, $this->visibleCount);

        return $reference;
    }

    /**
     * Read one level of bookmarks.
     *
     * @param array<int, PdfDictionary> $visited
     * @param list<PdfDictionary> $entries Receives the entries of each bookmark
     * @return list<array{entry: int, isOpen: bool, children: array<mixed>}>
     */
    private function read(
        DocumentSource $source,
        PdfDictionary $parent,
        array &$visited,
        array &$entries,
        int $depth,
    ): array {
        $level = [];
        $item = PageTree::resolve($source->parser, $parent->get('First'));

        while ($depth < self::MAX_DEPTH && $item instanceof PdfDictionary && !isset($visited[spl_object_id($item)])) {
            $visited[spl_object_id($item)] = $item;

            // Reserve the position: children are read before it is known if this one stays.
            $entry = count($entries);
            $entries[] = new PdfDictionary();
            $children = $this->read($source, $item, $visited, $entries, $depth + 1);

            $target = $this->getTarget($source, $item);
            if ($target !== null || $children !== []) {
                $entries[$entry] = $this->getEntries($source, $item, $target ?? []);
                $count = PageTree::resolve($source->parser, $item->get('Count'));
                $level[] = [
                    'entry' => $entry,
                    'isOpen' => $count instanceof PdfNumber && $count->toInt() > 0,
                    'children' => $children,
                ];
            }

            $item = PageTree::resolve($source->parser, $item->get('Next'));
        }

        return $level;
    }

    /**
     * Get the entries that say where a bookmark leads.
     *
     * @return array<string, PdfObject>|null Null if the bookmark is of no use in the new document
     */
    private function getTarget(DocumentSource $source, PdfDictionary $item): ?array
    {
        $destination = PageTree::resolve($source->parser, $item->get('Dest'));
        $action = PageTree::resolve($source->parser, $item->get('A'));

        if ($destination === null && $action instanceof PdfDictionary) {
            $type = PageTree::resolve($source->parser, $action->get('S'));
            if (!$type instanceof PdfName || $type->getValue() !== 'GoTo') {
                return $source->isComplete || $source->isPrimary ? ['A' => $action] : null;
            }
            $destination = PageTree::resolve($source->parser, $action->get('D'));
        }

        if ($destination === null) {
            return $source->isComplete || $source->isPrimary ? [] : null;
        }

        if ($destination instanceof PdfString || $destination instanceof PdfName) {
            $destination = $source->getDestination($destination->getValue());
        }

        return $destination instanceof PdfArray && $source->hasPageOf($destination) ? ['Dest' => $destination] : null;
    }

    /**
     * @param array<string, PdfObject> $target
     */
    private function getEntries(DocumentSource $source, PdfDictionary $item, array $target): PdfDictionary
    {
        $keys = ['Title', 'C', 'F'];
        if ($source->keepsStructure) {
            $keys[] = 'SE';
        }

        $entries = new PdfDictionary();
        foreach ($keys as $key) {
            $value = $item->get($key);
            if ($value !== null) {
                $entries->set($key, $value);
            }
        }
        if (!$entries->has('Title')) {
            $entries->set('Title', PdfString::literal(''));
        }
        foreach ($target as $key => $value) {
            $entries->set($key, $value);
        }

        return $entries;
    }

    /**
     * @param array<mixed> $level
     * @param list<PdfReference> $references Receives the written bookmarks
     * @return int Number of bookmarks that are visible when all parents are open
     */
    private function write(array $level, PdfArray $copies, ?PdfReference $parent, array &$references): int
    {
        $visible = 0;

        /** @var array{entry: int, isOpen: bool, children: array<mixed>} $item */
        foreach ($level as $item) {
            $dictionary = $copies->get($item['entry']);
            assert($dictionary instanceof PdfDictionary);
            $reference = $this->writer->addObject($dictionary);
            $references[] = $reference;
            $visible++;

            if ($item['children'] !== []) {
                $children = [];
                $count = $this->write($item['children'], $copies, $reference, $children);
                $this->link($dictionary, $reference, $children, $item['isOpen'] ? $count : -$count);
                $visible += $item['isOpen'] ? $count : 0;
            }
        }

        return $visible;
    }

    /**
     * Connect bookmarks with their parent and with each other.
     *
     * @param list<PdfReference> $items
     */
    private function link(PdfDictionary $parent, PdfReference $parentReference, array $items, int $count): void
    {
        foreach ($items as $index => $reference) {
            $item = $this->writer->getObject($reference->getObjectNumber());
            assert($item instanceof PdfDictionary);
            $item->set('Parent', $parentReference);
            if ($index > 0) {
                $item->set('Prev', $items[$index - 1]);
            }
            if (isset($items[$index + 1])) {
                $item->set('Next', $items[$index + 1]);
            }
        }

        if ($items !== []) {
            $parent->set('First', $items[0]);
            $parent->set('Last', $items[count($items) - 1]);
            $parent->set('Count', PdfNumber::int($count));
        }
    }
}
