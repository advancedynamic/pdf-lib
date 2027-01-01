<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Page\PageTree;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;

/**
 * Reads the name trees of a parsed document.
 *
 * @internal
 */
final class NameTree
{
    /**
     * Get all entries of a tree in the /Names dictionary.
     *
     * @return array<string, PdfObject> Values by name; PHP makes numeric names integer keys
     */
    public static function read(PdfParser $parser, string $category): array
    {
        $names = PageTree::resolve($parser, $parser->getCatalog()?->get('Names'));
        $stack = [$names instanceof PdfDictionary ? $names->get($category) : null];
        $visited = [];
        $entries = [];

        while ($stack !== []) {
            $node = PageTree::resolve($parser, array_pop($stack));
            if (!$node instanceof PdfDictionary || isset($visited[spl_object_id($node)])) {
                continue;
            }
            $visited[spl_object_id($node)] = $node;

            $pairs = PageTree::resolve($parser, $node->get('Names'));
            if ($pairs instanceof PdfArray) {
                foreach (array_chunk($pairs->getValue(), 2) as $pair) {
                    $name = PageTree::resolve($parser, $pair[0]);
                    if ($name instanceof PdfString && isset($pair[1]) && !$pair[1] instanceof PdfNull) {
                        $entries[$name->getValue()] ??= $pair[1];
                    }
                }
            }

            $kids = PageTree::resolve($parser, $node->get('Kids'));
            if ($kids instanceof PdfArray) {
                array_push($stack, ...array_reverse($kids->getValue()));
            }
        }

        return $entries;
    }

    /**
     * Get all named destinations, including the PDF 1.1 form in the catalog.
     *
     * @return array<string, PdfArray> Explicit destinations by name
     */
    public static function readDestinations(PdfParser $parser): array
    {
        $values = self::read($parser, 'Dests');
        $dictionary = PageTree::resolve($parser, $parser->getCatalog()?->get('Dests'));
        if ($dictionary instanceof PdfDictionary) {
            $values += $dictionary->getValue();
        }

        $destinations = [];
        foreach ($values as $name => $value) {
            $value = PageTree::resolve($parser, $value);
            if ($value instanceof PdfDictionary) {
                $value = PageTree::resolve($parser, $value->get('D'));
            }
            if ($value instanceof PdfArray) {
                $destinations[$name] = $value;
            }
        }

        return $destinations;
    }
}
