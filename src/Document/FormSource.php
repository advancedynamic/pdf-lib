<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Form\AcroForm;
use PdfLib\Page\Page;

/**
 * Form fields created with this library, and the pages they belong to.
 *
 * @internal
 */
final class FormSource
{
    /**
     * @param list<Page>|null $pages Pages that the page numbers of the fields count;
     *                               null for the pages of the document being written
     */
    public function __construct(
        public readonly AcroForm $form,
        public readonly ?array $pages = null,
    ) {}
}
