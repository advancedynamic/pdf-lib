<?php

declare(strict_types=1);

namespace PdfLib\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;

/**
 * Decodes PDF stream data using various filters.
 *
 * Supported filters:
 * - FlateDecode (zlib compression)
 * - ASCIIHexDecode (hexadecimal encoding)
 * - ASCII85Decode (base-85 encoding)
 * - LZWDecode (LZW compression)
 * - RunLengthDecode (run-length encoding)
 *
 * Filters can be chained (applied in sequence). The output of every single
 * filter is limited, because a small file can expand to any size.
 */
final class StreamParser
{
    /**
     * Default limit for the decoded size of one stream: 100 MiB.
     */
    public const DEFAULT_MAX_DECODED_SIZE = 104857600;

    /**
     * Maximum number of filters applied to one stream.
     */
    private const MAX_FILTERS = 16;

    /**
     * Compressed bytes inflated between two checks of the limit. Deflate expands
     * at most about 1032 times, so one step adds less than 9 MiB.
     */
    private const INFLATE_CHUNK = 8192;

    /**
     * @param int $maxDecodedSize Maximum number of bytes that any filter may return
     * @param (\Closure(PdfReference): ?PdfObject)|null $resolver Resolves references in
     *        /Filter and /DecodeParms
     */
    public function __construct(
        private readonly int $maxDecodedSize = self::DEFAULT_MAX_DECODED_SIZE,
        private readonly ?\Closure $resolver = null,
    ) {
        if ($maxDecodedSize < 1) {
            throw new \InvalidArgumentException('The maximum decoded size must be at least 1 byte');
        }
    }

    /**
     * Get the maximum number of bytes that any filter may return.
     */
    public function getMaxDecodedSize(): int
    {
        return $this->maxDecodedSize;
    }

    /**
     * Decode a stream's data using its filter(s).
     *
     * Image formats (DCTDecode, JPXDecode, CCITTFaxDecode, JBIG2Decode) are not
     * decoded; for these the result is the image file data.
     *
     * @throws ParseException if the data is damaged or exceeds the size limit
     */
    public function decode(PdfStream $stream): string
    {
        $data = $stream->getData();

        if ($stream->isDecoded()) {
            return $data;
        }

        $filters = $this->getFilters($stream);
        if (count($filters) > self::MAX_FILTERS) {
            throw ParseException::unsupportedFeature('more than ' . self::MAX_FILTERS . ' filters on one stream');
        }
        $decodeParams = $this->getDecodeParams($stream);

        foreach ($filters as $index => $filter) {
            $data = $this->applyFilter($filter, $data, $decodeParams[$index] ?? null);
            $this->assertSize(strlen($data));
        }

        return $data;
    }

    /**
     * Encode data for a stream using specified filter(s).
     *
     * @param string|array<int, string> $filters
     */
    public function encode(string $data, string|array $filters): string
    {
        if (is_string($filters)) {
            $filters = [$filters];
        }

        // Apply filters in reverse order for encoding
        foreach (array_reverse($filters) as $filter) {
            $data = $this->applyEncode($filter, $data);
        }

        return $data;
    }

    /**
     * Apply a single decode filter.
     */
    private function applyFilter(string $filter, string $data, ?PdfDictionary $params): string
    {
        return match ($filter) {
            'FlateDecode', 'Fl' => $this->applyPredictor($this->inflate($data), $params),
            'ASCIIHexDecode', 'AHx' => $this->decodeASCIIHex($data),
            'ASCII85Decode', 'A85' => $this->decodeASCII85($data),
            'LZWDecode', 'LZW' => $this->decodeLZW($data, $params),
            'RunLengthDecode', 'RL' => $this->decodeRunLength($data),
            'DCTDecode', 'DCT' => $data, // JPEG - pass through
            'JPXDecode' => $data, // JPEG2000 - pass through
            'CCITTFaxDecode', 'CCF' => $data, // CCITT fax - pass through for now
            'JBIG2Decode' => $data, // JBIG2 - pass through for now
            'Crypt' => $data, // Handled by encryption layer
            default => throw ParseException::unsupportedFeature("Filter: $filter"),
        };
    }

