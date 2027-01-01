<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;

/**
 * An interactive form that becomes part of the form of a new document.
 *
 * All references point into the new document.
 *
 * @internal
 */
final class FormPart
{
    /**
     * @param list<PdfReference> $fields Top-level fields
     * @param PdfDictionary $defaults The entries DR, DA, Q and XFA of the form, where present
     * @param list<PdfReference> $calculationOrder
     * @param bool $mustKeepNames Throw instead of renaming a field whose name is taken
     */
    public function __construct(
        public readonly array $fields,
        public readonly PdfDictionary $defaults,
        public readonly array $calculationOrder = [],
        public readonly bool $needsAppearances = false,
        public readonly bool $mustKeepNames = false,
    ) {}
}
