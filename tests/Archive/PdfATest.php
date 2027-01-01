<?php

declare(strict_types=1);

namespace PdfLib\Tests\Archive;

use PdfLib\Archive\Attachment;
use PdfLib\Archive\AttachmentRelationship;
use PdfLib\Archive\PdfAChecker;
use PdfLib\Archive\PdfAConformance;
use PdfLib\Archive\PdfAException;
use PdfLib\Archive\SrgbProfile;
use PdfLib\Archive\XmpMetadata;
use PdfLib\Color\CmykColor;
use PdfLib\Color\RgbColor;
use PdfLib\Content\Image\Image;
use PdfLib\Content\Table\Table;
use PdfLib\Content\Text\TextStyle;
use PdfLib\Document\PdfDocument;
use PdfLib\Font\TrueTypeFont;
use PdfLib\Manipulation\Stamper;
use PdfLib\Page\Page;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\Aes128Handler;
use PdfLib\Tests\Editing\EditingTestCase;
use PdfLib\Tests\Font\FontBuilder;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Writer\PdfWriter;
use PHPUnit\Framework\Attributes\DataProvider;

final class PdfATest extends EditingTestCase
{
    use QpdfAssertions;
    use VeraPdfAssertions;

    private static function font(): TrueTypeFont
    {
        // Composite and unused glyphs do not matter here.
        return TrueTypeFont::fromString((new FontBuilder())->build());
    }

    private static function createDocument(?PdfAConformance $conformance = PdfAConformance::PdfA2b): PdfDocument
    {
        $document = PdfDocument::create()->setTitle('Test')->addPage()->setPdfA($conformance);
        self::pageOf($document)->setFont(self::font(), 12)->addText('A A', 50, 700);

        return $document;
    }

    private static function pageOf(PdfDocument $document): Page
    {
        return $document->getPage(0) ?? throw new \LogicException('No page');
    }

    private static function createRichDocument(PdfAConformance $conformance): PdfDocument
    {
        $document = self::createDocument($conformance);
        $page = self::pageOf($document);
        $document->setTitle("Ж <b> & \"q\"")->setAuthor('Siti')->setSubject('S')->setKeywords('a, b')->setCreator('C');

        $content = $document->enableTagging('id');
        $content->addHeading($page, 1, 'A', 50, 780, 0, new TextStyle(self::font(), 20, new RgbColor(0.1, 0.2, 0.5)));
        $content->addParagraph($page, 'A AA A Ж', 50, 740, 30);
        $content->addTable($page, Table::create()->setPosition(50, 500)->setWidth(300)->setFont(self::font())
            ->addHeaderRow(['A', 'AA'])->addRow(['A A', '']));
        $image = Image::fromPngData(self::createTransparentPng());
        $content->addFigure($page, $image, 'Kotak', 50, 300, 40);
        $content->addElement('P')->addContent(
            $page,
            static fn(Page $page) => $page->addText('A', 50, 250, ['opacity' => 0.5]),
        );
        $page->drawBehind(static fn(Page $page) => $page->addRectangle(40, 290, 90, 90, [
            'fill' => true,
            'fillColor' => [0.9, 0.9, 1.0],
        ]));

        return $document;
    }

    private static function createTransparentPng(): string
    {
        $row = "\0" . str_repeat("\x20\x40\x80\x60", 2);
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data
            . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNC5', 2, 2, 8, 6, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress($row . $row)) . $chunk('IEND', '');
    }