    /**
     * Apply a single encode filter.
     */
    private function applyEncode(string $filter, string $data): string
    {
        return match ($filter) {
            'FlateDecode', 'Fl' => $this->encodeFlateDecode($data),
            'ASCIIHexDecode', 'AHx' => $this->encodeASCIIHex($data),
            'ASCII85Decode', 'A85' => $this->encodeASCII85($data),
            default => throw ParseException::unsupportedFeature("Encode filter: $filter"),
        };
    }

    /**
     * Refuse output above the configured limit.
     */
    private function assertSize(int $size): void
    {
        if ($size > $this->maxDecodedSize) {
            throw new ParseException("Decoded stream is larger than the limit of {$this->maxDecodedSize} bytes");
        }
    }

    /**
     * Follow a reference, if a resolver is available.
     */
    private function resolve(?PdfObject $object): ?PdfObject
    {
        return $object instanceof PdfReference && $this->resolver !== null
            ? ($this->resolver)($object)
            : $object;
    }

    /**
     * Get the names of the filters, in the order in which they are applied.
     *
     * @return list<string>
     */
    private function getFilters(PdfStream $stream): array
    {
        $filter = $this->resolve($stream->get(PdfName::FILTER));
        $filters = [];

        foreach ($filter instanceof PdfArray ? $filter->getValue() : [$filter] as $item) {
            $item = $this->resolve($item);
            if ($item instanceof PdfName) {
                $filters[] = $item->getValue();
            }
        }

        return $filters;
    }

    /**
     * Get decode parameters for each filter.
     *
     * @return list<PdfDictionary|null>
     */
    private function getDecodeParams(PdfStream $stream): array
    {
        $params = $this->resolve($stream->get('DecodeParms'));
        $result = [];

        foreach ($params instanceof PdfArray ? $params->getValue() : [$params] as $item) {
            $item = $this->resolve($item);
            $result[] = $item instanceof PdfDictionary ? $item : null;
        }

        return $result;
    }

    /**
     * Get an integer decode parameter.
     */
    private function getIntParam(?PdfDictionary $params, string $key, int $default): int
    {
        $value = $this->resolve($params?->get($key));

        return $value instanceof PdfNumber ? $value->toInt() : $default;
    }

    /**
     * Decompress zlib or raw deflate data.
     */
    private function inflate(string $data): string
    {
        if ($data === '') {
            return '';
        }

        $decoded = $this->tryInflate($data, 0, ZLIB_ENCODING_DEFLATE);
        if ($decoded === null && strlen($data) > 2 && (ord($data[0]) & 0x0F) === 8) {
            // Valid data followed by a damaged or missing checksum.
            $decoded = $this->tryInflate($data, 2, ZLIB_ENCODING_RAW);
        }
        $decoded ??= $this->tryInflate($data, 0, ZLIB_ENCODING_RAW);

        return $decoded ?? throw ParseException::corruptedFile('Failed to decode FlateDecode stream');
    }

    /**
     * @return string|null Null if the data is not complete and valid
     */
    private function tryInflate(string $data, int $offset, int $encoding): ?string
    {
        $context = inflate_init($encoding);
        if ($context === false) {
            throw new ParseException('Could not initialize decompression');
        }

        $result = '';
        $length = strlen($data);

        for (; $offset < $length; $offset += self::INFLATE_CHUNK) {
            $part = @inflate_add($context, substr($data, $offset, self::INFLATE_CHUNK));
            if ($part === false) {
                return null;
            }

            $this->assertSize(strlen($result) + strlen($part));
            $result .= $part;

            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                // Whatever follows, such as a line ending, is not part of the data.
                return $result;
            }
        }

