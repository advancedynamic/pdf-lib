<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Page\Page;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Writer\PdfWriter;

/**
 * Adds document-level objects once all pages have been written.
 *
 * @internal
 */
interface DocumentExtension
{
    /**
     * @param PdfDictionary $catalog Catalog with all its other entries
     * @param list<Page> $pages
     * @param list<PdfReference> $references References to the pages, in the same order
     */
    public function extend(PdfWriter $writer, PdfDictionary $catalog, array $pages, array $references): void;
}