    public function testVeraPdfAcceptsTheOutput(): void
    {
        $control = self::createRichDocument(PdfAConformance::PdfA2b)->setPdfA(null)->render();
        $files2b = [
            'plain' => self::createDocument()->render(),
            'rich' => self::createRichDocument(PdfAConformance::PdfA2b)->render(),
            'uncompressed' => self::createRichDocument(PdfAConformance::PdfA2b)->setCompression(false)->render(),
        ];
        $files3b = [
            'attachments' => self::createRichDocument(PdfAConformance::PdfA3b)
                ->attachFile(Attachment::fromString(
                    'faktur-é.xml',
                    '<a/>',
                    'text/xml',
                    AttachmentRelationship::Alternative,
                    'Ж',
                    new \DateTimeImmutable('2026-01-02'),
                ))
                ->attachFile(Attachment::fromString('123', '', 'application/octet-stream'))
                ->render(),
        ];

        foreach ($files2b + $files3b as $file) {
            self::assertQpdfAccepts($file);
        }

        $verdicts = self::validate('2b', $files2b + ['control' => $control]);
        if ($verdicts === null) {
            self::markTestSkipped('veraPDF is not installed');
        }
        self::assertSame(['plain' => true, 'rich' => true, 'uncompressed' => true, 'control' => false], $verdicts);
        self::assertSame(['attachments' => true], self::validate('3b', $files3b));
    }

    public function testMetadataIsTheSameInXmpAndInfo(): void
    {
        $document = self::createDocument()
            ->setTitle("Ж <b> & \"q\" ]]>\r\n")
            ->setAuthor("Siti O'Neil")
            ->setSubject('Ünï')
            ->setKeywords('a; b')
            ->setCreator('C & D');
        $document->getMetadata()
            ->setCreationDate(new \DateTimeImmutable('2026-05-06 07:08:09+07:00'))
            ->setModDate(new \DateTimeImmutable('2026-06-07 08:09:10-03:30'))
            ->setCustom('Extra', 'x');

        $parser = PdfParser::parseString($document->render());
        $stream = self::find($parser, $parser->getCatalog(), 'Metadata');
        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertSame([], $stream->getFilters());

        $xml = new \DOMDocument();
        self::assertTrue($xml->loadXML($stream->getData()));
        $xpath = new \DOMXPath($xml);
        $xpath->registerNamespace('rdf', 'http://www.w3.org/1999/02/22-rdf-syntax-ns#');
        $xpath->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $xpath->registerNamespace('pdf', 'http://ns.adobe.com/pdf/1.3/');
        $xpath->registerNamespace('xmp', 'http://ns.adobe.com/xap/1.0/');
        $xpath->registerNamespace('pdfaid', 'http://www.aiim.org/pdfa/ns/id/');

        $info = PdfDocument::loadFromString($document->render())->getMetadata();
        self::assertSame("Ж <b> & \"q\" ]]>\r\n", $info->getTitle());
        $expected = [
            '//dc:title/rdf:Alt/rdf:li[@xml:lang="x-default"]' => $info->getTitle(),
            '//dc:creator/rdf:Seq/rdf:li' => $info->getAuthor(),
            '//dc:description/rdf:Alt/rdf:li' => $info->getSubject(),
            '//pdf:Keywords' => $info->getKeywords(),
            '//pdf:Producer' => $info->getProducer(),
            '//xmp:CreatorTool' => $info->getCreator(),
            '//xmp:CreateDate' => $info->getCreationDate()?->format('Y-m-d\TH:i:sP'),
            '//xmp:ModifyDate' => '2026-06-07T08:09:10-03:30',
            '//pdfaid:part' => '2',
            '//pdfaid:conformance' => 'B',
        ];
        foreach ($expected as $path => $value) {
            self::assertSame($value, $xpath->evaluate("string($path)"), $path);
        }
    }

    public function testMetadataThatXmlCannotHoldIsRefused(): void
    {
        $this->expectException(PdfAException::class);
        $this->expectExceptionMessage('not allowed in XML');
        self::createDocument()->setTitle("a\x01b")->render();
    }

