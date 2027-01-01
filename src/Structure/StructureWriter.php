<?php

declare(strict_types=1);

namespace PdfLib\Structure;

use PdfLib\Document\DocumentExtension;
use PdfLib\Exception\WriteException;
use PdfLib\Form\TextString;
use PdfLib\Page\Page;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Writer\PdfWriter;

/**
 * Writes the structure tree of a document that was created with this library.
 *
 * Content on pages that are not in the document is left out, together with the
 * elements that had no other content.
 *
 * @internal
 */
final class StructureWriter implements DocumentExtension
{
    private PdfWriter $writer;

    /** @var array<int, int> Position in the document by object id of the page */
    private array $positions = [];

    /** @var list<PdfReference> */
    private array $references = [];

    /** @var array<int, array<int, PdfReference>> Elements by marked-content identifier, by position of the page */
    private array $parents = [];

    /** @var array<int, bool> */
    private array $kept = [];

    public function __construct(
        private readonly StructureTree $tree,
        private readonly bool $hasTitle,
    ) {}

    public function extend(PdfWriter $writer, PdfDictionary $catalog, array $pages, array $references): void
    {
        $this->writer = $writer;
        $this->references = $references;
        $this->positions = [];
        $this->parents = [];
        $this->kept = [];

        foreach ($pages as $position => $page) {
            if ($page->getSourceParser() !== null) {
                throw new WriteException(
                    'Page ' . ($position + 1) . ' comes from an existing PDF. Only documents created with this library'
                    . ' can be tagged',
                );
            }
            // A page that is in the document twice has its structure once.
            $this->positions[spl_object_id($page)] ??= $position;
        }

        $root = $writer->reserveObject();
        $kids = [];
        foreach ($this->tree->getChildren() as $element) {
            if ($this->isKept($element)) {
                $kids[] = $this->writeElement($element, $root);
            }
        }

        $writer->setObject($root, new PdfDictionary([
            'Type' => PdfName::create('StructTreeRoot'),
            'K' => new PdfArray($kids),
            'ParentTree' => $this->writeParentTree($pages),
            'ParentTreeNextKey' => PdfNumber::int(count($pages)),
        ]));

        $catalog->set('StructTreeRoot', $root);
        $catalog->set('MarkInfo', new PdfDictionary(['Marked' => PdfBoolean::create(true)]));
        $catalog->set('Lang', TextString::encode($this->tree->getLanguage()));
        if ($this->hasTitle) {
            // Show the title instead of the file name, as accessible documents should.
            $catalog->set('ViewerPreferences', new PdfDictionary(['DisplayDocTitle' => PdfBoolean::create(true)]));
        }
    }

    /**
     * Check if an element is left once the content on other pages is gone.
     */
    private function isKept(StructureElement $element): bool
    {
        $id = spl_object_id($element);
        if (isset($this->kept[$id])) {
            return $this->kept[$id];
        }

        $children = $element->getChildren();
        foreach ($children as $child) {
            if ($child instanceof MarkedContent ? $this->getPosition($child->page) !== null : $this->isKept($child)) {
                return $this->kept[$id] = true;
            }
        }

        // An element that is empty by intention is kept, for example a table cell.
        return $this->kept[$id] = $children === [];
    }

    private function getPosition(Page $page): ?int
    {
        return $this->positions[spl_object_id($page)] ?? null;
    }

    private function writeElement(StructureElement $element, PdfReference $parent): PdfReference
    {
        $reference = $this->writer->reserveObject();
        $dictionary = new PdfDictionary([
            'Type' => PdfName::create('StructElem'),
            'S' => PdfName::create($element->getType()),
            'P' => $parent,
        ]);

        foreach ([
            'T' => $element->getTitle(),
            'Lang' => $element->getLanguage(),
            'Alt' => $element->getAlternativeText(),
            'ActualText' => $element->getActualText(),
        ] as $key => $text) {
            if ($text !== null) {
                $dictionary->set($key, TextString::encode($text));
            }
        }

        $attributes = [];
        foreach ($element->getAttributes() as $owner => $entries) {
            $attributes[] = new PdfDictionary(['O' => PdfName::create($owner)] + $entries);
        }
        if ($attributes !== []) {
            $dictionary->set('A', count($attributes) === 1 ? $attributes[0] : new PdfArray($attributes));
        }

        $kids = [];
        $elementPage = null;
        foreach ($element->getChildren() as $child) {
            if ($child instanceof StructureElement) {
                if ($this->isKept($child)) {
                    $kids[] = $this->writeElement($child, $reference);
                }
                continue;
            }

            $position = $this->getPosition($child->page);
            if ($position === null) {
                continue;
            }
            $this->parents[$position][$child->id] = $reference;
            $elementPage ??= $position;
            $kids[] = $this->createContentItem($child->id, $position, $elementPage);
        }
        if ($elementPage !== null) {
            $dictionary->set('Pg', $this->references[$elementPage]);
        }
        if ($kids !== []) {
            $dictionary->set('K', count($kids) === 1 ? $kids[0] : new PdfArray($kids));
        }

        $this->writer->setObject($reference, $dictionary);

        return $reference;
    }

    /**
     * Refer to marked content, with its page if that is not the page of the element.
     */
    private function createContentItem(int $id, int $position, int $elementPage): PdfObject
    {
        if ($position === $elementPage) {
            return PdfNumber::int($id);
        }

        return new PdfDictionary([
            'Type' => PdfName::create('MCR'),
            'Pg' => $this->references[$position],
            'MCID' => PdfNumber::int($id),
        ]);
    }

    /**
     * Write the tree that leads from marked content to its element.
     *
     * @param list<Page> $pages
     */
    private function writeParentTree(array $pages): PdfReference
    {
        $numbers = [];
        foreach (array_keys($pages) as $position) {
            $elements = $this->parents[$position] ?? [];
            if ($elements === []) {
                continue;
            }

            $items = [];
            for ($id = 0, $last = max(array_keys($elements)); $id <= $last; $id++) {
                $items[] = $elements[$id] ?? PdfNull::instance();
            }
            $numbers[] = PdfNumber::int($position);
            $numbers[] = $this->writer->addObject(new PdfArray($items));

            $page = $this->writer->getObject($this->references[$position]->getObjectNumber());
            if ($page instanceof PdfDictionary) {
                $page->set('StructParents', PdfNumber::int($position));
            }
        }

        return $this->writer->addObject(new PdfDictionary(['Nums' => new PdfArray($numbers)]));
    }
}
