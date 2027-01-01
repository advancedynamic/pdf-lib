<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Page\PageTree;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\PdfParser;
use PdfLib\Writer\ObjectCopier;

/**
 * A parsed document from which pages are copied.
 *
 * @internal
 */
final class DocumentSource
{
    /** @var array<string, PdfArray>|null */
    private ?array $destinations = null;

    /**
     * @param ObjectCopier $copier The copier that has copied the pages
     * @param bool $isComplete Every page of the document was copied once
     * @param bool $isPrimary Document-level entries are taken over
     * @param bool $keepsStructure The structure tree is taken over
     */
    public function __construct(
        public readonly PdfParser $parser,
        public readonly ObjectCopier $copier,
        public readonly bool $isComplete,
        public readonly bool $isPrimary,
        public readonly bool $keepsStructure,
    ) {}

    /**
     * Look up a named destination.
     */
    public function getDestination(string $name): ?PdfArray
    {
        $this->destinations ??= NameTree::readDestinations($this->parser);

        return $this->destinations[$name] ?? null;
    }

    /**
     * Check if the page of an explicit destination was copied.
     */
    public function hasPageOf(PdfArray $destination): bool
    {
        $page = $destination->get(0);

        return $page instanceof PdfReference
            && PageTree::resolve($this->parser, $page) !== null
            && $this->copier->getCopiedReference($page) !== null;
    }
}
