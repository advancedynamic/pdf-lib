<?php

declare(strict_types=1);

namespace PdfLib\Content\Image;

/**
 * Converts PNG files to the sample layout of PDF images.
 *
 * The file is untrusted. Pixel data is decompressed, converted and compressed
 * again row by row, so memory use does not depend on the size of the image and
 * data beyond the declared dimensions is rejected as soon as it appears.
 *
 * @internal
 */
final class PngDecoder
{
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";
    private const INPUT_CHUNK_SIZE = 4096;

    /** Bounds the decoding time: a small file can expand a thousandfold. */
    private const MAX_DECODED_SIZE = 128 * 1024 * 1024;

    private const GRAY = 0;
    private const RGB = 2;
    private const INDEXED = 3;
    private const GRAY_ALPHA = 4;
    private const RGB_ALPHA = 6;

    private const CHANNELS = [
        self::GRAY => 1,
        self::RGB => 3,
        self::INDEXED => 1,
        self::GRAY_ALPHA => 2,
        self::RGB_ALPHA => 4,
    ];

    private const BIT_DEPTHS = [
        self::GRAY => [1, 2, 4, 8, 16],
        self::RGB => [8, 16],
        self::INDEXED => [1, 2, 4, 8],
        self::GRAY_ALPHA => [8, 16],
        self::RGB_ALPHA => [8, 16],
    ];

    private int $width = 0;
    private int $height = 0;
    private int $bitDepth = 0;
    private int $colorType = 0;
    private string $compressedData = '';
    private string $transparency = '';

    /** @var list<string> RGB triples */
    private array $palette = [];

    /**
     * @throws \InvalidArgumentException if the file is damaged or not supported
     */
    public function __construct(string $data)
    {
        $this->readChunks($data);
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function getColorSpace(): string
    {
        return $this->colorType === self::GRAY || $this->colorType === self::GRAY_ALPHA
            ? Image::COLORSPACE_GRAY
            : Image::COLORSPACE_RGB;
    }

    /**
     * Get the bits per component of the colors returned by decode().
     */
    public function getBitsPerComponent(): int
    {
        return $this->colorType === self::INDEXED ? 8 : $this->bitDepth;
    }

    /**
     * Get the bits per component of the alpha samples returned by decode().
     */
    public function getAlphaBits(): int
    {
        return $this->hasAlphaChannel() ? $this->bitDepth : 8;
    }

    /**
     * Get the samples, each part compressed for the FlateDecode filter.
     *
     * @return array{colors: string, alpha: string|null}
     *
     * @throws \InvalidArgumentException if the pixel data is damaged
     */
    public function decode(): array
    {
        $pixelSize = max(1, $this->getBitsPerPixel() >> 3);
        $rowSize = $this->getRowSize();
        $hasAlpha = $this->hasAlphaChannel() || $this->transparency !== '';

        $colors = '';
        $alpha = '';
        $colorDeflater = $this->createDeflater();
        $alphaDeflater = $this->createDeflater();
        $previous = str_repeat("\0", $rowSize);
        foreach ($this->inflateRows($rowSize + 1) as $row) {
            $previous = $this->removeFilter(ord($row[0]), substr($row, 1), $previous, $pixelSize);
            [$rowColors, $rowAlpha] = $this->splitRow($previous);
            $colors .= deflate_add($colorDeflater, $rowColors, ZLIB_NO_FLUSH);
            if ($hasAlpha) {
                $alpha .= deflate_add($alphaDeflater, $rowAlpha, ZLIB_NO_FLUSH);
            }
        }

        return [
            'colors' => $colors . deflate_add($colorDeflater, '', ZLIB_FINISH),
            'alpha' => $hasAlpha ? $alpha . deflate_add($alphaDeflater, '', ZLIB_FINISH) : null,
        ];
    }

    private function hasAlphaChannel(): bool
    {
        return $this->colorType === self::GRAY_ALPHA || $this->colorType === self::RGB_ALPHA;
    }

    private function createDeflater(): \DeflateContext
    {
        $context = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 6]);

