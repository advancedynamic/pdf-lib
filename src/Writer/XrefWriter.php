<?php

declare(strict_types=1);

namespace PdfLib\Writer;

use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;

/**
 * Writes PDF cross-reference tables and streams.
 */
final class XrefWriter
{
    /**
     * Use traditional xref table format.
     */
    public const FORMAT_TABLE = 'table';

    /**
     * Use cross-reference stream format (PDF 1.5+).
     */
    public const FORMAT_STREAM = 'stream';

    private string $format = self::FORMAT_TABLE;

    private ObjectWriter $objectWriter;

    public function __construct()
    {
        $this->objectWriter = new ObjectWriter();
    }

    /**
     * Set the xref format to use.
     */
    public function setFormat(string $format): self
    {
        if ($format !== self::FORMAT_TABLE && $format !== self::FORMAT_STREAM) {
            throw new \InvalidArgumentException("Unknown cross-reference format: $format");
        }

        $this->format = $format;
        return $this;
    }

    /**
     * Get the xref format in use.
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Write cross-reference section and trailer.
     *
     * @param array<int, array{offset: int, generation: int, inUse: bool}> $entries
     * @param int $startxref Offset at which the section will be placed
     * @param int|null $xrefObjectNumber Object number for the xref stream; the first
     *                                   number after $entries and /Size if null
     */
    public function write(
        array $entries,
        PdfDictionary $trailer,
        int $startxref,
        ?int $xrefObjectNumber = null
    ): string {
        if ($this->format === self::FORMAT_STREAM) {
            return $this->writeXrefStream($entries, $trailer, $startxref, $xrefObjectNumber);
        }

        return $this->writeXrefTable($entries, $trailer);
    }

    /**
     * Write traditional xref table format.
     *
     * @param array<int, array{offset: int, generation: int, inUse: bool}> $entries
     */
    private function writeXrefTable(array $entries, PdfDictionary $trailer): string
    {
        // Sort entries by object number
        ksort($entries);

        // Group into contiguous subsections
        $subsections = $this->groupIntoSubsections($entries);

        $output = "xref\n";

        foreach ($subsections as $subsection) {
            $firstObjNum = $subsection['first'];
            $count = count($subsection['entries']);
            $output .= "$firstObjNum $count\n";

            foreach ($subsection['entries'] as $entry) {
                if ($entry['offset'] < 0 || $entry['offset'] > 9999999999) {
                    throw new WriteException('Offset does not fit in a cross-reference table');
                }
                $offset = str_pad((string) $entry['offset'], 10, '0', STR_PAD_LEFT);
                $generation = str_pad((string) $entry['generation'], 5, '0', STR_PAD_LEFT);
                $flag = $entry['inUse'] ? 'n' : 'f';
                $output .= "$offset $generation $flag \n"; // Note: 20 bytes including trailing space and newline
            }
        }

        // Write trailer
        $output .= "trailer\n";
        $output .= $this->objectWriter->write($trailer) . "\n";

        return $output;
    }

