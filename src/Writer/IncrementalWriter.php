<?php

declare(strict_types=1);

namespace PdfLib\Writer;

use PdfLib\Exception\WriteException;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Parser\Lexer;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\ObjectParser;
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\XrefParser;

/**
 * Appends an incremental update to an existing PDF.
 *
 * The original bytes are never touched, so existing signatures stay valid. Only
 * new and changed objects are appended, followed by a cross-reference section of
 * the same kind as the one in the original file (table or stream) whose trailer
 * carries over all entries of the original trailer.
 *
 * Encrypted files are refused, because appended objects would be plain text in a
 * file that says everything is encrypted.
 *
 * @example
 * ```php
 * $update = IncrementalWriter::fromString($pdf);
 *
 * $catalogRef = $update->getRootReference();
 * $catalog = clone $update->getDictionary($catalogRef);
 * $catalog->set('Lang', PdfString::literal('en'));
 * $update->updateObject($catalogRef, $catalog);
 *
 * $signature = new PdfDictionary();
 * $contents = PdfPlaceholder::hexString(8192);
 * $signature->set('Contents', $contents);
 * $signatureRef = $update->addObject($signature);
 *
 * $output = $update->write();
 * $offset = $update->getPlaceholderOffset($contents); // position of "<"
 * ```
 */
final class IncrementalWriter
{
    /**
     * Highest object number conforming readers have to support (ISO 32000, Annex C).
     */
    private const MAX_OBJECT_NUMBER = 8388607;

    /**
     * Entries that describe the cross-reference section itself.
     */
    private const SECTION_KEYS = [
        'Type', 'Size', 'Prev', 'XRefStm', 'W', 'Index',
        'Length', 'Filter', 'DecodeParms', 'F', 'FFilter', 'FDecodeParms', 'DL',
    ];

    private PdfDictionary $originalTrailer;

    private int $originalXrefOffset;

    private string $xrefFormat;

    private int $nextObjectNumber;

    private int $originalSize;

    /**
     * New and updated objects by object number. Null means reserved.
     *
     * @var array<int, array{object: PdfObject|null, generation: int}>
     */
    private array $objects = [];

    /** @var array<int, int> */
    private array $objectOffsets = [];

    /** @var \SplObjectStorage<PdfPlaceholder, int> */
    private \SplObjectStorage $placeholderOffsets;

    /**
     * @param string $originalContent The complete original file
     * @param PdfParser $parser Parser that has parsed exactly these bytes
     *
     * @throws WriteException if the file is encrypted or its structure does not
     *                        allow an incremental update
     */
    public function __construct(
        private readonly string $originalContent,
        private readonly PdfParser $parser,
    ) {
        $trailer = $parser->getTrailer();
        if ($trailer === null) {
            throw new WriteException('Cannot update a file without a trailer');
        }
        if ($parser->isEncrypted() || $trailer->has('Encrypt')) {
            throw new WriteException('Incremental updates of encrypted files are not supported');
        }
        if ($parser->wasRepaired()) {
            throw new WriteException('Cannot update a file with damaged cross-reference data');
        }
        if (!$trailer->get('Root') instanceof PdfReference) {
            throw new WriteException('Cannot update a file whose trailer has no /Root reference');
        }
        if (!str_starts_with($originalContent, '%PDF-')) {
            throw new WriteException('Cannot update a file that does not start with a PDF header');
        }

        $this->placeholderOffsets = new \SplObjectStorage();
        $this->originalTrailer = $trailer;
        $this->originalXrefOffset = $this->findXrefOffset();
        $this->xrefFormat = $this->detectXrefFormat();

        $size = $trailer->get('Size');
        $this->originalSize = max($size instanceof PdfNumber ? $size->toInt() : 0, $parser->getNextObjectId());
        $this->nextObjectNumber = max(1, $this->originalSize);
        $this->assertObjectNumber($this->nextObjectNumber);
    }

    /**
     * Create a writer from file content.
     */
    public static function fromString(string $content): self
    {
        return new self($content, PdfParser::parseString($content));
    }

    /**
     * Get the parser of the original file.
     */
    public function getParser(): PdfParser
    {
        return $this->parser;
    }

    /**
     * Get the reference to the document catalog.
     */
    public function getRootReference(): PdfReference
    {
        $root = $this->originalTrailer->get('Root');
        assert($root instanceof PdfReference);

        return $root;
    }

    /**
     * Add a new object and return its reference.
     */
    public function addObject(PdfObject $object): PdfReference
    {
        $reference = $this->reserveObject();
        $this->objects[$reference->getObjectNumber()]['object'] = $object;

        return $reference;
    }