        return null;
    }

    /**
     * Encode data with FlateDecode (zlib).
     */
    private function encodeFlateDecode(string $data): string
    {
        $encoded = gzcompress($data, 9);
        if ($encoded === false) {
            throw ParseException::corruptedFile('Failed to encode FlateDecode stream');
        }
        return $encoded;
    }

    /**
     * Decode ASCIIHexDecode data.
     */
    private function decodeASCIIHex(string $data): string
    {
        $data = substr($data, 0, strcspn($data, '>'));
        $data = str_replace(["\x00", "\t", "\n", "\x0C", "\r", ' '], '', $data);

        // Pad odd-length data
        if (strlen($data) % 2 !== 0) {
            $data .= '0';
        }

        if ($data !== '' && !ctype_xdigit($data)) {
            throw ParseException::corruptedFile('Invalid ASCIIHexDecode data');
        }

        return (string) hex2bin($data);
    }

    /**
     * Encode data with ASCIIHexDecode.
     */
    private function encodeASCIIHex(string $data): string
    {
        return strtoupper(bin2hex($data)) . '>';
    }

    /**
     * Decode ASCII85Decode data.
     */
    private function decodeASCII85(string $data): string
    {
        $data = str_replace(["\x00", "\t", "\n", "\x0C", "\r", ' '], '', $data);

        // Some producers add the "<~" prefix, which is not part of the format.
        $start = str_starts_with($data, '<~') ? 2 : 0;
        $data = substr($data, $start, strcspn($data, '~', $start));

        $result = '';
        $length = strlen($data);
        $i = 0;

        while ($i < $length) {
            // Handle 'z' shortcut for all zeros
            $zeros = strspn($data, 'z', $i);
            if ($zeros > 0) {
                $this->assertSize(strlen($result) + 4 * $zeros);
                $result .= str_repeat("\x00", 4 * $zeros);
                $i += $zeros;
                continue;
            }

            $chunk = substr($data, $i, 5);
            $count = strlen($chunk);
            $i += $count;

            // Missing characters count as "u", the highest digit.
            $chunk = str_pad($chunk, 5, 'u');
            $value = 0;
            for ($j = 0; $j < 5; $j++) {
                $digit = ord($chunk[$j]) - 33;
                if ($digit < 0 || $digit > 84) {
                    throw ParseException::corruptedFile('Invalid ASCII85Decode data');
                }
                $value = $value * 85 + $digit;
            }

            if ($count === 1 || $value > 0xFFFFFFFF) {
                throw ParseException::corruptedFile('Invalid ASCII85Decode data');
            }

            // Only output the appropriate number of bytes
            $result .= substr(pack('N', $value), 0, $count - 1);
        }

        return $result;
    }

    /**
     * Encode data with ASCII85Decode.
     */
    private function encodeASCII85(string $data): string
    {
        // PDF streams have no "<~" prefix, only the "~>" end marker.
        $result = '';

        foreach ($data === '' ? [] : str_split($data, 4) as $chunk) {
            $chunkLen = strlen($chunk);

            // Pad to 4 bytes and convert to a 32-bit value
            $chunk = str_pad($chunk, 4, "\x00");
            $value = (ord($chunk[0]) << 24) | (ord($chunk[1]) << 16) | (ord($chunk[2]) << 8) | ord($chunk[3]);

            // Handle all zeros
            if ($value === 0 && $chunkLen === 4) {
                $result .= 'z';
                continue;
            }

            // Encode to 5 ASCII85 characters
            $encoded = '';
            for ($j = 0; $j < 5; $j++) {
                $encoded = chr(($value % 85) + 33) . $encoded;
                $value = intdiv($value, 85);
            }

            // Only output the appropriate number of characters
            $result .= substr($encoded, 0, $chunkLen + 1);
        }

        return $result . '~>';
    }

    /**
     * Decode LZWDecode data.
     */
    private function decodeLZW(string $data, ?PdfDictionary $params): string
    {
        $earlyChange = $this->getIntParam($params, 'EarlyChange', 1) === 0 ? 0 : 1;

        return $this->applyPredictor($this->lzwDecode($data, $earlyChange), $params);
    }

    /**
     * LZW decompression implementation.
     *
     * Data without an end marker is accepted and ends with the last full code.
     */
    private function lzwDecode(string $data, int $earlyChange): string
    {
        $clearCode = 256;
        $eodCode = 257;

        $literals = [];
        for ($i = 0; $i < 256; $i++) {
            $literals[$i] = chr($i);
        }

        $result = '';
        $size = 0;
        $dictionary = $literals;
        $nextCode = 258;
        $codeLength = 9;
        $previous = null;

        $buffer = 0;
        $bits = 0;

        for ($position = 0, $length = strlen($data); $position < $length; $position++) {
            $buffer = (($buffer & 0xFFF) << 8) | ord($data[$position]);
            $bits += 8;
            if ($bits < $codeLength) {
                continue;
            }

            // A code is longer than a byte, so there is never more than one.
            $bits -= $codeLength;
            $code = ($buffer >> $bits) & ((1 << $codeLength) - 1);

            if ($code === $eodCode) {
                break;
            }

            if ($code === $clearCode) {
                $dictionary = $literals;
                $nextCode = 258;
                $codeLength = 9;
                $previous = null;
                continue;
            }

            if (isset($dictionary[$code])) {
                $entry = $dictionary[$code];
            } elseif ($code === $nextCode && $previous !== null) {
                $entry = $previous . $previous[0];
            } else {
                throw ParseException::corruptedFile('Invalid LZW code');
            }

            $size += strlen($entry);
            $this->assertSize($size);
            $result .= $entry;

            // Add new entry to dictionary
            if ($previous !== null && $nextCode < 4096) {
                $dictionary[$nextCode++] = $previous . $entry[0];

                // Increase code length if needed
                if ($nextCode >= (1 << $codeLength) - $earlyChange && $codeLength < 12) {
                    $codeLength++;
                }
            }

            $previous = $entry;
        }

        return $result;
    }

    /**
     * Decode RunLengthDecode data.
     */
    private function decodeRunLength(string $data): string
    {
        $result = '';
        $len = strlen($data);
        $i = 0;

        while ($i < $len) {
            $length = ord($data[$i]);
            $i++;

            if ($length === 128) {
                // End of data
                break;
            }

            if ($length < 128) {
                // Copy next (length + 1) bytes literally
                $result .= substr($data, $i, $length + 1);
                $i += $length + 1;
            } elseif ($i < $len) {
                // Repeat next byte (257 - length) times
                $result .= str_repeat($data[$i], 257 - $length);
                $i++;
            }

            $this->assertSize(strlen($result));
        }

        return $result;
    }

    /**
     * Apply predictor to decoded data (PNG/TIFF prediction).
     */
    private function applyPredictor(string $data, ?PdfDictionary $params): string
    {
        $predictor = $this->getIntParam($params, 'Predictor', 1);

        if ($predictor === 1) {
            return $data; // No prediction
        }

        if ($predictor !== 2 && ($predictor < 10 || $predictor > 15)) {
            throw ParseException::unsupportedFeature("Predictor: $predictor");
        }

        $columns = $this->getIntParam($params, 'Columns', 1);
        $colors = $this->getIntParam($params, 'Colors', 1);
        $bitsPerComponent = $this->getIntParam($params, 'BitsPerComponent', 8);

        if (
            $columns < 1 || $columns > 0x7FFFFFFF
            || $colors < 1 || $colors > 256
            || !in_array($bitsPerComponent, [1, 2, 4, 8, 16], true)
        ) {
            throw ParseException::corruptedFile('Invalid predictor parameters');
        }

        $rowLength = max(1, intdiv($columns * $colors * $bitsPerComponent + 7, 8));
        $this->assertSize($rowLength);

        if ($predictor === 2) {
            return $this->applyTiffPredictor($data, $rowLength, $colors, $bitsPerComponent);
        }

        return $this->applyPngPredictor($data, $rowLength, intdiv($colors * $bitsPerComponent + 7, 8));
    }

    /**
     * Undo the TIFF predictor: each sample is stored as the difference to the
     * sample of the same color in the pixel to its left.
     *
     * @param int<1, max> $rowLength
     */
    private function applyTiffPredictor(string $data, int $rowLength, int $colors, int $bitsPerComponent): string
    {
        $result = '';

        // Row by row: all rows as an array take many times the size of the data.
        for ($offset = 0, $size = strlen($data); $offset < $size; $offset += $rowLength) {
            $row = substr($data, $offset, $rowLength);
            $length = strlen($row);

            if ($bitsPerComponent === 8) {
                for ($i = $colors; $i < $length; $i++) {
                    $row[$i] = chr((ord($row[$i]) + ord($row[$i - $colors])) & 0xFF);
                }
            } elseif ($bitsPerComponent === 16) {
                $distance = 2 * $colors;
                for ($i = $distance; $i + 1 < $length; $i += 2) {
                    $value = (ord($row[$i]) << 8) + ord($row[$i + 1])
                        + (ord($row[$i - $distance]) << 8) + ord($row[$i - $distance + 1]);
                    $row[$i] = chr(($value >> 8) & 0xFF);
                    $row[$i + 1] = chr($value & 0xFF);
                }
            } else {
                $row = $this->undoTiffBits($row, $colors, $bitsPerComponent);
            }

            $result .= $row;
        }

        return $result;
    }

    /**
     * Undo the TIFF predictor for samples of 1, 2 or 4 bits.
     */
    private function undoTiffBits(string $row, int $colors, int $bitsPerComponent): string
    {
        $mask = (1 << $bitsPerComponent) - 1;
        $previous = array_fill(0, $colors, 0);
        $color = 0;

        for ($i = 0, $length = strlen($row); $i < $length; $i++) {
            $byte = ord($row[$i]);
            $decoded = 0;
            for ($shift = 8 - $bitsPerComponent; $shift >= 0; $shift -= $bitsPerComponent) {
                $previous[$color] = ($previous[$color] + ($byte >> $shift)) & $mask;
                $decoded |= $previous[$color] << $shift;
                $color = ($color + 1) % $colors;
            }
            $row[$i] = chr($decoded);
        }

        return $row;
    }

    /**
     * Undo the PNG predictors. Every row starts with a byte naming its filter.
     *
     * @param int<1, max> $rowLength Without that byte
     */
    private function applyPngPredictor(string $data, int $rowLength, int $bytesPerPixel): string
    {
        $result = '';
        $previous = '';

        for ($offset = 0, $size = strlen($data); $offset < $size; $offset += $rowLength + 1) {
            $filter = ord($data[$offset]);
            $row = substr($data, $offset + 1, $rowLength);

            $previous = $this->applyPngFilter($filter, $row, $previous, $bytesPerPixel);
            $result .= $previous;
        }

        return $result;
    }

    /**
     * Undo the PNG filter of one row.
     *
     * @param string $above Decoded row above, empty for the first row
     */
    private function applyPngFilter(int $filter, string $row, string $above, int $bytesPerPixel): string
    {
        $length = strlen($row);
        if ($filter < 1 || $filter > 4 || $length === 0) {
            return $row; // None; unknown filters are treated the same way
        }

        // Pixels left of and above the image are zero.
        $above = str_pad($above, $length, "\x00");

        switch ($filter) {
            case 1: // Sub
                for ($i = $bytesPerPixel; $i < $length; $i++) {
                    $row[$i] = chr((ord($row[$i]) + ord($row[$i - $bytesPerPixel])) & 0xFF);
                }
                break;
            case 2: // Up
                for ($i = 0; $i < $length; $i++) {
                    $row[$i] = chr((ord($row[$i]) + ord($above[$i])) & 0xFF);
                }
                break;
            case 3: // Average
                for ($i = 0; $i < $length; $i++) {
                    $left = $i >= $bytesPerPixel ? ord($row[$i - $bytesPerPixel]) : 0;
                    $row[$i] = chr((ord($row[$i]) + (($left + ord($above[$i])) >> 1)) & 0xFF);
                }
                break;
            case 4: // Paeth
                for ($i = 0; $i < $length; $i++) {
                    $left = $i >= $bytesPerPixel ? ord($row[$i - $bytesPerPixel]) : 0;
                    $upperLeft = $i >= $bytesPerPixel ? ord($above[$i - $bytesPerPixel]) : 0;
                    $row[$i] = chr((ord($row[$i]) + $this->paethPredictor($left, ord($above[$i]), $upperLeft)) & 0xFF);
                }
                break;
        }

        return $row;
    }

    /**
     * Paeth predictor function.
     */
    private function paethPredictor(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }

        return $pb <= $pc ? $b : $c;
    }
}
