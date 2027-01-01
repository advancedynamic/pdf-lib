<?php

declare(strict_types=1);

namespace PdfLib\Import;

use DOMDocument;
use PdfLib\Content\Image\Image;
use PdfLib\Html\ConversionException;
use PdfLib\Html\ImageLoader;
use XMLReader;
use ZipArchive;

/**
 * Reads the parts of an Office file within limits.
 *
 * XML with a DOCTYPE is refused. Office never writes one, and entities in it
 * could expand to any size or point to local files.
 *
 * @internal
 */
final class OfficePackage
{
    public const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE_RELATIONSHIPS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const XML_OPTIONS = LIBXML_NONET | LIBXML_COMPACT;
    private const QUIET = LIBXML_NOERROR | LIBXML_NOWARNING;

    private ZipArchive $zip;
    private int $totalBytes = 0;

    /** @var array<string, array<string, array{type: string, target: string}>> */
    private array $relationships = [];

    /** @var array<string, ?Image> */
    private array $images = [];

    /** @var list<string> */
    private array $warnings = [];

    private function __construct(private readonly OfficeLimits $limits)
    {
        $this->zip = new ZipArchive();
    }

    /**
     * @param string $type Name of the file type for messages
     */
    public static function open(string $path, string $type, OfficeLimits $limits): self
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException("$type file not found: $path");
        }

        $package = new self($limits);
        if ($package->zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ConversionException("Could not open $type file: $path");
        }
        if ($package->zip->numFiles > $limits->maxEntries) {
            throw new ConversionException("The file has more than {$limits->maxEntries} entries");
        }

        return $package;
    }

    public function has(string $name): bool
    {
        return $this->zip->locateName($name) !== false;
    }

    /**
     * Read an entry. Returns null if it does not exist.
     */
    public function read(string $name): ?string
    {
        $stat = $this->zip->statName($name);
        if ($stat === false) {
            return null;
        }

        $limit = min($this->limits->maxEntryBytes, $this->limits->maxTotalBytes - $this->totalBytes);
        if ($stat['size'] > $limit) {
            throw self::tooLarge($name);
        }

        // The size in the archive can be wrong, so the real size is checked too
        $stream = $this->zip->getStream($name);
        if ($stream === false) {
            throw new ConversionException("Could not read $name");
        }
        $data = stream_get_contents($stream, $limit + 1);
        fclose($stream);
        if ($data === false) {
            throw new ConversionException("Could not read $name");
        }
        if (strlen($data) > $limit) {
            throw self::tooLarge($name);
        }
        $this->totalBytes += strlen($data);

        return $data;
    }

    /**
     * Read an XML file into a document. Returns null if it does not exist.
     */
    public function getDocument(string $name): ?DOMDocument
    {
        $xml = $this->read($name);
        if ($xml === null) {
            return null;
        }

        // Building a document takes many times the size of the XML. Count first.
        $nodes = 0;
        $reader = self::createReader($xml, $name, self::QUIET);
        while (@$reader->read()) {
            $nodes += 1 + $reader->attributeCount;
            if ($nodes > $this->limits->maxXmlNodes) {
                throw new ConversionException("$name has more than {$this->limits->maxXmlNodes} nodes");
            }
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw self::hasDoctype($name);
            }
        }
        $reader->close();

        $document = new DOMDocument();
        if (!$document->loadXML($xml, self::XML_OPTIONS | self::QUIET) || $document->documentElement === null) {
            throw new ConversionException("$name is not valid XML");
        }
        if ($document->doctype !== null) {
            throw self::hasDoctype($name);
        }

        return $document;
    }

    /**
     * Read an XML file element by element. Returns null if it does not exist.
     *
     * @return \Generator<int, XMLReader>|null Gives the reader at each node
     */
    public function stream(string $name): ?\Generator
    {
        $xml = $this->read($name);

        return $xml === null ? null : self::streamXml($xml, $name);
    }

    /**
     * Get the relationships of a part, by ID. Targets outside the file are left out.
     *
     * @return array<string, array{type: string, target: string}> Type is the last part of the type URI
     */
    public function getRelationships(string $part): array
    {
        if (isset($this->relationships[$part])) {
            return $this->relationships[$part];
        }

        $directory = str_contains($part, '/') ? substr($part, 0, (int) strrpos($part, '/') + 1) : '';
        $document = $this->getDocument($directory . '_rels/' . substr($part, strlen($directory)) . '.rels');
        $result = [];

        foreach ($document?->getElementsByTagNameNS(self::PACKAGE_RELATIONSHIPS, 'Relationship') ?? [] as $node) {
            if (strcasecmp($node->getAttribute('TargetMode'), 'External') === 0) {
                continue;
            }
            $target = $node->getAttribute('Target');
            $segments = [];
            foreach (explode('/', str_starts_with($target, '/') ? $target : $directory . $target) as $segment) {
                if ($segment === '..') {
                    array_pop($segments);
                } elseif ($segment !== '' && $segment !== '.') {
                    $segments[] = $segment;
                }
            }
            $result[$node->getAttribute('Id')] = [
                'type' => basename($node->getAttribute('Type')),
                'target' => implode('/', $segments),
            ];
        }

        return $this->relationships[$part] = $result;
    }

    /**
     * Get the target of a relationship by its ID.
     */
    public function getTarget(string $part, string $id): ?string
    {
        return $this->getRelationships($part)[$id]['target'] ?? null;
    }

    /**
     * Get the first target of a relationship type, for example "styles".
     */
    public function findTarget(string $part, string $type): ?string
    {
        foreach ($this->getRelationships($part) as $relationship) {
            if ($relationship['type'] === $type) {
                return $relationship['target'];
            }
        }

        return null;
    }

    /**
     * Load a picture. Returns null if it does not exist or has an unsupported format.
     */
    public function getImage(string $name): ?Image
    {
        if (!array_key_exists($name, $this->images)) {
            $this->images[$name] = null;
            $data = $this->read($name);
            if ($data !== null) {
                try {
                    $this->images[$name] = ImageLoader::decode($data);
                } catch (ConversionException $e) {
                    // For example EMF, WMF and SVG
                    $this->warnings[] = "Picture $name: " . $e->getMessage();
                }
            }
        }

        return $this->images[$name];
    }

    /**
     * Get messages about pictures that were left out.
     *
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * @return \Generator<int, XMLReader>
     */
    private static function streamXml(string $xml, string $name): \Generator
    {
        $previous = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            $reader = self::createReader($xml, $name);
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw self::hasDoctype($name);
                }
                yield $reader;
            }
            $reader->close();
            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL) {
                    throw new ConversionException("$name is not valid XML");
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function createReader(string $xml, string $name, int $options = 0): XMLReader
    {
        $reader = new XMLReader();
        if ($xml === '' || @$reader->XML($xml, null, self::XML_OPTIONS | $options) !== true) {
            throw new ConversionException("$name is not valid XML");
        }

        return $reader;
    }

    private static function tooLarge(string $name): ConversionException
    {
        return new ConversionException("$name is too large, see OfficeLimits");
    }

    private static function hasDoctype(string $name): ConversionException
    {
        return new ConversionException("$name has a DOCTYPE, which Office files must not have");
    }
}
