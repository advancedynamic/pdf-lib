<?php

declare(strict_types=1);

namespace PdfLib\Page;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;

/**
 * Reads the pages of a parsed document.
 *
 * The page tree is followed as it is, whatever its /Count entries say, and each
 * node only once, so cyclic trees end. The order is the one that
 * Writer\ObjectCopier uses for its page indexes.
 *
 * @internal
 */
final class PageTree
{
    private const MAX_REFERENCE_CHAIN = 32;

    private const INHERITABLE = ['Resources', 'MediaBox', 'CropBox', 'Rotate'];

    private const BOXES = [
        PageBox::MEDIA_BOX, PageBox::CROP_BOX, PageBox::BLEED_BOX, PageBox::TRIM_BOX, PageBox::ART_BOX,
    ];

    /**
     * Get all pages. Inherited attributes are filled in, and boxes, rotation and
     * resources are direct objects.
     *
     * @return list<PdfDictionary>
     */
    public static function read(PdfParser $parser): array
    {
        $pages = [];
        $visited = [];
        $stack = [['node' => $parser->getCatalog()?->get('Pages'), 'inherited' => []]];

        while (($item = array_pop($stack)) !== null) {
            $node = self::resolve($parser, $item['node']);
            if (!$node instanceof PdfDictionary) {
                continue;
            }

            $isPage = $node->getType() === 'Page' || !$node->has('Kids');
            if ($isPage && $node->getType() === 'Pages') {
                continue;
            }

            $own = [];
            foreach (self::INHERITABLE as $key) {
                $value = self::resolve($parser, $node->get($key));
                if ($value !== null && !$value instanceof PdfNull) {
                    $own[$key] = $value;
                }
            }

            if ($isPage) {
                $pages[] = self::complete($parser, $node, $own + $item['inherited']);
                continue;
            }

            $id = spl_object_id($node);
            if (isset($visited[$id])) {
                continue;
            }
            // Keeping the node makes sure that its id is not used again.
            $visited[$id] = $node;

            $kids = self::resolve($parser, $node->get('Kids'));
            if ($kids instanceof PdfArray) {
                foreach (array_reverse($kids->getValue()) as $kid) {
                    $stack[] = ['node' => $kid, 'inherited' => $own + $item['inherited']];
                }
            }
        }

        return $pages;
    }

    /**
     * Get the content streams of a page.
     *
     * @return list<PdfStream>
     */
    public static function contentStreams(PdfParser $parser, PdfDictionary $page): array
    {
        $contents = self::resolve($parser, $page->get('Contents'));
        $streams = [];

        foreach ($contents instanceof PdfArray ? $contents->getValue() : [$contents] as $item) {
            $stream = self::resolve($parser, $item);
            if ($stream instanceof PdfStream) {
                $streams[] = $stream;
            }
        }

        return $streams;
    }

    /**
     * Follow references until a direct object is found.
     */
    public static function resolve(PdfParser $parser, ?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference; $i++) {
            if ($i === self::MAX_REFERENCE_CHAIN) {
                return null;
            }
            $object = $parser->resolveReference($object);
        }

        return $object;
    }

    /**
     * @param array<string, PdfObject> $attributes
     */
    private static function complete(PdfParser $parser, PdfDictionary $page, array $attributes): PdfDictionary
    {
        $result = clone $page;
        foreach ($attributes as $key => $value) {
            $result->set($key, $value);
        }

        foreach (self::BOXES as $key) {
            $box = self::resolve($parser, $result->get($key));
            if ($box instanceof PdfArray) {
                $values = [];
                foreach ($box->getValue() as $value) {
                    $values[] = self::resolve($parser, $value) ?? PdfNull::instance();
                }
                $result->set($key, new PdfArray($values));
            }
        }

        return $result;
    }
}
