<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Pdf;

use PdfLib\Archive\XmpMetadata;
use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Signature\SignatureException;

/**
 * Finds pages, form fields and validation data in a document.
 *
 * All walks visit an object once at most, so cyclic structures end.
 *
 * @internal
 */
final class SignedDocument
{
    private const MAX_REFERENCE_CHAIN = 32;
    private const MAX_DEPTH = 100;
    private const MAX_FIELDS = 100000;
    private const MAX_VALIDATION_ITEMS = 500;
    private const MAX_VALIDATION_SIZE = 50 * 1024 * 1024;

    public function __construct(public readonly PdfParser $parser) {}

    /**
     * Follow references until a direct object is found.
     */
    public function resolve(?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference; $i++) {
            if ($i === self::MAX_REFERENCE_CHAIN) {
                return null;
            }
            $object = $this->parser->resolveReference($object);
        }

        return $object;
    }

    public function getDictionary(?PdfObject $object): ?PdfDictionary
    {
        $object = $this->resolve($object);

        return $object instanceof PdfDictionary ? $object : null;
    }

    /**
     * @return array<int, PdfObject>
     */
    public function getItems(?PdfObject $object): array
    {
        $object = $this->resolve($object);

        return $object instanceof PdfArray ? $object->getValue() : [];
    }

    public function getName(?PdfObject $object): ?string
    {
        $object = $this->resolve($object);

        return $object instanceof PdfName ? $object->getValue() : null;
    }

    public function getText(?PdfObject $object): ?string
    {
        $object = $this->resolve($object);

        return $object instanceof PdfString ? PdfText::decode($object->getValue()) : null;
    }

    /**
     * Check if the metadata says that the document conforms to PDF/A.
     */
    public function declaresPdfA(): bool
    {
        $metadata = $this->resolve($this->getCatalog()->get('Metadata'));
        if (!$metadata instanceof PdfStream) {
            return false;
        }

        try {
            return XmpMetadata::hasConformance($this->parser->decodeStream($metadata));
        } catch (ParseException) {
            return false;
        }
    }

    /**
     * Get the document catalog.
     */
    public function getCatalog(): PdfDictionary
    {
        return $this->getDictionary($this->parser->getTrailer()?->get('Root'))
            ?? throw new SignatureException('The document has no catalog');
    }

    /**
     * Find the reference of a page.
     *
     * @param int $number 1-based page number
     */
    public function findPage(int $number): PdfReference
    {
        $stack = [$this->getCatalog()->get('Pages')];
        $visited = [];
        $count = 0;

        while ($stack !== []) {
            $reference = array_pop($stack);
            if (!$reference instanceof PdfReference || isset($visited[$reference->getObjectNumber()])) {
                continue;
            }
            $visited[$reference->getObjectNumber()] = true;

            $node = $this->getDictionary($reference);
            if ($node === null) {
                continue;
            }
            if ($node->has('Kids')) {
                array_push($stack, ...array_reverse($this->getItems($node->get('Kids'))));
            } elseif (++$count === $number) {
                return $reference;
            }
        }

        throw new SignatureException("The document has no page $number");
    }

    /**
     * Get all terminal form fields in document order.
     *
     * @return list<SignatureFieldNode>
     */
    public function getFields(): array
    {
        $fields = [];
        $visited = [];
        $stack = $this->prepareKids($this->getDictionary($this->getCatalog()->get('AcroForm'))?->get('Fields'), '', null, 0);

        while (($item = array_pop($stack)) !== null) {
            [$object, $parentName, $type, $depth] = $item;
            $dictionary = $this->getDictionary($object);
            if ($dictionary === null || isset($visited[spl_object_id($dictionary)]) || $depth > self::MAX_DEPTH) {
                continue;
            }
            $visited[spl_object_id($dictionary)] = true;
            if (count($visited) > self::MAX_FIELDS) {
                throw new SignatureException('The document has too many form fields');
            }

            $partialName = $this->getText($dictionary->get('T')) ?? '';
            $name = $parentName !== '' && $partialName !== '' ? "$parentName.$partialName" : $parentName . $partialName;
            $type = $this->getName($dictionary->get('FT')) ?? $type;

            $kids = $this->getItems($dictionary->get('Kids'));
            $first = $this->getDictionary($kids[0] ?? null);
            if ($first !== null && ($first->has('T') || $first->has('Kids'))) {
                array_push($stack, ...$this->prepareKids($dictionary->get('Kids'), $name, $type, $depth + 1));
                continue;
            }

            $widget = $first === null ? $object : $kids[0];
            $fields[] = new SignatureFieldNode(
                $name,
                $type,
                $object instanceof PdfReference ? $object : null,
                $dictionary,
                $widget instanceof PdfReference ? $widget : null,
                $first ?? $dictionary,
            );
        }

        return $fields;
    }

    /**
     * Get the names of all fields, including the ones in between.
     *
     * @return array<string, true>
     */
    public function getTopLevelNames(): array
    {
        $names = [];
        $acroForm = $this->getDictionary($this->getCatalog()->get('AcroForm'));
        foreach ($this->getItems($acroForm?->get('Fields')) as $field) {
            $name = $this->getText($this->getDictionary($field)?->get('T'));
            if ($name !== null) {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * Get the changes a certification signature allows.
     *
     * @return int|null 1 to 3, or null if the document is not certified
     */
    public function getCertificationLevel(): ?int
    {
        $signature = $this->getDictionary(
            $this->getDictionary($this->getCatalog()->get('Perms'))?->get('DocMDP'),
        );

        return $signature === null ? null : $this->getDocMdpLevel($signature) ?? 2;
    }

    /**
     * Get the DocMDP level of one signature dictionary.
     */
    public function getDocMdpLevel(PdfDictionary $signature): ?int
    {
        foreach ($this->getItems($signature->get('Reference')) as $reference) {
            $reference = $this->getDictionary($reference);
            if ($this->getName($reference?->get('TransformMethod')) === 'DocMDP') {
                $level = $this->resolve($this->getDictionary($reference?->get('TransformParams'))?->get('P'));

                return $level instanceof PdfNumber && in_array($level->toInt(), [1, 2, 3], true)
                    ? $level->toInt()
                    : 2;
            }
        }

        return null;
    }

    /**
     * Check if a signature locks form fields, whichever they are.
     */
    public function locksFields(PdfDictionary $signature): bool
    {
        foreach ($this->getItems($signature->get('Reference')) as $reference) {
            if ($this->getName($this->getDictionary($reference)?->get('TransformMethod')) === 'FieldMDP') {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the decoded streams of one DSS array.
     *
     * @param string $key "Certs", "OCSPs" or "CRLs"
     *
     * @return list<array{reference: PdfReference, data: string}>
     */
    public function getValidationData(string $key): array
    {
        $result = [];
        $size = 0;
        $dss = $this->getDictionary($this->getCatalog()->get('DSS'));
        foreach ($this->getItems($dss?->get($key)) as $reference) {
            $stream = $this->resolve($reference);
            if (!$reference instanceof PdfReference || !$stream instanceof PdfStream) {
                continue;
            }
            $data = $this->parser->decodeStream($stream);
            $size += strlen($data);
            if (count($result) >= self::MAX_VALIDATION_ITEMS || $size > self::MAX_VALIDATION_SIZE) {
                throw new SignatureException('The document has too much validation data');
            }
            $result[] = ['reference' => $reference, 'data' => $data];
        }

        return $result;
    }

    /**
     * @return list<array{PdfObject, string, string|null, int}> In reverse order, for a stack
     */
    private function prepareKids(?PdfObject $kids, string $name, ?string $type, int $depth): array
    {
        return array_values(array_map(
            static fn(PdfObject $kid): array => [$kid, $name, $type, $depth],
            array_reverse($this->getItems($kids)),
        ));
    }
}
