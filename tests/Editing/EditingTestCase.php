<?php

declare(strict_types=1);

namespace PdfLib\Tests\Editing;

use PdfLib\Page\PageTree;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\Encryptor;
use PdfLib\Tests\Support\PdfBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Helpers to look into generated files.
 */
abstract class EditingTestCase extends TestCase
{
    protected const HELVETICA = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';

    /**
     * Get the value at a path such as "AcroForm/Fields/0/T" below an object, as
     * plain PHP value: names and strings as string, and null if there is none.
     */
    protected static function look(PdfParser $parser, ?PdfObject $object, string $path = ''): mixed
    {
        $object = self::find($parser, $object, $path);

        return match (true) {
            $object instanceof PdfName, $object instanceof PdfString, $object instanceof PdfNumber => $object->getValue(),
            $object instanceof PdfArray => array_map(
                static fn(PdfObject $item): mixed => self::look($parser, $item),
                $object->getValue(),
            ),
            $object instanceof PdfDictionary => array_map(strval(...), array_keys($object->getValue())),
            default => $object?->getValue(),
        };
    }

    protected static function find(PdfParser $parser, ?PdfObject $object, string $path): ?PdfObject
    {
        $object = PageTree::resolve($parser, $object);
        foreach ($path === '' ? [] : explode('/', $path) as $key) {
            $object = PageTree::resolve($parser, match (true) {
                $object instanceof PdfDictionary => $object->get($key),
                $object instanceof PdfArray => $object->get((int) $key),
                default => null,
            });
        }

        return $object;
    }

    protected static function catalog(PdfParser $parser, string $path = ''): mixed
    {
        return self::look($parser, $parser->getCatalog(), $path);
    }

    /**
     * @param int $index Zero-based page index
     */
    protected static function page(PdfParser $parser, int $index, string $path = ''): mixed
    {
        return self::look($parser, $parser->getPage($index), $path);
    }

    /**
     * Get the first group of a pattern that must match.
     */
    protected static function match(string $pattern, string $subject, int $group = 1): string
    {
        self::assertMatchesRegularExpression($pattern, $subject);
        preg_match($pattern, $subject, $match);

        return $match[$group] ?? '';
    }

    /**
     * Get the object number behind a reference.
     */
    protected static function number(?PdfObject $reference): int
    {
        self::assertInstanceOf(PdfReference::class, $reference);

        return $reference->getObjectNumber();
    }

    /**
     * Build a document with one page for each given content.
     *
     * Pages are the objects 11, 12 and so on, their contents 101, 102 and so on.
     *
     * @param list<string> $contents
     * @param array<int, string> $objects More objects, which also replace the generated ones
     */
    protected static function document(array $contents, array $objects = [], string $catalog = '', string $trailer = ''): string
    {
        $kids = '';
        $generated = [];
        foreach ($contents as $i => $content) {
            $kids .= (11 + $i) . ' 0 R ';
            $generated[11 + $i] = '<< /Type /Page /Parent 2 0 R /Contents ' . (101 + $i) . ' 0 R >>';
            $generated[101 + $i] = PdfBuilder::stream($content);
        }
        $generated[1] = "<< /Type /Catalog /Pages 2 0 R $catalog >>";
        $generated[2] = "<< /Type /Pages /Kids [$kids] /Count " . count($contents)
            . ' /MediaBox [0 0 300 400] /Resources << /Font << /F1 3 0 R >> >> >>';
        $generated[3] = self::HELVETICA;

        return PdfBuilder::withTable($objects + $generated, $trailer);
    }

    /**
     * Build an encrypted file.
     */
    protected static function encryptedDocument(string $userPassword = ''): string
    {
        return (new Encryptor())
            ->loadContent(self::document(['(secret) Tj']))
            ->setPasswords($userPassword, 'owner')
            ->encryptToString();
    }
}
