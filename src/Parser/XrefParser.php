<?php

declare(strict_types=1);

namespace PdfLib\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfStream;

/**
 * Parses PDF cross-reference tables and streams.
 *
 * The cross-reference table maps object numbers to their byte offsets in the file.
 * PDF 1.5+ supports cross-reference streams as an alternative to traditional xref tables.
 */
final class XrefParser
{
    /**
     * Cross-reference entry for an object in use.
     */
    public const ENTRY_IN_USE = 'n';

    /**
     * Cross-reference entry for a free object.
     */
    public const ENTRY_FREE = 'f';

    /**
     * Cross-reference entry for a compressed object (in object stream).
     */
    public const ENTRY_COMPRESSED = 'c';

    /**
     * Highest object number conforming readers have to support (ISO 32000, Annex C).
     */
    public const MAX_OBJECT_NUMBER = 8388607;

    /**
     * Number of entries accepted for any file, however small.
     */
    private const MIN_ENTRY_LIMIT = 100000;

    /**
     * How often all sections together may use up the entry limit. Updates that
     * repeat the whole table need more than one.
     */
    private const ENTRY_BUDGET = 10;

    private readonly StreamParser $streamParser;

    /**
     * Entries and decoded bytes of all sections read so far.
     */
    private int $entryCount = 0;
    private int $decodedBytes = 0;

    public function __construct(
        private readonly Lexer $lexer,
        private readonly ObjectParser $objectParser,
        ?StreamParser $streamParser = null,
    ) {
        $this->streamParser = $streamParser ?? new StreamParser();
    }

    /**
     * Get the maximum number of entries accepted for this file.
     *
     * Compressed cross-reference data can declare millions of objects in a few
     * bytes. A real object needs at least some bytes in the file.
     */
    public function getEntryLimit(): int
    {
        return min(self::MAX_OBJECT_NUMBER + 1, max(self::MIN_ENTRY_LIMIT, intdiv($this->lexer->getLength(), 2)));
    }

    /**
     * Parse cross-reference table or stream at current position.
     *
     * @return array{entries: array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>, trailer: PdfDictionary}
     */
    public function parse(): array
    {
        $this->lexer->skipWhitespace();

        // Check if this is a traditional xref table or an xref stream
        if ($this->lexer->matchKeyword('xref')) {
            return $this->parseTraditionalXref();
        }

        // Must be an xref stream (PDF 1.5+)
        return $this->parseXrefStream();
    }

    /**
     * Parse traditional xref table format.
     *
     * @return array{entries: array<int, array{type: string, offset: int, generation: int}>, trailer: PdfDictionary}
     */
    private function parseTraditionalXref(): array
    {
        $this->lexer->skipKeyword('xref');

        $entries = [];

        // Parse subsections
        while (true) {
            $this->lexer->skipWhitespace();

            // Check for trailer keyword
            if ($this->lexer->matchKeyword('trailer')) {
                break;
            }

            // Read first object number and count
            $firstObject = $this->lexer->readNumber();
            $count = $this->lexer->readNumber();
            $this->assertSubsection($firstObject, $count);

            $this->countEntries($count);

            for ($i = 0; $i < $count; $i++) {
                // An entry has 20 bytes, but the line ending and the padding vary.
                $start = $this->lexer->getPosition();
                $line = $this->lexer->getSubstring($start, 64);
                if (preg_match('/^[\x00\s]*+(\d{1,18})[ \t]++(\d{1,10})[ \t]++([nf])(?![a-zA-Z])/', $line, $match) !== 1) {
                    throw ParseException::invalidXref("Invalid entry for object " . ($firstObject + $i));
                }
                $this->lexer->setPosition($start + strlen($match[0]));

                $entries[$firstObject + $i] = [
                    'type' => $match[3] === 'n' ? self::ENTRY_IN_USE : self::ENTRY_FREE,
                    'offset' => (int) $match[1],
                    'generation' => (int) $match[2],
                ];
            }

            if (count($entries) > $this->getEntryLimit()) {
                throw ParseException::invalidXref('Too many entries');
            }
        }

        // Parse trailer dictionary
        $this->lexer->skipKeyword('trailer');
        $this->lexer->skipWhitespace();

        $trailer = $this->objectParser->parseDictionary();

        return [
            'entries' => $entries,
            'trailer' => $trailer,
        ];
    }

    /**
     * Limit the work for all sections of a file together.
     *
     * A short file can have thousands of sections that all name the same data.
     */
    private function countEntries(int $count): void
    {
        $this->entryCount += $count;
        if ($this->entryCount > self::ENTRY_BUDGET * $this->getEntryLimit()) {
            throw ParseException::invalidXref('Too many entries in all sections');
        }
    }

    /**
     * Parse cross-reference stream (PDF 1.5+).
     *
     * @return array{entries: array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>, trailer: PdfDictionary}
     */
    private function parseXrefStream(): array
    {
        // Parse the stream object
        $result = $this->objectParser->parseIndirectObject();
        $stream = $result['object'];

        if (!$stream instanceof PdfStream) {
            throw ParseException::invalidXref('Expected xref stream');
        }

        $dict = $stream->getDictionary();

        // Verify type
        $type = $dict->getType();
        if ($type !== 'XRef') {
            throw ParseException::invalidXref('Invalid xref stream type');
        }

        $widths = $this->getWidths($dict);

        // Decode stream data
        $data = $this->streamParser->decode($stream);
        $this->decodedBytes += strlen($data);
        if ($this->decodedBytes > $this->streamParser->getMaxDecodedSize()) {
            throw ParseException::invalidXref('The cross-reference streams are too large');
        }
        $entries = $this->parseXrefStreamEntries($data, $widths, $this->getSubsections($dict));

        return [
            'entries' => $entries,
            'trailer' => $dict,
        ];
    }

