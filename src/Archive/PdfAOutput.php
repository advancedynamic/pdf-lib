<?php

declare(strict_types=1);

namespace PdfLib\Archive;

use PdfLib\Document\DocumentExtension;
use PdfLib\Document\Metadata;
use PdfLib\Form\TextString;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Writer\PdfWriter;

/**
 * Adds the metadata and the output intent that make a document PDF/A.
 *
 * @internal
 */
final class PdfAOutput implements DocumentExtension
{
    public function __construct(
        private readonly PdfAConformance $conformance,
        private readonly Metadata $metadata,
    ) {}

    public function extend(PdfWriter $writer, PdfDictionary $catalog, array $pages, array $references): void
    {
        if ($pages === []) {
            throw new PdfAException('A PDF/A document needs at least one page');
        }
        foreach ($pages as $index => $page) {
            if ($page->getSourceParser() !== null) {
                throw new PdfAException(
                    'Page ' . ($index + 1) . ' comes from an existing PDF. Only documents created with this library'
                    . ' can be written as PDF/A; existing files are not converted',
                );
            }
        }
        if ($catalog->has('AcroForm')) {
            throw new PdfAException('Form fields are not supported in PDF/A, because their fonts are not embedded');
        }

        $catalog->set('Metadata', $writer->addObject(PdfStream::fromData(
            XmpMetadata::create($this->metadata, $this->conformance),
            new PdfDictionary(['Type' => PdfName::create('Metadata'), 'Subtype' => PdfName::create('XML')]),
        )));

        $profile = $writer->getStreamWriter()->createStream(
            SrgbProfile::create(),
            new PdfDictionary(['N' => PdfNumber::int(3)]),
        );
        $catalog->set('OutputIntents', new PdfArray([$writer->addObject(new PdfDictionary([
            'Type' => PdfName::create('OutputIntent'),
            'S' => PdfName::create('GTS_PDFA1'),
            'OutputConditionIdentifier' => TextString::encode(SrgbProfile::NAME),
            'Info' => TextString::encode(SrgbProfile::NAME),
            'RegistryName' => TextString::encode('http://www.color.org'),
            'DestOutputProfile' => $writer->addObject($profile),
        ]))]));
    }
}
