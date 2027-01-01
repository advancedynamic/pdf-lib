<?php

declare(strict_types=1);

namespace PdfLib\Archive;

use PdfLib\Document\DocumentExtension;
use PdfLib\Document\Metadata;
use PdfLib\Exception\WriteException;
use PdfLib\Form\TextString;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Writer\PdfWriter;

/**
 * Writes attachments and adds them to those that the document already has.
 *
 * @internal
 */
final class AttachmentWriter implements DocumentExtension
{
    /**
     * @param list<Attachment> $attachments
     */
    public function __construct(private readonly array $attachments) {}

    public function extend(PdfWriter $writer, PdfDictionary $catalog, array $pages, array $references): void
    {
        $names = self::resolve($writer, $catalog->get('Names'));
        // New dictionaries, because the old ones may be shared.
        $names = new PdfDictionary($names instanceof PdfDictionary ? $names->getValue() : []);
        $entries = self::readNameTree($writer, $names->get('EmbeddedFiles'));
        $associated = self::resolve($writer, $catalog->get('AF'));
        $associated = $associated instanceof PdfArray ? array_values($associated->getValue()) : [];

        foreach ($this->attachments as $attachment) {
            $key = TextString::encode($attachment->getName())->getValue();
            foreach ($entries as [$existing]) {
                if ($existing === $key) {
                    throw new WriteException('The document has two attachments named ' . $attachment->getName());
                }
            }
            $reference = self::write($writer, $attachment);
            $entries[] = [$key, $reference];
            $associated[] = $reference;
        }

        usort($entries, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));
        $pairs = [];
        foreach ($entries as [$key, $value]) {
            $pairs[] = PdfString::hex($key);
            $pairs[] = $value;
        }

        $names->set('EmbeddedFiles', new PdfDictionary(['Names' => new PdfArray($pairs)]));
        $catalog->set('Names', $names);
        $catalog->set('AF', new PdfArray($associated));
    }

    private static function write(PdfWriter $writer, Attachment $attachment): PdfReference
    {
        $data = $attachment->getData();
        $parameters = new PdfDictionary([
            'Size' => PdfNumber::int(strlen($data)),
            'CheckSum' => PdfString::hex(md5($data, true)),
        ]);
        $date = $attachment->getModificationDate();
        if ($date !== null) {
            $parameters->set('ModDate', PdfString::literal(Metadata::formatPdfDate($date)));
        }

        $file = $writer->addObject($writer->getStreamWriter()->createStream($data, new PdfDictionary([
            'Type' => PdfName::create('EmbeddedFile'),
            'Subtype' => PdfName::create($attachment->getMimeType()),
            'Params' => $parameters,
        ])));

        $name = TextString::encode($attachment->getName());
        $specification = new PdfDictionary([
            'Type' => PdfName::create('Filespec'),
            'F' => $name,
            'UF' => $name,
            'EF' => new PdfDictionary(['F' => $file, 'UF' => $file]),
            'AFRelationship' => PdfName::create($attachment->getRelationship()->value),
        ]);
        if ($attachment->getDescription() !== null) {
            $specification->set('Desc', TextString::encode($attachment->getDescription()));
        }

        return $writer->addObject($specification);
    }

    /**
     * Read a name tree that was copied from a loaded file and may be malformed.
     *
     * @return list<array{string, PdfObject}>
     */
    private static function readNameTree(PdfWriter $writer, ?PdfObject $root): array
    {
        $entries = [];
        $stack = [$root];
        $visited = [];

        while ($stack !== []) {
            $node = self::resolve($writer, array_pop($stack));
            if (!$node instanceof PdfDictionary || isset($visited[spl_object_id($node)])) {
                continue;
            }
            $visited[spl_object_id($node)] = true;

            $pairs = self::resolve($writer, $node->get('Names'));
            foreach ($pairs instanceof PdfArray ? array_chunk($pairs->getValue(), 2) : [] as $pair) {
                $key = self::resolve($writer, $pair[0]);
                if ($key instanceof PdfString && isset($pair[1])) {
                    $entries[] = [$key->getValue(), $pair[1]];
                }
            }

            $kids = self::resolve($writer, $node->get('Kids'));
            foreach ($kids instanceof PdfArray ? array_reverse($kids->getValue()) : [] as $kid) {
                $stack[] = $kid;
            }
        }

        return $entries;
    }

    private static function resolve(PdfWriter $writer, ?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference && $i < 32; $i++) {
            $object = $writer->getObject($object->getObjectNumber());
        }

        return $object;
    }
}
