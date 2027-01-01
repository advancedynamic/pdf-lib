<?php

declare(strict_types=1);

namespace PdfLib\Form;

use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;

/**
 * A terminal field found in the field tree of an existing document.
 *
 * @internal
 */
final class FieldNode
{
    /**
     * @param string $name Fully qualified name as UTF-8
     * @param PdfReference|null $reference Null if the dictionary is a direct object
     * @param array<string, PdfObject> $inherited Values set by ancestors only
     * @param list<array{reference: PdfReference|null, dictionary: PdfDictionary}> $widgets
     *        The widget annotations; the field itself if it is merged with its only widget
     */
    public function __construct(
        public readonly string $name,
        public readonly ?PdfReference $reference,
        public readonly PdfDictionary $dictionary,
        public readonly array $inherited,
        public readonly array $widgets,
    ) {}

    /**
     * Get a field attribute, inherited or not. The value can be a reference.
     */
    public function attribute(string $key): ?PdfObject
    {
        return $this->dictionary->get($key) ?? $this->inherited[$key] ?? null;
    }

    /**
     * Combine the entries of field, ancestors and first widget.
     */
    public function toMergedDictionary(): PdfDictionary
    {
        $merged = new PdfDictionary($this->inherited);
        if ($this->widgets !== []) {
            $merged->merge($this->widgets[0]['dictionary']);
        }

        return $merged->merge($this->dictionary)->remove('Parent')->remove('Kids');
    }
}