        return $context !== false ? $context : throw new \RuntimeException('Could not initialize compression');
    }

    private function readChunks(string $data): void
    {
        if (!str_starts_with($data, self::SIGNATURE)) {
            throw new \InvalidArgumentException('Invalid PNG data');
        }

        $position = strlen(self::SIGNATURE);
        $length = strlen($data);
        $isFirst = true;
        do {
            if ($length - $position < 12) {
                throw new \InvalidArgumentException('PNG data is truncated');
            }
            $size = $this->readInteger($data, $position);
            $type = substr($data, $position + 4, 4);
            if ($size > $length - $position - 12) {
                throw new \InvalidArgumentException('PNG data is truncated');
            }
            $content = substr($data, $position + 8, $size);
            $position += 12 + $size;

            if ($isFirst !== ($type === 'IHDR')) {
                throw new \InvalidArgumentException('PNG data must start with one header');
            }
            $isFirst = false;

            switch ($type) {
                case 'IHDR':
                    $this->readHeader($content);
                    break;
                case 'PLTE':
                    if ($size === 0 || $size % 3 !== 0 || $size > 768) {
                        throw new \InvalidArgumentException('PNG data has an invalid palette');
                    }
                    $this->palette = str_split($content, 3);
                    break;
                case 'tRNS':
                    $this->transparency = $content;
                    break;
                case 'IDAT':
                    $this->compressedData .= $content;
                    break;
                case 'IEND':
                    break;
                default:
                    // An upper case first letter marks chunks that must be understood.
                    if ((ord($type[0]) & 0x20) === 0) {
                        throw new \InvalidArgumentException('PNG data has an unknown critical chunk');
                    }
            }
        } while ($type !== 'IEND');

        $this->checkPaletteAndTransparency();
    }

    private function readHeader(string $header): void
    {
        if (strlen($header) !== 13) {
            throw new \InvalidArgumentException('PNG data has an invalid header');
        }

        $this->width = $this->readInteger($header, 0);
        $this->height = $this->readInteger($header, 4);
        $this->bitDepth = ord($header[8]);
        $this->colorType = ord($header[9]);

        if (!isset(self::CHANNELS[$this->colorType])) {
            throw new \InvalidArgumentException("Unsupported PNG color type: {$this->colorType}");
        }
        if (!in_array($this->bitDepth, self::BIT_DEPTHS[$this->colorType], true)) {
            throw new \InvalidArgumentException("Unsupported PNG bit depth: {$this->bitDepth}");
        }
        if ($header[10] !== "\0" || $header[11] !== "\0") {
            throw new \InvalidArgumentException('Unsupported PNG compression or filter method');
        }
        if ($header[12] !== "\0") {
            throw new \InvalidArgumentException('Interlaced PNGs are not supported');
        }
        Image::checkDimensions($this->width, $this->height);
        if ($this->getRowSize() * $this->height > self::MAX_DECODED_SIZE) {
            throw new \InvalidArgumentException("PNG image is too large: {$this->width} x {$this->height}");
        }
    }

    private function getBitsPerPixel(): int
    {
        return self::CHANNELS[$this->colorType] * $this->bitDepth;
    }

    private function getRowSize(): int
    {
        return intdiv($this->width * $this->getBitsPerPixel() + 7, 8);
    }

    private function checkPaletteAndTransparency(): void
    {
        if ($this->compressedData === '') {
            throw new \InvalidArgumentException('PNG data has no pixels');
        }
        if ($this->colorType === self::INDEXED && $this->palette === []) {
            throw new \InvalidArgumentException('PNG data has no palette');
        }

        $isValid = match ($this->colorType) {
            self::GRAY => strlen($this->transparency) === 2,
            self::RGB => strlen($this->transparency) === 6,
            self::INDEXED => strlen($this->transparency) <= count($this->palette),
            default => false,
        };
        if ($this->transparency !== '' && !$isValid) {
            throw new \InvalidArgumentException('PNG data has invalid transparency');
        }
    }

    /**
     * Decompress the pixel data into rows, including their filter bytes.
     *
     * @return \Generator<int, non-empty-string>
     */
    private function inflateRows(int $rowSize): \Generator
    {
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($context === false) {
            throw new \RuntimeException('Could not initialize decompression');
        }

        $rowCount = 0;
        $buffer = '';
        $isComplete = false;
        $length = strlen($this->compressedData);
        for ($position = 0; $position < $length && !$isComplete; $position += self::INPUT_CHUNK_SIZE) {
            $chunk = substr($this->compressedData, $position, self::INPUT_CHUNK_SIZE);
            $output = @inflate_add($context, $chunk);
            if ($output === false) {
                throw new \InvalidArgumentException('Could not decompress PNG data');
            }
            $isComplete = inflate_get_status($context) === ZLIB_STREAM_END;

            $buffer .= $output;
            $offset = 0;
            while (strlen($buffer) - $offset >= $rowSize && $rowCount < $this->height) {
                $row = substr($buffer, $offset, $rowSize);
                if ($row !== '') {
                    yield $row;
                }
                $rowCount++;
                $offset += $rowSize;
            }
            $buffer = substr($buffer, $offset);
            if ($rowCount === $this->height && $buffer !== '') {
                throw new \InvalidArgumentException('PNG data has more pixels than declared');
            }
        }

        if ($rowCount < $this->height) {
            throw new \InvalidArgumentException('PNG data has fewer pixels than declared');
        }
    }

    /**
     * Undo the filter of a row.
     */
    private function removeFilter(int $type, string $row, string $previous, int $pixelSize): string
    {
        $length = strlen($row);
        switch ($type) {
            case 0: // None
                break;
            case 1: // Sub
                for ($i = $pixelSize; $i < $length; $i++) {
                    $row[$i] = chr((ord($row[$i]) + ord($row[$i - $pixelSize])) & 0xFF);
                }
                break;
            case 2: // Up
                for ($i = 0; $i < $length; $i++) {
                    $row[$i] = chr((ord($row[$i]) + ord($previous[$i])) & 0xFF);
                }
                break;
            case 3: // Average
                for ($i = 0; $i < $length; $i++) {
                    $left = $i >= $pixelSize ? ord($row[$i - $pixelSize]) : 0;
                    $row[$i] = chr((ord($row[$i]) + (($left + ord($previous[$i])) >> 1)) & 0xFF);
                }
                break;
            case 4: // Paeth
                $row = $this->removePaethFilter($row, $previous, $pixelSize);
                break;
            default:
                throw new \InvalidArgumentException("PNG data has an unknown filter type: $type");
        }

        return $row;
    }

    /**
     * Undo the Paeth filter, the slowest one. Written for speed: it runs once
     * for every byte of the image.
     */
    private function removePaethFilter(string $row, string $previous, int $pixelSize): string
    {
        $length = strlen($row);
        for ($start = 0; $start < $pixelSize; $start++) {
            $left = 0;
            $upLeft = 0;
            for ($i = $start; $i < $length; $i += $pixelSize) {
                $up = ord($previous[$i]);

                // Distances of the estimate left + up - upLeft to its parts
                $toLeft = $up - $upLeft;
                $toUp = $left - $upLeft;
                $toUpLeft = $toLeft + $toUp;
                if ($toLeft < 0) {
                    $toLeft = -$toLeft;
                }
                if ($toUp < 0) {
                    $toUp = -$toUp;
                }
                if ($toUpLeft < 0) {
                    $toUpLeft = -$toUpLeft;
                }

                if ($toLeft > $toUp || $toLeft > $toUpLeft) {
                    $left = $toUp <= $toUpLeft ? $up : $upLeft;
                }
                $left = (ord($row[$i]) + $left) & 0xFF;
                $row[$i] = chr($left);
                $upLeft = $up;
            }
        }

        return $row;
    }

    /**
     * Separate a row into color samples and alpha samples.
     *
     * @return array{string, string} Alpha is empty if the image has none
     */
    private function splitRow(string $row): array
    {
        if ($this->colorType === self::INDEXED) {
            return $this->resolvePalette($row);
        }

        if ($this->hasAlphaChannel()) {
            $sampleSize = $this->bitDepth >> 3;
            $colorSize = (self::CHANNELS[$this->colorType] - 1) * $sampleSize;
            $colors = '';
            $alpha = '';
            foreach (str_split($row, max(1, $colorSize + $sampleSize)) as $pixel) {
                $colors .= substr($pixel, 0, $colorSize);
                $alpha .= substr($pixel, $colorSize);
            }
            return [$colors, $alpha];
        }

        return [$row, $this->transparency === '' ? '' : $this->matchTransparentColor($row)];
    }

    /**
     * @return array{string, string}
     */
    private function resolvePalette(string $row): array
    {
        $colors = '';
        $alpha = '';
        foreach ($this->unpackSamples($row) as $index) {
            // Viewers show indexes outside the palette as black.
            $colors .= $this->palette[$index] ?? "\0\0\0";
            $alpha .= $this->transparency[$index] ?? "\xFF";
        }

        return [$colors, $this->transparency === '' ? '' : $alpha];
    }

    /**
     * Create alpha samples for a row with a single transparent color.
     */
    private function matchTransparentColor(string $row): string
    {
        $alpha = '';
        if ($this->bitDepth < 8) {
            $transparent = $this->readInteger("\0\0" . $this->transparency, 0);
            foreach ($this->unpackSamples($row) as $sample) {
                $alpha .= $sample === $transparent ? "\0" : "\xFF";
            }
            return $alpha;
        }

        $transparent = $this->bitDepth === 16
            ? $this->transparency
            : implode('', array_map(static fn(string $sample): string => $sample[1], str_split($this->transparency, 2)));
        foreach (str_split($row, max(1, strlen($transparent))) as $pixel) {
            $alpha .= $pixel === $transparent ? "\0" : "\xFF";
        }

        return $alpha;
    }

    /**
     * Split a row of one channel with up to 8 bits into its samples.
     *
     * @return \Generator<int, int>
     */
    private function unpackSamples(string $row): \Generator
    {
        $perByte = intdiv(8, $this->bitDepth);
        $mask = (1 << $this->bitDepth) - 1;
        for ($x = 0; $x < $this->width; $x++) {
            $shift = 8 - $this->bitDepth * ($x % $perByte + 1);
            yield (ord($row[intdiv($x, $perByte)]) >> $shift) & $mask;
        }
    }

    private function readInteger(string $data, int $offset): int
    {
        return (ord($data[$offset]) << 24) | (ord($data[$offset + 1]) << 16)
            | (ord($data[$offset + 2]) << 8) | ord($data[$offset + 3]);
    }
}