    /**
     * Check the range of a subsection.
     *
     * @phpstan-assert int<0, 8388607> $first
     * @phpstan-assert int<0, 8388608> $count
     */
    private function assertSubsection(int|float $first, int|float $count): void
    {
        if (
            !is_int($first) || !is_int($count) || $first < 0 || $count < 0
            || $first > self::MAX_OBJECT_NUMBER || $count > self::MAX_OBJECT_NUMBER + 1 - $first
        ) {
            throw ParseException::invalidXref("Invalid subsection $first $count");
        }
    }

    /**
     * Get the widths of the fields of an entry from /W.
     *
     * @return array{int, int, int}
     */
    private function getWidths(PdfDictionary $dict): array
    {
        $array = $dict->get('W');
        $widths = [];
        for ($i = 0; $i < 3; $i++) {
            $width = $array instanceof PdfArray ? $array->get($i) : null;
            if (!$width instanceof PdfNumber || $width->toInt() < 0 || $width->toInt() > 8) {
                throw ParseException::invalidXref('Invalid W array in xref stream');
            }
            $widths[] = $width->toInt();
        }

        if ($widths[1] === 0) {
            throw ParseException::invalidXref('Invalid W array in xref stream');
        }

        return [$widths[0], $widths[1], $widths[2]];
    }

    /**
     * Get the subsections from /Index, or the default from /Size.
     *
     * @return list<array{first: int, count: int}>
     */
    private function getSubsections(PdfDictionary $dict): array
    {
        $index = $dict->get('Index');
        if ($index instanceof PdfArray) {
            $numbers = $index->getValue();
        } else {
            $numbers = [PdfNumber::int(0), $dict->get('Size')];
        }

        $subsections = [];
        foreach (array_chunk($numbers, 2) as $pair) {
            $first = $pair[0];
            $count = $pair[1] ?? null;
            if (!$first instanceof PdfNumber || !$count instanceof PdfNumber) {
                throw ParseException::invalidXref('Invalid Index array in xref stream');
            }
            $first = $first->getValue();
            $count = $count->getValue();
            $this->assertSubsection($first, $count);
            $subsections[] = ['first' => $first, 'count' => $count];
        }

        return $subsections;
    }

    /**
     * Parse entries from xref stream data.
     *
     * Reading stops at the end of the data, whatever number of entries is declared.
     *
     * @param string $data Decoded stream data
     * @param array{int, int, int} $w Field widths
     * @param list<array{first: int, count: int}> $subsections
     * @return array<int, array{type: string, offset: int, generation: int, streamObject?: int, index?: int}>
     */
    private function parseXrefStreamEntries(string $data, array $w, array $subsections): array
    {
        $entries = [];
        $offset = 0;
        $entrySize = $w[0] + $w[1] + $w[2];
        $available = intdiv(strlen($data), $entrySize);
        $limit = $this->getEntryLimit();

        foreach ($subsections as $subsection) {
            $count = min($subsection['count'], $available);
            $available -= $count;

            if ($count > $limit - count($entries)) {
                throw ParseException::invalidXref('Too many entries');
            }
            $this->countEntries($count);

            for ($i = 0; $i < $count; $i++) {
                // The type defaults to 1 (in use) if its width is 0
                $type = $w[0] === 0 ? 1 : $this->readField($data, $offset, $w[0]);
                $field2 = $this->readField($data, $offset + $w[0], $w[1]);
                $field3 = $this->readField($data, $offset + $w[0] + $w[1], $w[2]);
                $offset += $entrySize;

                $entries[$subsection['first'] + $i] = match ($type) {
                    1 => [
                        'type' => self::ENTRY_IN_USE,
                        'offset' => $field2, // Byte offset
                        'generation' => $field3, // Generation number
                    ],
                    2 => [
                        'type' => self::ENTRY_COMPRESSED,
                        'offset' => 0,
                        'generation' => 0,
                        'streamObject' => $field2, // Object stream number
                        'index' => $field3, // Index within stream
                    ],
                    // 0 is a free object. Unknown types stand for the null
                    // object, which has the same effect.
                    default => [
                        'type' => self::ENTRY_FREE,
                        'offset' => $field2, // Next free object number
                        'generation' => $field3, // Generation for next use
                    ],
                };
            }
        }

        return $entries;
    }

    /**
     * Read a field value from stream data.
     */
    private function readField(string $data, int $offset, int $width): int
    {
        $value = 0;
        for ($i = 0; $i < $width; $i++) {
            $value = ($value << 8) | ord($data[$offset + $i]);
        }

        return $value;
    }

    /**
     * Find the startxref position in the file.
     */
    public function findStartXref(): int
    {
        // Search backwards from end of file for 'startxref'
        $pos = $this->lexer->searchBackward('startxref', $this->lexer->getLength());
        if ($pos === -1) {
            throw ParseException::corruptedFile('Could not find startxref marker');
        }

        // Position after 'startxref' keyword
        $this->lexer->setPosition($pos + 9);

        // Read the xref offset
        $xrefOffset = $this->lexer->readNumber();
        if (!is_int($xrefOffset)) {
            throw ParseException::corruptedFile('Invalid startxref value');
        }

        return $xrefOffset;
    }
}