    public function testOutputIntentHasAValidProfile(): void
    {
        $parser = PdfParser::parseString(self::createDocument()->render());
        self::assertSame('GTS_PDFA1', self::catalog($parser, 'OutputIntents/0/S'));
        self::assertNotNull($parser->getTrailer()?->get('ID'));
        $stream = self::find($parser, $parser->getCatalog(), 'OutputIntents/0/DestOutputProfile');
        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertSame(3, self::look($parser, $stream->get('N')));

        $profile = $parser->decodeStream($stream);
        self::assertSame(SrgbProfile::create(), $profile);
        self::assertSame(pack('N', strlen($profile)), substr($profile, 0, 4));
        self::assertSame('mntrRGB XYZ ', substr($profile, 12, 12));
        self::assertSame('acsp', substr($profile, 36, 4));

        $tags = [];
        for ($i = 0, $position = 132; $i < ord($profile[131]); $i++, $position += 12) {
            /** @var array{offset: int, size: int} $entry */
            $entry = unpack('Noffset/Nsize', $profile, $position + 4);
            self::assertSame(0, $entry['offset'] % 4);
            self::assertLessThanOrEqual(strlen($profile), $entry['offset'] + $entry['size']);
            $tags[substr($profile, $position, 4)] = substr($profile, $entry['offset'], $entry['size']);
        }

        // White is the sum of the primaries.
        $numbers = static function (string $tag): array {
            /** @var array<int, int> $values */
            $values = unpack('N3', $tag, 8);
            return array_values(array_map(static fn(int $value): float => $value / 65536, $values));
        };
        foreach ($numbers($tags['wtpt']) as $i => $white) {
            $sum = $numbers($tags['rXYZ'])[$i] + $numbers($tags['gXYZ'])[$i] + $numbers($tags['bXYZ'])[$i];
            self::assertEqualsWithDelta($white, $sum, 0.0005);
        }

        // sRGB 50 % is 21.4 % linear light.
        /** @var array<int, int> $curve */
        $curve = unpack('n*', $tags['rTRC'], 12);
        self::assertCount(1024, $curve);
        self::assertSame([0, 65535], [$curve[1], $curve[1024]]);
        self::assertEqualsWithDelta(0.214, $curve[512] / 65535, 0.001);
    }

    public function testOrdinaryDocumentsAreNotChanged(): void
    {
        $parser = PdfParser::parseString(self::createDocument(null)->render());

        self::assertSame(['Pages', 'Type'], self::catalog($parser));
        self::assertSame('1.7', $parser->getVersion());
    }

