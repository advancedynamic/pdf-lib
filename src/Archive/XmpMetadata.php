<?php

declare(strict_types=1);

namespace PdfLib\Archive;

use DateTimeInterface;
use PdfLib\Document\Metadata;

/**
 * Describes a document in XMP with the same values as its info dictionary.
 *
 * Custom entries of the info dictionary have no counterpart in the predefined
 * XMP schemas and are left out.
 *
 * @internal
 */
final class XmpMetadata
{
    private const CONFORMANCE_NAMESPACE = 'http://www.aiim.org/pdfa/ns/id/';

    private const MAX_SIZE = 4194304;

    public static function create(Metadata $metadata, PdfAConformance $conformance): string
    {
        $properties = self::property('pdfaid:part', (string) $conformance->getPart())
            . self::property('pdfaid:conformance', $conformance->getLevel())
            . self::property('dc:format', 'application/pdf')
            . self::localized('dc:title', $metadata->getTitle())
            . self::localized('dc:description', $metadata->getSubject());

        if ($metadata->getAuthor() !== null) {
            $properties .= '   <dc:creator><rdf:Seq><rdf:li>' . self::escape($metadata->getAuthor())
                . "</rdf:li></rdf:Seq></dc:creator>\n";
        }

        $modified = $metadata->getModDate() ?? $metadata->getCreationDate();
        $properties .= self::property('pdf:Keywords', $metadata->getKeywords())
            . self::property('pdf:Producer', $metadata->getProducer())
            . self::property('xmp:CreatorTool', $metadata->getCreator())
            . self::property('xmp:CreateDate', self::formatDate($metadata->getCreationDate()))
            . self::property('xmp:ModifyDate', self::formatDate($metadata->getModDate()))
            . self::property('xmp:MetadataDate', self::formatDate($modified));

        return "<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n"
            . "<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">\n"
            . " <rdf:RDF xmlns:rdf=\"http://www.w3.org/1999/02/22-rdf-syntax-ns#\">\n"
            . "  <rdf:Description rdf:about=\"\"\n"
            . "    xmlns:pdfaid=\"http://www.aiim.org/pdfa/ns/id/\"\n"
            . "    xmlns:dc=\"http://purl.org/dc/elements/1.1/\"\n"
            . "    xmlns:pdf=\"http://ns.adobe.com/pdf/1.3/\"\n"
            . "    xmlns:xmp=\"http://ns.adobe.com/xap/1.0/\">\n"
            . $properties
            . "  </rdf:Description>\n"
            . " </rdf:RDF>\n"
            . "</x:xmpmeta>\n"
            . '<?xpacket end="w"?>';
    }

    /**
     * Check if a document declares in its XMP that it conforms to PDF/A.
     */
    public static function hasConformance(string $xmp): bool
    {
        $document = self::parse($xmp);

        return $document !== null && self::findConformance($document) !== [];
    }

    /**
     * Take the declaration of PDF/A conformance out of the XMP of a document.
     *
     * @return string|null Null if the XMP cannot be read, so that it is not known
     */
    public static function removeConformance(string $xmp): ?string
    {
        $document = self::parse($xmp);
        if ($document === null) {
            return null;
        }

        $nodes = self::findConformance($document);
        if ($nodes === []) {
            return $xmp;
        }
        foreach ($nodes as $node) {
            if ($node instanceof \DOMAttr) {
                $node->ownerElement?->removeAttributeNode($node);
            } else {
                $node->parentNode?->removeChild($node);
            }
        }

        // Without the XML declaration, which would be in front of the packet header.
        $document->encoding = 'UTF-8';
        $parts = [];
        foreach ($document->childNodes as $node) {
            $parts[] = (string) $document->saveXML($node);
        }

        return implode("\n", $parts);
    }

    /**
     * @return list<\DOMNode>
     */
    private static function findConformance(\DOMDocument $document): array
    {
        $xPath = new \DOMXPath($document);
        $condition = '[namespace-uri() = "' . self::CONFORMANCE_NAMESPACE . '"]';
        $nodes = $xPath->query("//*$condition | //@*$condition");

        return $nodes === false ? [] : array_values(array_filter(
            iterator_to_array($nodes),
            static fn(mixed $node): bool => $node instanceof \DOMNode,
        ));
    }

    private static function parse(string $xmp): ?\DOMDocument
    {
        $xmp = rtrim($xmp, "\0 \t\r\n");
        if ($xmp === '' || strlen($xmp) > self::MAX_SIZE) {
            return null;
        }

        $document = new \DOMDocument();
        $isXml = $document->loadXML($xmp, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        // XMP has no document type. Entities in one could expand to a huge size.
        return $isXml && $document->doctype === null ? $document : null;
    }

    private static function property(string $name, ?string $value): string
    {
        return $value === null ? '' : "   <$name>" . self::escape($value) . "</$name>\n";
    }

    private static function localized(string $name, ?string $value): string
    {
        return $value === null ? '' : "   <$name><rdf:Alt><rdf:li xml:lang=\"x-default\">" . self::escape($value)
            . "</rdf:li></rdf:Alt></$name>\n";
    }

    private static function formatDate(?DateTimeInterface $date): ?string
    {
        return $date?->format('Y-m-d\TH:i:sP');
    }

    private static function escape(string $value): string
    {
        // Leaving such characters out would make XMP differ from the info dictionary.
        if (preg_match('/^[\t\n\r\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*$/Du', $value) !== 1) {
            throw new PdfAException('Document metadata contains characters that are not allowed in XML');
        }

        // A parser would turn a plain carriage return into a line feed.
        return str_replace("\r", '&#13;', htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
    }
}