    /**
     * Reserve an object number for an object that is supplied later with
     * updateObject(). Needed when objects refer to each other.
     */
    public function reserveObject(): PdfReference
    {
        $this->assertObjectNumber($this->nextObjectNumber);
        $objectNumber = $this->nextObjectNumber++;
        $this->objects[$objectNumber] = ['object' => null, 'generation' => 0];

        return PdfReference::create($objectNumber);
    }

    /**
     * Replace an existing object, or set one that was added or reserved here.
     *
     * The object is serialized by write(), so later changes to it are included.
     * The generation number must be the current one of the existing object.
     *
     * @throws WriteException if the reference does not name an object in use
     */
    public function updateObject(PdfReference $reference, PdfObject $object): self
    {
        $objectNumber = $reference->getObjectNumber();
        $generation = $reference->getGenerationNumber();

        if (!isset($this->objects[$objectNumber])) {
            $entry = $this->parser->getXref()[$objectNumber] ?? null;
            if ($entry === null || $entry['type'] === XrefParser::ENTRY_FREE) {
                throw new WriteException("Cannot update object $objectNumber: it does not exist");
            }
            $current = $entry['generation'];
        } else {
            $current = $this->objects[$objectNumber]['generation'];
        }

        if ($generation !== $current) {
            throw new WriteException(
                "Cannot update object $objectNumber: generation is $current, not $generation",
            );
        }

        $this->objects[$objectNumber] = ['object' => $object, 'generation' => $generation];

        return $this;
    }

    /**
     * Write a font for a reference that was made with reserveObject().
     *
     * Content that uses the font is made before this call, since the font contains
     * only the characters that have been encoded by then.
     */
    public function setFont(PdfReference $reference, EmbeddableFont $font): self
    {
        $writer = (new PdfWriter())->startAt($this->nextObjectNumber);
        $written = $font->writeTo($writer)->getObjectNumber();

        // The font dictionary gets the reserved number instead of its own.
        $this->nextObjectNumber = $writer->getNextObjectNumber() - ($written + 1 === $writer->getNextObjectNumber() ? 1 : 0);
        $this->assertObjectNumber($this->nextObjectNumber);
        foreach ($writer->getObjects() as $objectNumber => ['object' => $object]) {
            if ($objectNumber === $written) {
                $this->updateObject($reference, $object);
            } else {
                $this->objects[$objectNumber] = ['object' => $object, 'generation' => 0];
            }
        }

        return $this;
    }

    /**
     * Get the current state of an object: the updated one, or the original.
     *
     * An original object is the instance cached by the parser. Clone it before
     * changing it, unless the parser is not used for anything else.
     */
    public function getObject(PdfReference $reference): ?PdfObject
    {
        $pending = $this->objects[$reference->getObjectNumber()] ?? null;
        if ($pending !== null) {
            return $pending['generation'] === $reference->getGenerationNumber() ? $pending['object'] : null;
        }

        return $this->parser->resolveReference($reference);
    }

    /**
     * Like getObject(), for an object that has to be a dictionary.
     *
     * @throws WriteException if the object is missing or something else
     */
    public function getDictionary(PdfReference $reference): PdfDictionary
    {
        $object = $this->getObject($reference);
        if (!$object instanceof PdfDictionary) {
            throw new WriteException("Object {$reference->getObjectNumber()} is not a dictionary");
        }

        return $object;
    }

    /**
     * Check whether there is anything to append.
     */
    public function hasChanges(): bool
    {
        return $this->objects !== [];
    }

    /**
     * Get the format of the appended cross-reference section.
     *
     * @return string XrefWriter::FORMAT_TABLE or XrefWriter::FORMAT_STREAM
     */
    public function getXrefFormat(): string
    {
        return $this->xrefFormat;
    }

    /**
     * Return the original bytes followed by the update.
     *
     * Without changes this is the original content. Calling it again after more
     * changes writes everything once more; offsets refer to the latest result.
     */
    public function write(): string
    {
        $this->objectOffsets = [];
        $this->placeholderOffsets = new \SplObjectStorage();

        if (!$this->hasChanges()) {
            return $this->originalContent;
        }

        $objectWriter = new ObjectWriter();
        $output = $this->originalContent;
        if (!str_ends_with($output, "\n")) {
            $output .= "\n";
        }

        ksort($this->objects);
        $entries = [];
        foreach ($this->objects as $objectNumber => $entry) {
            if ($entry['object'] === null) {
                throw WriteException::invalidObject("object number $objectNumber was reserved but never set");
            }

            $start = strlen($output);
            $output .= $objectWriter->writeIndirect($entry['object'], $objectNumber, $entry['generation']);

            $this->objectOffsets[$objectNumber] = $start;
            $entries[$objectNumber] = ['offset' => $start, 'generation' => $entry['generation'], 'inUse' => true];

            $placeholders = $objectWriter->getPlaceholderOffsets();
            foreach ($placeholders as $placeholder) {
                if ($this->placeholderOffsets->offsetExists($placeholder)) {
                    throw WriteException::invalidObject('placeholder used more than once');
                }
                $this->placeholderOffsets[$placeholder] = $start + $placeholders[$placeholder];
            }
        }

        $xrefWriter = (new XrefWriter())->setFormat($this->xrefFormat);
        $xrefOffset = strlen($output);
        $output .= $xrefWriter->write($entries, $this->buildTrailer(), $xrefOffset, $this->nextObjectNumber);

        return $output . "startxref\n$xrefOffset\n%%EOF\n";
    }