    /**
     * @return array<string, array{string, \Closure(PdfDocument, Page): mixed}>
     */
    public static function provideForbiddenContent(): array
    {
        $raw = static fn(string $content): \Closure
            => static fn(PdfDocument $document, Page $page) => $page->getContentStream()->raw($content);

        return [
            'standard font' => ['Helvetica is not embedded', static fn(PdfDocument $document, Page $page)
                => $page->addText('A', 0, 0, new TextStyle())],
            'standard font behind' => ['Helvetica is not embedded', static fn(PdfDocument $document, Page $page)
                => $page->drawBehind(static fn(Page $page) => $page->addText('A', 0, 0, new TextStyle()))],
            'standard font in a table' => ['not embedded', static fn(PdfDocument $document, Page $page)
                => Table::create()->setPosition(0, 100)->addRow(['A'])->render($page)],
            'missing glyph' => ['missing from its font', static fn(PdfDocument $document, Page $page)
                => $page->addText('Z', 0, 0)],
            'CMYK color' => ['does not allow CMYK', static fn(PdfDocument $document, Page $page)
                => $page->setFillColor(new CmykColor(0, 1, 0, 0))->addText('A', 0, 0)],
            'CMYK image' => ['does not allow CMYK', static fn(PdfDocument $document, Page $page)
                => $page->drawImage(Image::fromRawData('1234', 1, 1, Image::COLORSPACE_CMYK), 0, 0)],
            'CMYK image after others' => ['does not allow CMYK', static function (PdfDocument $document, Page $page): void {
                for ($i = 0; $i < 30; $i++) {
                    $page->drawImage(Image::fromRawData(chr($i), 1, 1, Image::COLORSPACE_GRAY), 0, 0);
                }
                $page->drawImage(Image::fromRawData('1234', 1, 1, Image::COLORSPACE_CMYK), 0, 0);
            }],
            'form field' => ['Form fields are not supported', static fn(PdfDocument $document, Page $page)
                => $document->addTextField('a')->setPosition(1, 1)->setSize(50, 20)],
            'attachment' => ['PDF/A-2 cannot have attachments', static fn(PdfDocument $document, Page $page)
                => $document->attachFile(Attachment::fromString('a', 'b', 'text/plain'))],
            'version' => ['from 1.0 to 1.7', static fn(PdfDocument $document, Page $page)
                => $document->setVersion('2.0')],
            'page size' => ['3 to 14400 units', static fn(PdfDocument $document, Page $page)
                => $page->setMediaBox(\PdfLib\Page\PageBox::create(20000, 100))],
            'loaded page' => ['comes from an existing PDF', static fn(PdfDocument $document, Page $page)
                => $document->merge(PdfDocument::loadFromString(self::document(['q Q'])))],
            'unknown operator' => ['unknown operator: XX', $raw('XX')],
            'nested states' => ['28 levels', $raw(str_repeat("q\n", 29))],
            'inline image' => ['Inline images', $raw('BI /W 1 /H 1 /BPC 8 /CS /G ID x EI')],
            'undefined resource' => ['not defined', $raw('/Nothing Do')],
            'CMYK color space' => ['does not allow CMYK', $raw('/DeviceCMYK cs 0 0 0 1 sc')],
            'rendering intent' => ['unknown rendering intent', $raw('/Nonsense ri')],
            'exponent' => ['malformed number', $raw('1e5 w')],
            'two signs' => ['malformed number', $raw('[--5] 0 d')],
            'large number' => ['too large', $raw('99999999999 w')],
            'font in raw resources' => ['Times-Roman is not embedded', static fn(PdfDocument $document, Page $page)
                => $page->setResources(new PdfDictionary(['Font' => new PdfDictionary(['X' => new PdfDictionary([
                    'Type' => PdfName::create('Font'),
                    'Subtype' => PdfName::create('Type1'),
                    'BaseFont' => PdfName::create('Times-Roman'),
                ])])]))],
            'raw stream' => ['unknown operator: YY', static fn(PdfDocument $document, Page $page)
                => $page->addContentStream(PdfStream::fromData('YY'))],
        ];
    }

    /**
     * @param \Closure(PdfDocument, Page): mixed $change
     */
    #[DataProvider('provideForbiddenContent')]
    public function testForbiddenContentIsRefused(string $message, \Closure $change): void
    {
        $document = self::createDocument();
        $change($document, self::pageOf($document));

        try {
            $document->render();
            self::fail('Nothing was thrown');
        } catch (PdfAException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }

        // The same content is fine without PDF/A.
        self::assertStringStartsWith('%PDF-', $document->setPdfA(null)->render());
    }

    public function testChangedDocumentsDoNotClaimConformance(): void
    {
        $original = self::createDocument()->setAuthor('Siti & Budi')->render();
        $claim = 'http://www.aiim.org/pdfa/ns/id/';
        $metadata = static function (string $pdf): ?string {
            $parser = PdfParser::parseString($pdf);
            $stream = self::find($parser, $parser->getCatalog(), 'Metadata');

            return $stream instanceof PdfStream ? $parser->decodeStream($stream) : null;
        };
        self::assertStringContainsString($claim, (string) $metadata($original));
        self::assertStringContainsString($claim, (string) $metadata(PdfDocument::loadFromString($original)->render()));

        $stamped = (new Stamper())->loadContent($original)->addFooter('x')->apply()->render();
        $xmp = (string) $metadata($stamped);
        self::assertStringNotContainsString('pdfaid:part', $xmp);
        self::assertStringContainsString('Siti &amp; Budi', $xmp);
        self::assertStringStartsWith('<?xpacket begin=', $xmp);
        self::assertSame(1, substr_count($stamped, '/Subtype /XML'), 'The old metadata is gone');
        self::assertNotFalse(simplexml_load_string($xmp));

        $withPage = PdfDocument::loadFromString($original)->addPage()->render();
        self::assertStringNotContainsString('pdfaid:part', (string) $metadata($withPage));

        // As attributes, which other programs prefer.
        $attributes = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description xmlns:a="' . $claim . '" a:part="2" a:conformance="B" rdf:about=""/></rdf:RDF></x:xmpmeta>';
        self::assertTrue(XmpMetadata::hasConformance($attributes));
        $removed = (string) XmpMetadata::removeConformance($attributes);
        self::assertStringNotContainsString('a:part', $removed);
        self::assertFalse(XmpMetadata::hasConformance($removed));
        self::assertNull(XmpMetadata::removeConformance('<!DOCTYPE a [<!ENTITY b "c">]><a>&b;</a>'));

        // Metadata that cannot be read is not kept.
        $unreadable = self::document(['q Q'], [50 => PdfBuilder::stream('<x', '/Type /Metadata')], '/Metadata 50 0 R');
        self::assertNull($metadata(PdfDocument::loadFromString($unreadable)->addPage()->render()));
    }

