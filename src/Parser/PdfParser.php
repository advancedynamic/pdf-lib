<?php

declare(strict_types=1);

namespace PdfLib\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Security\Encryption\InvalidPasswordException;
use PdfLib\Security\Encryption\Permissions;
use PdfLib\Security\Encryption\StandardDecryptor;

/**
 * Main PDF parser - reads and parses PDF documents.
 *
 * Supports PDF 1.4 through 2.0, including:
 * - Traditional xref tables
 * - Cross-reference streams (PDF 1.5+)
 * - Object streams (PDF 1.5+)
 * - Hybrid files with both kinds of cross-reference data
 * - Linearized PDFs
 * - Incremental updates
 * - Encrypted PDFs (RC4 and AES, with user or owner password)
 * - PDFs with a damaged or missing cross-reference table
 *
 * Objects of encrypted documents are decrypted when they are read, so they look
 * the same as in a document without encryption.
 */
final class PdfParser
{
    /**
     * Number of leading bytes in which the header has to start.
     */
    private const HEADER_SEARCH_LENGTH = 1024;

    /**
     * Maximum number of cross-reference sections, that is, of incremental updates.
     */
    private const MAX_XREF_SECTIONS = 10000;

    /**
     * Maximum length of a chain of references to references.
     */
    private const MAX_REFERENCE_CHAIN = 32;

    /**
     * Maximum depth to which resolveAll() expands an object.
     */
    private const MAX_RESOLVE_DEPTH = 500;

    /**
     * How often the decoded size limit may be used up by object streams.
     */
    private const OBJECT_STREAM_BUDGET = 10;

    /**
     * Number of trailers looked at, and bytes read from each, when rebuilding.
     */
    private const MAX_TRAILERS = 50;
    private const MAX_TRAILER_LENGTH = 65536;

    /**
     * Bytes every file may read more than once in cross-reference sections or
     * while it is scanned, in addition to a multiple of its size.
     */
    private const REREAD_ALLOWANCE = 65536;

    /**
     * Page attributes that are inherited from the page tree.
     */
    private const INHERITABLE = ['Resources', 'MediaBox', 'CropBox', 'Rotate'];

    private string $content = '';
    private Lexer $lexer;
    private ObjectParser $objectParser;
    private XrefParser $xrefParser;
    private readonly StreamParser $streamParser;

    /**
     * Cross-reference entries mapping object numbers to positions/info.
     *
     * @var array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>
     */
    private array $xref = [];

    /**
     * Trailer dictionary.
     */
    private ?PdfDictionary $trailer = null;

    /**
     * Cache of parsed objects by object number.
     *
     * @var array<int, PdfObject|null>
     */
    private array $objectCache = [];

    /**
     * Objects that are being read, to detect objects that depend on themselves.
     *
     * @var array<int, true>
     */
    private array $loading = [];

    /**
     * Recently used object streams, the most recent one last.
     *
     * @var array<int, array{parser: ObjectParser, lexer: Lexer, first: int, numbers: list<int>, offsets: list<int>}>
     */
    private array $objectStreams = [];

    /**
     * Decoded bytes of all object streams read so far.
     */
    private int $objectStreamBytes = 0;

    /**
     * Objects found by scanning the file, or null if it was not scanned.
     *
     * @var array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>|null
     */
    private ?array $scannedXref = null;

    private bool $repaired = false;

    /**
     * Bytes of cross-reference sections read so far.
     */
    private int $xrefBytes = 0;

    private ?StandardDecryptor $decryptor = null;

    private bool $isProtectionRemoved = false;

    /**
     * Pages in document order, filled on first use.
     *
     * @var list<array{dictionary: PdfDictionary, reference: PdfReference|null}>|null
     */
    private ?array $pages = null;

    /**
     * PDF version.
     */
    private string $version = '1.4';

    /**
     * @param int $maxDecodedSize Maximum size in bytes to which a stream may expand.
     *                            Larger streams cause a ParseException.
     */
    public function __construct(int $maxDecodedSize = StreamParser::DEFAULT_MAX_DECODED_SIZE)
    {
        $this->streamParser = new StreamParser(
            $maxDecodedSize,
            fn(PdfReference $reference): ?PdfObject => $this->resolveReference($reference),
        );
    }

    /**
     * Parse a PDF file.
     *
     * @param string|null $password User or owner password of an encrypted file
     */
    public static function parseFile(
        string $path,
        #[\SensitiveParameter]
        ?string $password = null,
        int $maxDecodedSize = StreamParser::DEFAULT_MAX_DECODED_SIZE,
    ): self {
        if (!file_exists($path)) {
            throw new ParseException("File not found: $path");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new ParseException("Could not read file: $path");
        }

        return self::parseString($content, $password, $maxDecodedSize);
    }

    /**
     * Parse a PDF from string content.
     *
     * @param string|null $password User or owner password of an encrypted file. Files
     *                              with an empty user password open without one.
     *
     * @throws InvalidPasswordException if the password is missing or wrong
     * @throws ParseException if the file is damaged beyond repair or not supported
     */
    public static function parseString(
        string $content,
        #[\SensitiveParameter]
        ?string $password = null,
        int $maxDecodedSize = StreamParser::DEFAULT_MAX_DECODED_SIZE,
    ): self {
        $parser = new self($maxDecodedSize);
        $parser->parse($content, $password);
        return $parser;
    }

