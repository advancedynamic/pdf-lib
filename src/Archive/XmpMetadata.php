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

    private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
    private const MEDIA_MANAGEMENT = 'http://ns.adobe.com/xap/1.0/mm/';

    /** Entries of the info dictionary by the XMP property with the same meaning */
    public const INFO_KEYS = [
        'http://purl.org/dc/elements/1.1/ title' => 'Title',
        'http://purl.org/dc/elements/1.1/ creator' => 'Author',
        'http://purl.org/dc/elements/1.1/ description' => 'Subject',
        'http://ns.adobe.com/pdf/1.3/ Keywords' => 'Keywords',
        'http://ns.adobe.com/pdf/1.3/ Producer' => 'Producer',
        'http://ns.adobe.com/xap/1.0/ CreatorTool' => 'Creator',
    ];

    /** Properties that say nothing about the content */
    private const TECHNICAL = [
        'http://purl.org/dc/elements/1.1/ format',
        'http://ns.adobe.com/xap/1.0/ CreateDate',
        'http://ns.adobe.com/xap/1.0/ ModifyDate',
        'http://ns.adobe.com/xap/1.0/ MetadataDate',
    ];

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
     * Check if XMP says the same as before, except for dates and identifiers.
     *
     * It may also repeat what the info dictionary says.
     *
     * @param string|null $before Null if there was none
     * @param array<string, string|null> $info Texts of the info dictionary by key
     */
    public static function isUpdate(?string $before, string $after, array $info): bool
    {
        $old = $before === null ? [] : self::getProperties($before);
        $new = self::getProperties($after);
        if ($old === null || $new === null || array_diff_key($old, $new) !== []) {
            return false;
        }
        foreach ($new as $name => $value) {
            $text = $info[self::INFO_KEYS[$name] ?? ''] ?? null;
            if ($value !== ($old[$name] ?? null) && ($text === null || $value !== self::collapse($text))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the text of all properties that matter.
     *
     * @return array<string, string>|null By namespace and name; null if the XMP cannot be read
     */
    private static function getProperties(string $xmp): ?array
    {
        $document = self::parse($xmp);
        if ($document === null) {
            return null;
        }

        $result = [];
        $nodes = (new \DOMXPath($document))->query(
            '//*[local-name() = "Description" and namespace-uri() = "' . self::RDF . '"]/*'
            . ' | //*[local-name() = "Description" and namespace-uri() = "' . self::RDF . '"]/@*',
        );
        foreach ($nodes === false ? [] : $nodes as $node) {
            if (!$node instanceof \DOMNode) {
                continue;
            }
            $name = "$node->namespaceURI $node->localName";
            if (in_array($node->namespaceURI, [self::RDF, self::MEDIA_MANAGEMENT], true)
                || in_array($name, self::TECHNICAL, true)) {
                continue;
            }
            if (isset($result[$name])) {
                return null;
            }
            $result[$name] = self::collapse($node->textContent);
        }

        return $result;
    }

    private static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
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