    public function testEmptyAndLoadedDocumentsAreRefused(): void
    {
        foreach ([
            'at least one page' => PdfDocument::create(),
            'existing files are not converted' => PdfDocument::loadFromString(self::document(['q Q'])),
        ] as $message => $document) {
            try {
                $document->setPdfA(PdfAConformance::PdfA2b)->render();
                self::fail('Nothing was thrown');
            } catch (PdfAException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testEncryptedLoadedDocumentIsNotReturnedAsItIs(): void
    {
        $this->expectException(PdfAException::class);
        PdfDocument::loadFromString(self::encryptedDocument())->setPdfA(PdfAConformance::PdfA2b)->render();
    }

    public function testEncryptionIsRefused(): void
    {
        $writer = new PdfWriter();
        $writer->setEncryption(new Aes128Handler(), str_repeat('k', 16));

        $this->expectException(PdfAException::class);
        $this->expectExceptionMessage('cannot be encrypted');
        (new PdfAChecker($writer))->check();
    }

    public function testTransparencyGroupWithCmykIsRefused(): void
    {
        $writer = new PdfWriter();
        $group = new PdfDictionary([
            'S' => PdfName::create('Transparency'),
            'CS' => PdfName::create('DeviceRGB'),
        ]);
        $form = $writer->addObject(PdfStream::fromData('q Q', new PdfDictionary([
            'Subtype' => PdfName::create('Form'),
            'BBox' => PdfArray::fromValues([0, 0, 1, 1]),
            'Group' => $group,
        ])));
        $writer->addObject(new PdfDictionary([
            'Type' => PdfName::create('Page'),
            'Resources' => new PdfDictionary(['XObject' => new PdfDictionary(['X' => $form])]),
            'Contents' => $writer->addObject(PdfStream::fromData('/X Do')),
        ]));
        (new PdfAChecker($writer))->check();

        $group->set('CS', PdfName::create('DeviceCMYK'));
        $this->expectException(PdfAException::class);
        $this->expectExceptionMessage('does not allow CMYK');
        (new PdfAChecker($writer))->check();
    }

    public function testCheckEndsOnResourcesThatContainThemselves(): void
    {
        $writer = new PdfWriter();
        $form = $writer->reserveObject();
        $resources = new PdfDictionary(['XObject' => new PdfDictionary(['X' => $form])]);
        $writer->setObject($form, PdfStream::fromData('/X Do', new PdfDictionary([
            'Subtype' => PdfName::create('Form'),
            'Resources' => $resources,
        ])));
        $writer->addObject(new PdfDictionary([
            'Type' => PdfName::create('Page'),
            'Resources' => $resources,
            'Contents' => $writer->addObject(PdfStream::fromData('/X Do')),
        ]));

        (new PdfAChecker($writer))->check();
        $this->addToAssertionCount(1);
    }
}