    /**
     * Parse the PDF content.
     */
    public function parse(string $content, #[\SensitiveParameter] ?string $password = null): void
    {
        $this->xref = [];
        $this->trailer = null;
        $this->scannedXref = null;
        $this->repaired = false;
        $this->xrefBytes = 0;
        $this->decryptor = null;
        $this->isProtectionRemoved = false;
        $this->resetCaches();

        // Offsets count from the header, which some files have behind other data.
        $header = strpos(substr($content, 0, self::HEADER_SEARCH_LENGTH), '%PDF-');
        $this->content = $header === false || $header === 0 ? $content : substr($content, $header);

        $this->lexer = new Lexer($this->content);
        $this->objectParser = new ObjectParser($this->lexer, $this->resolveLength(...));
        $this->xrefParser = new XrefParser($this->lexer, $this->objectParser, $this->streamParser);

        $this->parseHeader();

        try {
            $this->parseXrefChain($this->xrefParser->findStartXref());
        } catch (ParseException $e) {
            $this->rebuild($password, $e);
            return;
        }

        $this->setUpDecryption($password);

        if (!$this->hasCatalog()) {
            $xref = $this->xref;
            $trailer = $this->trailer;
            $decryptor = $this->decryptor;
            try {
                $this->rebuild($password, new ParseException('Document catalog not found'));
            } catch (ParseException) {
                // Nothing better in the file. Keep what its own trailer says.
                $this->xref = $xref;
                $this->trailer = $trailer;
                $this->decryptor = $decryptor;
                $this->repaired = false;
                $this->resetCaches();
            }
        }
    }

    private function resetCaches(): void
    {
        $this->objectCache = [];
        $this->objectStreams = [];
        $this->objectStreamBytes = 0;
        $this->pages = null;
    }

    /**
     * Parse and verify PDF header.
     */
    private function parseHeader(): void
    {
        $this->lexer->setPosition(0);

        // Read header line
        $line = $this->lexer->readLine();

        if (!preg_match('/^%PDF-(\d+\.\d+)/', $line, $matches)) {
            throw ParseException::corruptedFile('Invalid PDF header');
        }

        $this->version = $matches[1];
    }

    /**
     * Parse xref chain (handles incremental updates).
     */
    private function parseXrefChain(int $xrefOffset): void
    {
        if ($xrefOffset <= 0) {
            throw ParseException::invalidXref("Invalid offset $xrefOffset");
        }

        $visited = $visitedStreams = [];

        while ($xrefOffset > 0 && !isset($visited[$xrefOffset])) {
            $visited[$xrefOffset] = true;
            if (count($visited) > self::MAX_XREF_SECTIONS) {
                throw ParseException::invalidXref('Too many cross-reference sections');
            }

            $result = $this->parseXrefSection($xrefOffset);
            $entries = $result['entries'];

            // Hybrid files repeat the section as a stream that also has the
            // objects in object streams, which the table shows as free.
            $streamOffset = $result['trailer']->get('XRefStm');
            if ($streamOffset instanceof PdfNumber && !isset($visitedStreams[$streamOffset->toInt()])) {
                $visitedStreams[$streamOffset->toInt()] = true;
                foreach ($this->parseXrefSection($streamOffset->toInt())['entries'] as $objNum => $entry) {
                    if (!isset($entries[$objNum]) || $entries[$objNum]['type'] === XrefParser::ENTRY_FREE) {
                        $entries[$objNum] = $entry;
                    }
                }
            }

            // Merge xref entries (newer entries take precedence)
            $this->xref += $entries;
            if (count($this->xref) > $this->xrefParser->getEntryLimit()) {
                throw ParseException::invalidXref('Too many entries');
            }

            // Use first trailer as main trailer
            $this->trailer ??= $result['trailer'];

            // Follow /Prev pointer for previous xref
            $previous = $result['trailer']->get('Prev');
            $xrefOffset = $previous instanceof PdfNumber ? $previous->toInt() : 0;
        }
    }

    /**
     * @return array{entries: array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>, trailer: PdfDictionary}
     */
    private function parseXrefSection(int $offset): array
    {
        $this->lexer->setPosition($offset);
        $start = $this->lexer->getPosition();
        $section = $this->xrefParser->parse();

        // Sections do not overlap in a sound file, so each byte is read once.
        $this->xrefBytes += $this->lexer->getPosition() - $start;
        if ($this->xrefBytes > 2 * strlen($this->content) + self::REREAD_ALLOWANCE) {
            throw ParseException::invalidXref('The sections overlap');
        }

        return $section;
    }

    /**
     * Prepare decryption if the trailer says that the document is encrypted.
     */
    private function setUpDecryption(#[\SensitiveParameter] ?string $password): void
    {
        $this->decryptor = null;
        $encrypt = $this->trailer?->get('Encrypt');
        if ($encrypt === null || $encrypt instanceof PdfNull) {
            return;
        }

        $dictionary = $this->getEncryptDict();
        if ($dictionary === null) {
            throw ParseException::corruptedFile('The encryption dictionary is missing');
        }

        $id = $this->resolve($this->trailer?->get('ID'));
        $id = $id instanceof PdfArray ? $this->resolve($id->get(0)) : null;

        $decryptor = new StandardDecryptor(
            $dictionary,
            $id instanceof PdfString ? $id->getValue() : '',
            $password,
            fn(PdfReference $reference): ?PdfObject => $this->resolveReference($reference),
        );

        // Everything read so far was read without decryption.
        $this->resetCaches();
        $this->decryptor = $decryptor;
    }

    private function hasCatalog(): bool
    {
        try {
            return $this->getCatalog() !== null;
        } catch (ParseException) {
            return false;
        }
    }

    // ==================== Repair ====================

    /**
     * Replace the cross-reference data with the result of a scan of the file.
     *
     * @throws ParseException $cause if that does not lead to a document either
     */
    private function rebuild(#[\SensitiveParameter] ?string $password, ParseException $cause): void
    {
        $scan = $this->scanObjects();

        $this->xref = $scan['entries'];
        $this->trailer = $this->findTrailer($scan['trailers']);
        $this->repaired = true;
        $this->resetCaches();
        $this->setUpDecryption($password);

        $this->xref = $this->scannedXref = $this->addCompressedObjects($scan['entries'], $scan['objectStreams']);
        $this->resetCaches();

        if (!$this->hasCatalog() && !$this->findCatalog($scan['ends'])) {
            throw $cause;
        }
    }

    /**
     * Look up an object whose cross-reference entry is wrong.
     *
     * @return array{type: string, offset: int, generation: int, streamObject?: int, index?: int}|null
     */
    private function findScannedEntry(int $objectNumber): ?array
    {
        if ($this->scannedXref === null) {
            $position = $this->lexer->getPosition();
            // Reading objects during the scan must not start another one.
            $this->scannedXref = [];
            $scan = $this->scanObjects();
            $this->scannedXref = $this->addCompressedObjects($scan['entries'], $scan['objectStreams']);
            $this->lexer->setPosition($position);
        }

        return $this->scannedXref[$objectNumber] ?? null;
    }

    /**
     * Find all objects in the body of the file, in a single pass.
     *
     * If an object occurs more than once, the last one counts. Stream data is
     * skipped, because it may be a PDF file itself.
     *
     * @return array{
     *     entries: array<int, array{type: string, offset: int, generation: int}>,
     *     ends: array<int, int>,
     *     objectStreams: array<int, int>,
     *     trailers: list<PdfDictionary>
     * } "ends" are the offsets behind each object, "objectStreams" the object
     *   numbers by offset, and "trailers" start with the last one in the file
     */
    private function scanObjects(): array
    {
        $entries = $ends = $objectStreams = $trailers = $trailerOffsets = [];
        $pattern = '/(?<![0-9])([0-9]{1,10})[\x00\s]{1,16}+([0-9]{1,5})[\x00\s]{1,16}+obj(?![a-zA-Z])'
            . '|(?<![a-zA-Z])(?:stream(?=[ \t]*[\r\n])|trailer(?![a-zA-Z]))/';
        $limit = $this->xrefParser->getEntryLimit();
        $hasEndstream = true;
        $isParsed = false;
        $lexer = new Lexer($this->content);
        $budget = 4 * strlen($this->content) + self::REREAD_ALLOWANCE;
        $current = null;
        $body = 0;
        $position = 0;

        while (preg_match($pattern, $this->content, $match, PREG_OFFSET_CAPTURE, $position) === 1) {
            [$token, $offset] = $match[0];
            $position = $offset + strlen($token);

            if (isset($match[2])) {
                $number = (int) $match[1][0];
                if ($current !== null) {
                    $ends[$current] = $offset;
                }
                $current = null;
                if ($number < 1 || $number > XrefParser::MAX_OBJECT_NUMBER) {
                    continue;
                }

                $entries[$number] = [
                    'type' => XrefParser::ENTRY_IN_USE,
                    'offset' => $offset,
                    'generation' => (int) $match[2][0],
                ];
                if (count($entries) > $limit) {
                    throw ParseException::corruptedFile('Too many objects');
                }
                $ends[$number] = strlen($this->content);
                $current = $number;
                $body = $position;
                $isParsed = false;
                continue;
            }

            if ($token === 'trailer') {
                $trailerOffsets[] = $position;
                continue;
            }

            // A stream: read its dictionary to find out where the data ends.
            // Once per object, since the keyword may occur in it any number of times.
            if ($current === null || !$hasEndstream || $isParsed || $budget <= 0) {
                continue;
            }
            $isParsed = true;
            $lexer->setPosition($body);
            try {
                $dictionary = (new ObjectParser($lexer))->parseDictionary();
                $lexer->skipWhitespace();
            } catch (ParseException) {
                continue;
            } finally {
                // Objects can overlap, for example with an open string in each.
                $budget -= $lexer->getPosition() - $body;
            }
            // This may be a later keyword than the one that was found.
            $offset = $lexer->getPosition();
            if (!$lexer->matchKeyword('stream')) {
                continue;
            }

            try {
                $this->lexer->setPosition($offset);
                $this->objectParser->parseStream($dictionary);
                $position = $this->lexer->getPosition();
            } catch (ParseException) {
                // Only happens if there is no "endstream" up to the end of the file.
                $hasEndstream = false;
                continue;
            }

            $ends[$current] = $position;
            $type = $dictionary->getType();
            if ($type === 'ObjStm') {
                $objectStreams[$entries[$current]['offset']] = $current;
            } elseif ($type === 'XRef') {
                $trailers[$offset] = $dictionary;
            }
            $current = null;
        }

        foreach (array_slice($trailerOffsets, -self::MAX_TRAILERS) as $offset) {
            $dictionary = $this->parseFragment($offset, $offset + self::MAX_TRAILER_LENGTH);
            if ($dictionary !== null) {
                $trailers[$offset] = $dictionary;
            }
        }
        krsort($trailers);

        return [
            'entries' => $entries,
            'ends' => $ends,
            'objectStreams' => $objectStreams,
            'trailers' => array_values($trailers),
        ];
    }

    /**
     * Parse a dictionary that lies completely within the given range.
     */
    private function parseFragment(int $start, int $end): ?PdfDictionary
    {
        try {
            return (new ObjectParser(new Lexer(substr($this->content, $start, $end - $start))))->parseDictionary();
        } catch (ParseException) {
            return null;
        }
    }

    /**
     * Add the objects in object streams to the result of a scan.
     *
     * @param array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}> $entries
     * @param array<int, int> $objectStreams Object numbers by offset, in file order
     * @return array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>
     */
    private function addCompressedObjects(array $entries, array $objectStreams): array
    {
        $limit = $this->xrefParser->getEntryLimit();

        foreach ($objectStreams as $streamOffset => $streamNumber) {
            // Ignore streams that were replaced later in the file.
            if ($entries[$streamNumber]['offset'] !== $streamOffset) {
                continue;
            }

            try {
                $stream = $this->readObjectAt($streamOffset, $streamNumber);
                $numbers = $stream instanceof PdfStream ? $this->openObjectStream($stream)['numbers'] : [];
            } catch (ParseException) {
                continue;
            }

            foreach ($numbers as $index => $number) {
                $known = $entries[$number] ?? null;
                $knownOffset = match (true) {
                    $known === null => -1,
                    isset($known['streamObject']) => $entries[$known['streamObject']]['offset'],
                    default => $known['offset'],
                };
                if ($knownOffset <= $streamOffset && count($entries) < $limit) {
                    $entries[$number] = [
                        'type' => XrefParser::ENTRY_COMPRESSED,
                        'offset' => 0,
                        'generation' => 0,
                        'streamObject' => $streamNumber,
                        'index' => $index,
                    ];
                }
            }
        }

        return $entries;
    }

    /**
     * Build a trailer from the trailers and cross-reference streams in the file.
     *
     * @param list<PdfDictionary> $trailers The last one in the file first
     */
    private function findTrailer(array $trailers): PdfDictionary
    {
        $result = new PdfDictionary();
        $result->set('Size', PdfNumber::int(max([0, ...array_keys($this->xref)]) + 1));

        foreach (['Root', 'Info', 'ID', 'Encrypt'] as $key) {
            foreach ($trailers as $trailer) {
                $value = $trailer->get($key);
                if ($value !== null && ($key !== 'Root' || $value instanceof PdfReference)) {
                    $result->set($key, $value);
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * Search the document catalog if no trailer names it.
     *
     * @param array<int, int> $ends Offsets behind the objects found by the scan
     */
    private function findCatalog(array $ends): bool
    {
        foreach (array_reverse($this->xref, true) as $number => $entry) {
            if ($entry['type'] === XrefParser::ENTRY_IN_USE) {
                // Look only at the object itself. Damaged ones have no end, and
                // reading the rest of the file for each of them takes too long.
                $start = strpos($this->content, 'obj', $entry['offset']);
                $type = $start === false ? null : $this->parseFragment($start + 3, $ends[$number] ?? 0)?->getType();
                if ($type !== 'Catalog') {
                    continue;
                }
            }

            try {
                $object = $this->getObject($number);
            } catch (ParseException) {
                continue;
            }

            if ($object instanceof PdfDictionary && $object->getType() === 'Catalog') {
                $this->trailer?->set('Root', PdfReference::create($number, $entry['generation']));
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the cross-reference data was damaged and had to be corrected.
     *
     * The offsets in the file are wrong in this case, so it cannot be updated
     * incrementally. May become true later, when a wrong entry is used.
     */
    public function wasRepaired(): bool
    {
        return $this->repaired;
    }

    /**
     * Find an object whose cross-reference entry does not lead to it.
     *
     * Every reader treats such a file in its own way, and a later update can change
     * what it shows without touching the entry. Only the places are checked, the
     * objects themselves are not read.
     *
     * @return int|null Object number, or null if all entries are right
     */
    public function findWrongEntry(): ?int
    {
        $compressed = [];
        foreach ($this->xref as $number => $entry) {
            if ($number === 0 || $entry['type'] === XrefParser::ENTRY_FREE) {
                continue;
            }
            if ($entry['type'] === XrefParser::ENTRY_COMPRESSED) {
                $compressed[$entry['streamObject'] ?? 0][] = $number;
                continue;
            }

            $pattern = '/\G[\x00\s]{0,16}+([0-9]{1,10})[\x00\s]{1,16}+([0-9]{1,5})[\x00\s]{1,16}+obj(?![a-zA-Z])/';
            if (
                $entry['offset'] < 0 || $entry['offset'] > strlen($this->content)
                || preg_match($pattern, $this->content, $match, 0, $entry['offset']) !== 1
                || (int) $match[1] !== $number || (int) $match[2] !== $entry['generation']
            ) {
                return $number;
            }
        }

        foreach ($compressed as $streamNumber => $numbers) {
            try {
                $stream = $this->getObjectStream($streamNumber);
            } catch (ParseException) {
                $stream = null;
            }
            $known = array_flip($stream['numbers'] ?? []);
            foreach ($numbers as $number) {
                if (!isset($known[$number])) {
                    return $number;
                }
            }
        }

        return null;
    }

    /**
     * Check if a reader that ignores the cross-reference data, because it finds it
     * damaged, would see other versions of the objects than this parser does.
     */
    public function hasConflictingObjects(): bool
    {
        foreach ($this->xref as $number => $entry) {
            if ($number === 0 || $entry['type'] === XrefParser::ENTRY_FREE) {
                continue;
            }
            $scanned = $this->findScannedEntry($number);
            if (
                $scanned === null || $scanned['type'] !== $entry['type']
                || ($scanned['streamObject'] ?? null) !== ($entry['streamObject'] ?? null)
                || ($entry['type'] === XrefParser::ENTRY_IN_USE
                    && $scanned['offset'] !== $entry['offset'] + strspn($this->content, "\x00\t\n\x0C\r ", $entry['offset']))
            ) {
                return true;
            }
        }

        return false;
    }

    // ==================== Document ====================

    /**
     * Get the PDF version.
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * Get the trailer dictionary.
     */
    public function getTrailer(): ?PdfDictionary
    {
        return $this->trailer;
    }

    /**
     * Get the document catalog.
     */
    public function getCatalog(): ?PdfDictionary
    {
        $root = $this->trailer?->get('Root');
        $catalog = $root instanceof PdfReference ? $this->resolveReference($root) : null;

        return $catalog instanceof PdfDictionary ? $catalog : null;
    }

    /**
     * Get document info dictionary.
     */
    public function getInfo(): ?PdfDictionary
    {
        $info = $this->resolve($this->trailer?->get('Info'));

        return $info instanceof PdfDictionary ? $info : null;
    }

    /**
     * Get total number of objects.
     */
    public function getObjectCount(): int
    {
        return count($this->xref);
    }

    // ==================== Pages ====================

    /**
     * Get the number of pages.
     *
     * The pages are counted. The /Count entry of the file is not used, because it
     * can have any value.
     */
    public function getPageCount(): int
    {
        return count($this->collectPages());
    }

    /**
     * Get a specific page dictionary (0-based).
     *
     * Attributes inherited from the page tree (Resources, MediaBox, CropBox and
     * Rotate) are included. The dictionary is then a copy of the one returned by
     * getObject(). Repeated calls return the same instance.
     */
    public function getPage(int $pageNumber): ?PdfDictionary
    {
        return $this->collectPages()[$pageNumber]['dictionary'] ?? null;
    }

    /**
     * Get all page dictionaries, including inherited attributes.
     *
     * @return array<int, PdfDictionary>
     */
    public function getPages(): array
    {
        return array_column($this->collectPages(), 'dictionary');
    }

    /**
     * Get page reference by index (0-based).
     *
     * @return array{id: int, gen: int}|null
     */
    public function getPageReference(int $index): ?array
    {
        $reference = $this->collectPages()[$index]['reference'] ?? null;

        return $reference === null
            ? null
            : ['id' => $reference->getObjectNumber(), 'gen' => $reference->getGenerationNumber()];
    }

    /**
     * Walk through the page tree.
     *
     * @return list<array{dictionary: PdfDictionary, reference: PdfReference|null}>
     */
    private function collectPages(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }

        $pages = [];
        $visited = [];
        $stack = [['node' => $this->getCatalog()?->get('Pages'), 'inherited' => []]];

        while (($item = array_pop($stack)) !== null) {
            $node = $this->resolve($item['node']);
            if (!$node instanceof PdfDictionary) {
                continue;
            }

            $own = [];
            foreach (self::INHERITABLE as $key) {
                $value = $node->get($key);
                $resolved = $this->resolve($value);
                if ($value !== null && $resolved !== null && !$resolved instanceof PdfNull) {
                    $own[$key] = $value;
                }
            }

            $type = $node->getType();
            if ($type === 'Page' || !$node->has('Kids')) {
                if ($type === 'Pages') {
                    continue; // An empty node
                }

                $inherited = array_diff_key($item['inherited'], $own);
                if ($inherited !== []) {
                    $node = clone $node;
                    foreach ($inherited as $key => $value) {
                        $node->set($key, $value);
                    }
                }
                $pages[] = [
                    'dictionary' => $node,
                    'reference' => $item['node'] instanceof PdfReference ? $item['node'] : null,
                ];
                continue;
            }

            // A node may appear only once, which also stops cycles.
            $id = spl_object_id($node);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = $node;

            $kids = $this->resolve($node->get('Kids'));
            if ($kids instanceof PdfArray) {
                foreach (array_reverse($kids->getValue()) as $kid) {
                    $stack[] = ['node' => $kid, 'inherited' => $own + $item['inherited']];
                }
            }
        }

        return $this->pages = $pages;
    }

    // ==================== Objects ====================

    /**
     * Get an object by object number.
     *
     * @param int|null $generationNumber If given, objects with another generation
     *                                   number are treated as missing
     */
    public function getObject(int $objectNumber, ?int $generationNumber = null): ?PdfObject
    {
        $entry = $this->xref[$objectNumber] ?? null;
        if ($entry === null || $entry['type'] === XrefParser::ENTRY_FREE) {
            return null;
        }

        if (!array_key_exists($objectNumber, $this->objectCache)) {
            if (isset($this->loading[$objectNumber])) {
                return null; // The object depends on itself.
            }

            $this->loading[$objectNumber] = true;
            try {
                $this->objectCache[$objectNumber] = $this->loadObject($objectNumber, $entry);
            } finally {
                unset($this->loading[$objectNumber]);
            }
        }

        $object = $this->objectCache[$objectNumber];

        if (
            $generationNumber !== null
            && $generationNumber !== $this->xref[$objectNumber]['generation']
            // Accept what the object itself says if the entry disagrees.
            && $generationNumber !== $object?->getGenerationNumber()
        ) {
            return null;
        }

        return $object;
    }

    /**
     * Read the object behind a cross-reference entry.
     *
     * @param array{type: string, offset: int, generation: int, streamObject?: int, index?: int} $entry
     */
    private function loadObject(int $objectNumber, array $entry): ?PdfObject
    {
        $error = null;
        try {
            $object = $this->readEntry($objectNumber, $entry);
            if ($object !== null) {
                return $object;
            }
        } catch (ParseException $e) {
            $error = $e;
        }

        $scanned = $this->findScannedEntry($objectNumber);
        if ($scanned !== null && $scanned !== $entry) {
            $object = $this->readEntry($objectNumber, $scanned);
            $this->xref[$objectNumber] = $scanned;
            $this->repaired = true;

            return $object;
        }

        // If the scan did not find the object, the entry points to something
        // else and the object is missing. All other errors are real.
        if ($error !== null && ($scanned !== null || $entry['type'] === XrefParser::ENTRY_COMPRESSED)) {
            throw $error;
        }

        return null;
    }

    /**
     * @param array{type: string, offset: int, generation: int, streamObject?: int, index?: int} $entry
     * @return PdfObject|null Null if there is another object in that place, or none
     */
    private function readEntry(int $objectNumber, array $entry): ?PdfObject
    {
        if ($entry['type'] === XrefParser::ENTRY_COMPRESSED) {
            return $this->readCompressedObject($objectNumber, $entry['streamObject'] ?? 0, $entry['index'] ?? 0);
        }

        return $this->readObjectAt($entry['offset'], $objectNumber);
    }

    /**
     * Read and decrypt an indirect object at an offset.
     *
     * @return PdfObject|null Null if the object there has another number
     */
    private function readObjectAt(int $offset, int $objectNumber): ?PdfObject
    {
        $this->lexer->setPosition($offset);
        $result = $this->objectParser->parseIndirectObject();
        if ($result['objectNumber'] !== $objectNumber) {
            return null;
        }

        $object = $result['object'];
        $encrypt = $this->trailer?->get('Encrypt');
        $isEncryptDictionary = $encrypt instanceof PdfReference && $encrypt->getObjectNumber() === $objectNumber;

        if ($this->decryptor !== null && !$isEncryptDictionary) {
            $object = $this->decryptor->decryptObject($object, $objectNumber, $result['generationNumber']);
            $object->setIndirect($objectNumber, $result['generationNumber']);
        }

        return $object;
    }

    /**
     * Read an object from an object stream.
     *
     * Only called for the stream and index named by the current cross-reference
     * entry. The stream may have older versions of other objects in it.
     *
     * @return PdfObject|null Null if the stream or the object in it is missing
     */
    private function readCompressedObject(int $objectNumber, int $streamNumber, int $index): ?PdfObject
    {
        $stream = $this->getObjectStream($streamNumber);
        if ($stream === null) {
            return null;
        }

        if (($stream['numbers'][$index] ?? null) !== $objectNumber) {
            // Some producers get the index wrong. The last one counts.
            $index = array_search($objectNumber, array_reverse($stream['numbers'], true), true);
            if ($index === false) {
                return null;
            }
        }

        $stream['lexer']->setPosition($stream['first'] + $stream['offsets'][$index]);
        $object = $stream['parser']->parse();
        if ($object instanceof PdfName || $object instanceof PdfNull || $object instanceof PdfBoolean) {
            // These are shared instances, which must not get a number.
            $object = clone $object;
        }

        // The stream was decrypted as a whole; its strings are not encrypted again.
        return $object->setIndirect($objectNumber, 0);
    }

    /**
     * Get an opened object stream.
     *
     * @return array{parser: ObjectParser, lexer: Lexer, first: int, numbers: list<int>, offsets: list<int>}|null
     */
    private function getObjectStream(int $streamNumber): ?array
    {
        $opened = $this->objectStreams[$streamNumber] ?? null;
        if ($opened !== null) {
            unset($this->objectStreams[$streamNumber]);
            return $this->objectStreams[$streamNumber] = $opened;
        }

        // An object stream cannot be inside another one.
        $isStream = ($this->xref[$streamNumber]['type'] ?? null) === XrefParser::ENTRY_IN_USE;
        $object = $isStream ? $this->getObject($streamNumber) : null;
        if (!$object instanceof PdfStream) {
            return null;
        }

        // Keep the most recently used streams, up to the size limit in total.
        $this->objectStreams[$streamNumber] = $opened = $this->openObjectStream($object);
        $size = 0;
        foreach ($this->objectStreams as $stream) {
            $size += $stream['lexer']->getLength();
        }
        foreach ($this->objectStreams as $number => $stream) {
            if ($size <= $this->streamParser->getMaxDecodedSize()) {
                break;
            }
            $size -= $stream['lexer']->getLength();
            unset($this->objectStreams[$number]);
        }

        return $opened;
    }

    /**
     * Decode an object stream and read its table of objects.
     *
     * @return array{parser: ObjectParser, lexer: Lexer, first: int, numbers: list<int>, offsets: list<int>}
     */
    private function openObjectStream(PdfStream $stream): array
    {
        $count = $this->resolve($stream->get('N'));
        $first = $this->resolve($stream->get('First'));
        $count = $count instanceof PdfNumber ? $count->toInt() : 0;
        $first = $first instanceof PdfNumber ? $first->toInt() : 0;

        $data = $this->streamParser->decode($stream);
        $this->objectStreamBytes += strlen($data);
        if ($this->objectStreamBytes / self::OBJECT_STREAM_BUDGET > $this->streamParser->getMaxDecodedSize()) {
            throw new ParseException('The object streams are too large');
        }

        if ($first < 0 || $first > strlen($data)) {
            throw ParseException::corruptedFile('Invalid object stream');
        }

        $numbers = [];
        $offsets = [];
        $count = min($count, $this->xrefParser->getEntryLimit());
        $header = new Lexer(substr($data, 0, $first));
        try {
            for ($i = 0; $i < $count; $i++) {
                $number = (int) $header->readNumber();
                $offset = (int) $header->readNumber();
                $numbers[] = $number;
                $offsets[] = max(0, $offset);
            }
        } catch (ParseException) {
            // Fewer objects than declared; use those that are there.
        }

        $lexer = new Lexer($data);

        return [
            'parser' => new ObjectParser($lexer),
            'lexer' => $lexer,
            'first' => $first,
            'numbers' => $numbers,
            'offsets' => $offsets,
        ];
    }

    /**
     * Find the value of an indirect stream length while the stream is being read.
     */
    private function resolveLength(PdfReference $reference): ?int
    {
        $position = $this->lexer->getPosition();
        try {
            $length = $this->resolveReference($reference);
        } catch (ParseException) {
            $length = null;
        } finally {
            $this->lexer->setPosition($position);
        }

        return $length instanceof PdfNumber ? $length->toInt() : null;
    }

    /**
     * Resolve an indirect reference to its object.
     *
     * If that object is a reference as well, it is followed too. The result is
     * null if the object is missing or the references lead back to themselves.
     */
    public function resolveReference(PdfReference $ref): ?PdfObject
    {
        $object = $ref;
        for ($i = 0; $object instanceof PdfReference; $i++) {
            if ($i === self::MAX_REFERENCE_CHAIN) {
                return null;
            }
            $object = $this->getObject($object->getObjectNumber(), $object->getGenerationNumber());
        }

        return $object;
    }

    private function resolve(?PdfObject $object): ?PdfObject
    {
        return $object instanceof PdfReference ? $this->resolveReference($object) : $object;
    }

    /**
     * Recursively resolve all references in an object.
     *
     * References that lead back to an object that is being resolved stay
     * references, as do those nested deeper than 500 levels. Objects that are
     * used several times are shared instances in the result.
     */
    public function resolveAll(PdfObject $object): PdfObject
    {
        $resolved = [];

        return $this->resolveRecursively($object, $resolved, 0);
    }

    /**
     * @param array<string, PdfObject|null> $resolved Results by reference; null while
     *                                                the object is being resolved
     */
    private function resolveRecursively(PdfObject $object, array &$resolved, int $depth): PdfObject
    {
        if ($depth > self::MAX_RESOLVE_DEPTH) {
            return $object;
        }

        if ($object instanceof PdfReference) {
            $key = $object->getKey();
            if (!array_key_exists($key, $resolved)) {
                $resolved[$key] = null;
                $target = $this->resolveReference($object);
                $resolved[$key] = $target === null
                    ? $object
                    : $this->resolveRecursively($target, $resolved, $depth + 1);
            }

            return $resolved[$key] ?? $object;
        }

        if ($object instanceof PdfDictionary) {
            $result = new PdfDictionary();
            foreach ($object->getValue() as $key => $value) {
                $result->set((string) $key, $this->resolveRecursively($value, $resolved, $depth + 1));
            }
            return $result;
        }

        if ($object instanceof PdfArray) {
            $items = [];
            foreach ($object->getValue() as $value) {
                $items[] = $this->resolveRecursively($value, $resolved, $depth + 1);
            }
            return new PdfArray($items);
        }

        return $object;
    }

    /**
     * Decode a content stream.
     *
     * @throws ParseException if the data is damaged or exceeds the size limit
     */
    public function decodeStream(PdfStream $stream): string
    {
        return $this->streamParser->decode($stream);
    }

    /**
     * Get page content stream(s) decoded (0-based).
     */
    public function getPageContent(int $pageNumber): string
    {
        $contents = $this->resolve($this->getPage($pageNumber)?->get('Contents'));

        // Single stream
        if ($contents instanceof PdfStream) {
            return $this->streamParser->decode($contents);
        }

        // Array of streams
        $result = '';
        foreach ($contents instanceof PdfArray ? $contents->getValue() : [] as $item) {
            $stream = $this->resolve($item);
            if ($stream instanceof PdfStream) {
                $result .= $this->streamParser->decode($stream) . "\n";
                // The same stream can be listed any number of times.
                if (strlen($result) > $this->streamParser->getMaxDecodedSize()) {
                    throw new ParseException('The page content exceeds the decoded size limit');
                }
            }
        }

        return $result;
    }

    // ==================== Encryption ====================

    /**
     * Check if the file is encrypted.
     *
     * This describes the file, not the objects: those are always decrypted.
     */
    public function isEncrypted(): bool
    {
        $encrypt = $this->trailer?->get('Encrypt');

        return $encrypt !== null && !$encrypt instanceof PdfNull;
    }

    /**
     * Check if the file is encrypted and its objects are returned decrypted.
     *
     * Code that copies objects into a new, unencrypted file can do so if this is
     * true or isEncrypted() is false. Code that appends to the file cannot.
     */
    public function isDecrypted(): bool
    {
        return $this->decryptor !== null;
    }

    /**
     * Allow copying the decrypted objects into a file without protection.
     *
     * @internal See PdfDocument::removeEncryption()
     */
    public function removeProtection(): void
    {
        if ($this->isEncrypted() && !$this->isDecrypted()) {
            throw new ParseException('The document is not decrypted');
        }
        $this->isProtectionRemoved = true;
    }

    /**
     * @internal
     */
    public function isProtectionRemoved(): bool
    {
        return $this->isProtectionRemoved;
    }

    /**
     * Check if the document was opened with the owner password.
     *
     * Always false for documents that are not encrypted.
     */
    public function isOwnerAuthenticated(): bool
    {
        return $this->decryptor?->isOwnerAuthenticated() ?? false;
    }

    /**
     * Get the permissions set in an encrypted document, or null without encryption.
     *
     * The parser does not enforce them.
     */
    public function getPermissions(): ?Permissions
    {
        return $this->decryptor?->getPermissions();
    }

    /**
     * Get encryption dictionary.
     */
    public function getEncryptDict(): ?PdfDictionary
    {
        $encrypt = $this->resolve($this->trailer?->get('Encrypt'));

        return $encrypt instanceof PdfDictionary ? $encrypt : null;
    }

    // ==================== Structure ====================

    /**
     * Get all cross-reference entries.
     *
     * @return array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>
     */
    public function getXref(): array
    {
        return $this->xref;
    }

    /**
     * Check if PDF is linearized.
     */
    public function isLinearized(): bool
    {
        // Linearization dict should be the first object
        $this->lexer->setPosition(0);
        $this->lexer->readLine(); // Skip header
        $this->lexer->skipWhitespace();

        // Look for linearization dictionary
        $char = $this->lexer->peek();
        if ($char === null || !ctype_digit($char)) {
            return false;
        }

        try {
            $object = $this->objectParser->parseIndirectObject()['object'];
        } catch (ParseException) {
            return false;
        }

        return $object instanceof PdfDictionary && $object->has('Linearized');
    }

    /**
     * Get next available object ID.
     */
    public function getNextObjectId(): int
    {
        return $this->xref === [] ? 1 : max(array_keys($this->xref)) + 1;
    }

    /**
     * Get root catalog reference.
     *
     * @return array{id: int, gen: int}|null
     */
    public function getRootReference(): ?array
    {
        $root = $this->trailer?->get('Root');

        return $root instanceof PdfReference
            ? ['id' => $root->getObjectNumber(), 'gen' => $root->getGenerationNumber()]
            : null;
    }

    /**
     * Get document root catalog.
     */
    public function getRoot(): ?PdfDictionary
    {
        return $this->getCatalog();
    }
}
