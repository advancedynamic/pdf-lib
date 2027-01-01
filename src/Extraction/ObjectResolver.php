<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;

/**
 * Typed access to dictionary entries that may be direct or indirect.
 *
 * @internal
 */
final class ObjectResolver
{
    private const MAX_REFERENCES = 32;

    public function __construct(
        private readonly PdfParser $parser,
    ) {}

    /**
     * Follow references; null for a missing object or a chain that does not end.
     */
    public function resolve(?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference; $i++) {
            if ($i === self::MAX_REFERENCES) {
                return null;
            }
            $object = $this->parser->resolveReference($object);
        }

        return $object;
    }

    public function dictionary(?PdfDictionary $dictionary, string $key): ?PdfDictionary
    {
        $value = $this->resolve($dictionary?->get($key));

        return $value instanceof PdfDictionary ? $value : null;
    }

    public function stream(?PdfDictionary $dictionary, string $key): ?PdfStream
    {
        $value = $this->resolve($dictionary?->get($key));

        return $value instanceof PdfStream ? $value : null;
    }

    public function name(?PdfDictionary $dictionary, string $key): ?string
    {
        $value = $this->resolve($dictionary?->get($key));

        return $value instanceof PdfName ? $value->getValue() : null;
    }

    public function number(?PdfDictionary $dictionary, string $key): int|float|null
    {
        $value = $this->resolve($dictionary?->get($key));

        return $value instanceof PdfNumber ? $value->getValue() : null;
    }

    /**
     * @return list<PdfObject|null>|null Resolved items
     */
    public function items(?PdfObject $object): ?array
    {
        $object = $this->resolve($object);
        if (!$object instanceof PdfArray) {
            return null;
        }

        return array_values(array_map($this->resolve(...), $object->getValue()));
    }

    /**
     * Get an array with exactly $count numbers.
     *
     * @return list<float>|null
     */
    public function numbers(?PdfDictionary $dictionary, string $key, int $count): ?array
    {
        $items = $this->items($dictionary?->get($key));
        if ($items === null || count($items) !== $count) {
            return null;
        }

        $numbers = [];
        foreach ($items as $item) {
            if (!$item instanceof PdfNumber) {
                return null;
            }
            $numbers[] = $item->toFloat();
        }

        return $numbers;
    }

    /**
     * @throws ParseException If the data is damaged or uses an unknown filter
     */
    public function decode(PdfStream $stream): string
    {
        return $this->parser->decodeStream($stream);
    }
}