    /**
     * Write xref stream format (PDF 1.5+).
     *
     * @param array<int, array{offset: int, generation: int, inUse: bool}> $entries
     */
    private function writeXrefStream(
        array $entries,
        PdfDictionary $trailer,
        int $startxref,
        ?int $xrefObjectNumber
    ): string {
        $size = $trailer->get('Size');
        $size = $size instanceof PdfNumber ? $size->toInt() : 0;
        $highest = $entries === [] ? -1 : max(array_keys($entries));
        $xrefObjectNumber ??= max($size, $highest + 1, 1);

        if (isset($entries[$xrefObjectNumber])) {
            throw WriteException::invalidObject("xref stream reusing object number $xrefObjectNumber");
        }

        // The stream is an indirect object itself and needs an entry too.
        $entries[$xrefObjectNumber] = [
            'offset' => $startxref,
            'generation' => 0,
            'inUse' => true,
        ];
        ksort($entries);

        $w1 = 1; // Type field (always 1 byte)
        $w2 = $this->bytesNeeded(max(array_column($entries, 'offset')));
        $w3 = 2; // Generation number never exceeds 65535

        $index = [];
        $streamData = '';
        foreach ($this->groupIntoSubsections($entries) as $subsection) {
            $index[] = $subsection['first'];
            $index[] = count($subsection['entries']);

            foreach ($subsection['entries'] as $entry) {
                // Type: 0 = free, 1 = in use
                $streamData .= chr($entry['inUse'] ? 1 : 0);

                // Field 2: offset (for type 1) or next free object (for type 0)
                $streamData .= $this->encodeInt($entry['offset'], $w2);

                // Field 3: generation number
                $streamData .= $this->encodeInt($entry['generation'], $w3);
            }
        }

        $compressedData = gzcompress($streamData, 9);
        if ($compressedData === false) {
            throw WriteException::compressionError('FlateDecode compression failed');
        }

        $xrefDict = clone $trailer;
        $xrefDict->set('Type', PdfName::create('XRef'));
        $xrefDict->set('Size', PdfNumber::int(max($size, $highest + 1, $xrefObjectNumber + 1)));
        $xrefDict->set('W', PdfArray::fromValues([$w1, $w2, $w3]));
        $xrefDict->set('Index', PdfArray::fromValues($index));
        $xrefDict->set('Filter', PdfName::create('FlateDecode'));

        return $this->objectWriter->writeIndirect(
            PdfStream::fromEncoded($xrefDict, $compressedData),
            $xrefObjectNumber
        );
    }

    /**
     * Group entries into contiguous subsections.
     *
     * @param array<int, array{offset: int, generation: int, inUse: bool}> $entries
     * @return array<int, array{first: int, entries: array<int, array{offset: int, generation: int, inUse: bool}>}>
     */
    private function groupIntoSubsections(array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $subsections = [];
        $objNums = array_keys($entries);
        sort($objNums);

        $currentFirst = $objNums[0];
        $currentEntries = [];
        $lastObjNum = $currentFirst - 1;

        foreach ($objNums as $objNum) {
            if ($objNum !== $lastObjNum + 1) {
                // Start new subsection
                if (!empty($currentEntries)) {
                    $subsections[] = [
                        'first' => $currentFirst,
                        'entries' => $currentEntries,
                    ];
                }
                $currentFirst = $objNum;
                $currentEntries = [];
            }

            $currentEntries[] = $entries[$objNum];
            $lastObjNum = $objNum;
        }

        // Add final subsection
        $subsections[] = [
            'first' => $currentFirst,
            'entries' => $currentEntries,
        ];

        return $subsections;
    }

    /**
     * Calculate bytes needed to represent a value.
     */
    private function bytesNeeded(int $value): int
    {
        $bytes = 1;
        while ($value > 0xFF) {
            $value >>= 8;
            $bytes++;
        }

        return $bytes;
    }

    /**
     * Encode an integer as big-endian bytes.
     */
    private function encodeInt(int $value, int $bytes): string
    {
        $result = '';
        for ($i = $bytes - 1; $i >= 0; $i--) {
            $result .= chr(($value >> ($i * 8)) & 0xFF);
        }
        return $result;
    }

    /**
     * Create a basic trailer dictionary.
     *
     * @param string|null $id Identifier bytes, used for both parts of /ID
     */
    public function createTrailer(
        int $size,
        PdfReference $root,
        ?PdfReference $info = null,
        ?string $id = null,
        ?PdfReference $encrypt = null
    ): PdfDictionary {
        $trailer = new PdfDictionary();
        $trailer->set('Size', PdfNumber::int($size));
        $trailer->set('Root', $root);

        if ($info !== null) {
            $trailer->set('Info', $info);
        }

        if ($id !== null) {
            // ID is an array of two identical strings for new documents
            $idArray = PdfArray::fromValues([
                \PdfLib\Parser\Object\PdfString::hex($id),
                \PdfLib\Parser\Object\PdfString::hex($id),
            ]);
            $trailer->set('ID', $idArray);
        }

        if ($encrypt !== null) {
            $trailer->set('Encrypt', $encrypt);
        }

        return $trailer;
    }

    /**
     * Generate a document ID (32 hexadecimal characters).
     */
    public function generateId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
