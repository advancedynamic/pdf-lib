<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Pdf;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Writer\IncrementalWriter;

/**
 * Adds validation data to the document security store (ISO 32000-2, 12.8.4.3).
 *
 * Data that is already there is kept and not stored twice.
 *
 * @internal
 */
final class ValidationDataWriter
{
    /**
     * Names of the same arrays in a VRI dictionary.
     */
    private const VRI_KEYS = ['Certs' => 'Cert', 'OCSPs' => 'OCSP', 'CRLs' => 'CRL'];

    /**
     * @param array{Certs: array<int, string>, OCSPs: array<int, string>, CRLs: array<int, string>, VRI: array<string, array{Certs: array<int, int>, OCSPs: array<int, int>, CRLs: array<int, int>}>} $data Result of LtvValidator::buildDss()
     */
    public static function append(string $pdf, array $data): string
    {
        $writer = IncrementalWriter::fromString($pdf);
        $document = new SignedDocument($writer->getParser());
        $catalog = clone $document->getCatalog();
        $current = $catalog->get('DSS');
        $dss = clone ($document->getDictionary($current) ?? new PdfDictionary());

        $references = [];
        foreach (array_keys(self::VRI_KEYS) as $key) {
            $known = $all = [];
            foreach ($document->getValidationData($key) as $item) {
                $known[hash('sha256', $item['data'])] = $item['reference'];
                $all[] = $item['reference'];
            }

            $references[$key] = [];
            foreach ($data[$key] as $index => $bytes) {
                $hash = hash('sha256', $bytes);
                if (!isset($known[$hash])) {
                    $known[$hash] = $writer->addObject(PdfStream::fromData($bytes));
                    $all[] = $known[$hash];
                }
                $references[$key][$index] = $known[$hash];
            }
            if ($all !== []) {
                $dss->set($key, new PdfArray($all));
            }
        }

        $related = clone ($document->getDictionary($dss->get('VRI')) ?? new PdfDictionary());
        foreach ($data['VRI'] as $signature => $indexes) {
            $entry = new PdfDictionary();
            $entry->set('Type', PdfName::create('VRI'));
            foreach (self::VRI_KEYS as $key => $name) {
                $items = array_map(static fn(int $index): PdfReference => $references[$key][$index], $indexes[$key]);
                if ($items !== []) {
                    $entry->set($name, new PdfArray(array_values($items)));
                }
            }
            $related->set($signature, $writer->addObject($entry));
        }
        if (!$related->isEmpty()) {
            $dss->set('VRI', $related);
        }

        $dss->set('Type', PdfName::create('DSS'));
        if ($current instanceof PdfReference) {
            $writer->updateObject($current, $dss);
        } else {
            $catalog->set('DSS', $writer->addObject($dss));
            $writer->updateObject($writer->getRootReference(), $catalog);
        }

        return $writer->write();
    }
}