    /**
     * Get the offset of an object ("N G obj") in the result of the last write().
     */
    public function getObjectOffset(PdfReference $reference): int
    {
        return $this->objectOffsets[$reference->getObjectNumber()]
            ?? throw new WriteException("Object {$reference->getObjectNumber()} was not written by this update");
    }

    /**
     * Get the offset of a placeholder's first byte in the result of the last write().
     *
     * The region ends at this offset plus PdfPlaceholder::getLength().
     */
    public function getPlaceholderOffset(PdfPlaceholder $placeholder): int
    {
        if (!$this->placeholderOffsets->offsetExists($placeholder)) {
            throw new WriteException('The placeholder was not written by this update');
        }

        return $this->placeholderOffsets[$placeholder];
    }

    /**
     * Overwrite a placeholder in the result of the last write().
     *
     * Shorter values are padded with spaces on the right, which suits /ByteRange.
     * For /Contents pass a string of the full length, padded with zeros inside the
     * angle brackets, since the signed byte range ends exactly at the delimiters.
     *
     * @param string $output The string returned by write(), modified in place
     * @param string $value Serialized PDF value, for example "[0 10 20 30]"
     */
    public function patch(string &$output, PdfPlaceholder $placeholder, string $value): void
    {
        $length = $placeholder->getLength();
        if (strlen($value) > $length) {
            throw new WriteException('Value of ' . strlen($value) . " bytes does not fit in a placeholder of $length bytes");
        }

        $offset = $this->getPlaceholderOffset($placeholder);
        if ($offset + $length > strlen($output)) {
            throw new WriteException('The content to patch is not the result of the last write');
        }

        $value = str_pad($value, $length);
        for ($i = 0; $i < $length; $i++) {
            $output[$offset + $i] = $value[$i];
        }
    }

    /**
     * Build the trailer for the appended section.
     */
    private function buildTrailer(): PdfDictionary
    {
        $trailer = new PdfDictionary();
        $trailer->set('Size', PdfNumber::int(max($this->originalSize, $this->nextObjectNumber)));

        // An update must repeat all entries of the previous trailer.
        foreach ($this->originalTrailer->getValue() as $key => $value) {
            if (!in_array((string) $key, self::SECTION_KEYS, true)) {
                $trailer->set((string) $key, $value);
            }
        }

        $trailer->set('Prev', PdfNumber::int($this->originalXrefOffset));

        return $trailer;
    }

    /**
     * Find the offset of the newest cross-reference section.
     */
    private function findXrefOffset(): int
    {
        $lexer = new Lexer($this->originalContent);

        return (new XrefParser($lexer, new ObjectParser($lexer)))->findStartXref();
    }

    /**
     * Find out whether the newest cross-reference section is a table or a stream.
     *
     * An update has to use the same kind: readers that start at a table need not
     * support streams, and a table may not point back to a stream.
     */
    private function detectXrefFormat(): string
    {
        $offset = $this->originalXrefOffset;
        if ($offset > 0 && $offset < strlen($this->originalContent)) {
            $lexer = new Lexer($this->originalContent);
            $lexer->setPosition($offset);
            $lexer->skipWhitespace();

            if ($lexer->matchKeyword('xref')) {
                return XrefWriter::FORMAT_TABLE;
            }

            $digit = $lexer->peek();
            if ($digit !== null && ctype_digit($digit) && $this->originalTrailer->getType() === 'XRef') {
                return XrefWriter::FORMAT_STREAM;
            }
        }

        throw new WriteException('Cannot update a file with a damaged cross-reference section');
    }

    private function assertObjectNumber(int $objectNumber): void
    {
        if ($objectNumber > self::MAX_OBJECT_NUMBER) {
            throw new WriteException('The file uses object numbers beyond the supported limit');
        }
    }
}
