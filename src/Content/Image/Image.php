<?php

declare(strict_types=1);

namespace PdfLib\Content\Image;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfStream;

/**
 * Represents an image that can be embedded in a PDF.
 */
final class Image
{
    private int $width;
    private int $height;
    private int $bitsPerComponent;
    private string $colorSpace;
    private string $data;
    private string $filter;
    private ?string $softMask = null;
    private int $softMaskBits = 8;

    /** @var list<int>|null */
    private ?array $decode = null;

    private const MAX_DIMENSION = 65535;
    private const MAX_PIXELS = 100_000_000;

    private const COMPONENTS = [
        self::COLORSPACE_GRAY => 1,
        self::COLORSPACE_RGB => 3,
        self::COLORSPACE_CMYK => 4,
    ];

    public const COLORSPACE_GRAY = 'DeviceGray';
    public const COLORSPACE_RGB = 'DeviceRGB';
    public const COLORSPACE_CMYK = 'DeviceCMYK';

    public const FILTER_NONE = '';
    public const FILTER_FLATE = 'FlateDecode';
    public const FILTER_DCT = 'DCTDecode';
    public const FILTER_ASCII85 = 'ASCII85Decode';

    private function __construct(
        int $width,
        int $height,
        int $bitsPerComponent,
        string $colorSpace,
        string $data,
        string $filter = ''
    ) {
        $this->width = $width;
        $this->height = $height;
        $this->bitsPerComponent = $bitsPerComponent;
        $this->colorSpace = $colorSpace;
        $this->data = $data;
        $this->filter = $filter;
    }

    /**
     * Create an image from raw pixel data.
     *
     * Each row starts at a full byte.
     *
     * @throws \InvalidArgumentException if the amount of data does not match
     *                                   the dimensions
     */
    public static function fromRawData(
        string $data,
        int $width,
        int $height,
        string $colorSpace = self::COLORSPACE_RGB,
        int $bitsPerComponent = 8
    ): self {
        self::checkDimensions($width, $height);
        if (!isset(self::COMPONENTS[$colorSpace])) {
            throw new \InvalidArgumentException("Unsupported color space: $colorSpace");
        }
        if (!in_array($bitsPerComponent, [1, 2, 4, 8, 16], true)) {
            throw new \InvalidArgumentException("Unsupported bits per component: $bitsPerComponent");
        }

        $expected = intdiv($width * self::COMPONENTS[$colorSpace] * $bitsPerComponent + 7, 8) * $height;
        if (strlen($data) !== $expected) {
            throw new \InvalidArgumentException(
                "Image data has " . strlen($data) . " bytes, but its dimensions require $expected",
            );
        }

        return new self($width, $height, $bitsPerComponent, $colorSpace, $data, self::FILTER_NONE);
    }

    /**
     * Create an image from JPEG data (already compressed).
     *
     * @throws \InvalidArgumentException if the header is damaged or the kind of
     *                                   JPEG is not supported by PDF
     */
    public static function fromJpegData(string $jpegData): self
    {
        $info = self::parseJpegHeader($jpegData);

        $image = new self(
            $info['width'],
            $info['height'],
            $info['bitsPerComponent'],
            $info['colorSpace'],
            $jpegData,
            self::FILTER_DCT
        );

        // Adobe applications store CMYK values inverted
        if ($info['colorSpace'] === self::COLORSPACE_CMYK && $info['isAdobe']) {
            $image->decode = [1, 0, 1, 0, 1, 0, 1, 0];
        }

        return $image;
    }

    /**
     * Create an image from PNG data.
     *
     * Palettes are resolved to RGB, transparency becomes a soft mask.
     *
     * @throws \InvalidArgumentException if the data is damaged or interlaced
     */
    public static function fromPngData(string $pngData): self
    {
        $decoder = new PngDecoder($pngData);
        $samples = $decoder->decode();

        $image = new self(
            $decoder->getWidth(),
            $decoder->getHeight(),
            $decoder->getBitsPerComponent(),
            $decoder->getColorSpace(),
            $samples['colors'],
            self::FILTER_FLATE
        );
        $image->softMask = $samples['alpha'];
        $image->softMaskBits = $decoder->getAlphaBits();

        return $image;
    }

    /**
     * Reject dimensions that are empty or not reasonable to process.
     *
     * @internal
     *
     * @throws \InvalidArgumentException
     */
    public static function checkDimensions(int $width, int $height): void
    {
        if ($width < 1 || $height < 1) {
            throw new \InvalidArgumentException("Invalid image dimensions: $width x $height");
        }
        if ($width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION || $width * $height > self::MAX_PIXELS) {
            throw new \InvalidArgumentException("Image is too large: $width x $height");
        }
    }

    // Getters

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function getBitsPerComponent(): int
    {
        return $this->bitsPerComponent;
    }

    public function getColorSpace(): string
    {
        return $this->colorSpace;
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function getFilter(): string
    {
        return $this->filter;
    }

    public function hasSoftMask(): bool
    {
        return $this->softMask !== null;
    }

    public function getSoftMaskData(): ?string
    {
        return $this->softMask;
    }

    /**
     * Get aspect ratio (width / height).
     */
    public function getAspectRatio(): float
    {
        return $this->width / $this->height;
    }

    /**
     * Convert to PDF stream object.
     */
    public function toPdfStream(): PdfStream
    {
        $dict = new PdfDictionary();
        $dict->set('Type', PdfName::create('XObject'));
        $dict->set('Subtype', PdfName::create('Image'));
        $dict->set('Width', PdfNumber::int($this->width));
        $dict->set('Height', PdfNumber::int($this->height));
        $dict->set('BitsPerComponent', PdfNumber::int($this->bitsPerComponent));
        $dict->set('ColorSpace', PdfName::create($this->colorSpace));

        $data = $this->data;
        $filter = $this->filter;

        // For raw data (no filter), compress with FlateDecode for compatibility
        // Most PDF viewers handle compressed data better than raw uncompressed data
        if ($filter === self::FILTER_NONE) {
            $compressed = @gzcompress($data, 6);
            if ($compressed !== false) {
                $data = $compressed;
                $filter = self::FILTER_FLATE;
            }
        }

        if ($filter !== '') {
            $dict->set('Filter', PdfName::create($filter));
        }

        if ($this->decode !== null) {
            $decodeArray = new PdfArray(array_map(
                fn($v) => PdfNumber::int($v),
                $this->decode
            ));
            $dict->set('Decode', $decodeArray);
        }

        return new PdfStream($dict, $data);
    }

    /**
     * Create soft mask stream.
     */
    public function createSoftMaskStream(): ?PdfStream
    {
        if ($this->softMask === null) {
            return null;
        }

        $dict = new PdfDictionary();
        $dict->set('Type', PdfName::create('XObject'));
        $dict->set('Subtype', PdfName::create('Image'));
        $dict->set('Width', PdfNumber::int($this->width));
        $dict->set('Height', PdfNumber::int($this->height));
        $dict->set('BitsPerComponent', PdfNumber::int($this->softMaskBits));
        $dict->set('ColorSpace', PdfName::create('DeviceGray'));
        $dict->set('Filter', PdfName::create(self::FILTER_FLATE));

        return new PdfStream($dict, $this->softMask);
    }

    /**
     * Parse JPEG header to extract image information.
     *
     * @return array{width: int, height: int, bitsPerComponent: int, colorSpace: string, isAdobe: bool}
     */
    private static function parseJpegHeader(string $data): array
    {
        if (!str_starts_with($data, "\xFF\xD8")) {
            throw new \InvalidArgumentException('Invalid JPEG data');
        }

        $position = 2;
        $length = strlen($data);
        $isAdobe = false;

        while ($position + 4 <= $length) {
            if ($data[$position] !== "\xFF") {
                throw new \InvalidArgumentException('Invalid JPEG marker');
            }
            // Markers may be preceded by any number of fill bytes
            if ($data[$position + 1] === "\xFF") {
                $position++;
                continue;
            }

            $marker = ord($data[$position + 1]);
            $position += 2;
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) {
                continue;
            }
            if ($marker === 0xD9 || $marker === 0xDA) {
                break; // End of image or start of pixel data
            }

            $segmentLength = (ord($data[$position]) << 8) | ord($data[$position + 1]);
            if ($segmentLength < 2 || $segmentLength > $length - $position) {
                throw new \InvalidArgumentException('JPEG segment exceeds the data');
            }
            $segment = substr($data, $position + 2, $segmentLength - 2);
            $position += $segmentLength;

            if ($marker === 0xEE && str_starts_with($segment, 'Adobe')) {
                $isAdobe = true;
            }

            // Start of frame (0xC4, 0xC8 and 0xCC have other meanings)
            if ($marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                return self::parseJpegFrame($marker, $segment) + ['isAdobe' => $isAdobe];
            }
        }

        throw new \InvalidArgumentException('Could not parse JPEG header');
    }

    /**
     * @return array{width: int, height: int, bitsPerComponent: int, colorSpace: string}
     */
    private static function parseJpegFrame(int $marker, string $segment): array
    {
        if ($marker > 0xC2) {
            throw new \InvalidArgumentException('Lossless and arithmetic JPEG data is not supported');
        }
        if (strlen($segment) < 6 || strlen($segment) < 6 + 3 * ord($segment[5])) {
            throw new \InvalidArgumentException('JPEG frame header is truncated');
        }

        $bitsPerComponent = ord($segment[0]);
        if ($bitsPerComponent !== 8) {
            throw new \InvalidArgumentException("Unsupported JPEG precision: $bitsPerComponent bits");
        }

        $height = (ord($segment[1]) << 8) | ord($segment[2]);
        $width = (ord($segment[3]) << 8) | ord($segment[4]);
        self::checkDimensions($width, $height);

        $components = ord($segment[5]);

        return [
            'width' => $width,
            'height' => $height,
            'bitsPerComponent' => $bitsPerComponent,
            'colorSpace' => match ($components) {
                1 => self::COLORSPACE_GRAY,
                3 => self::COLORSPACE_RGB,
                4 => self::COLORSPACE_CMYK,
                default => throw new \InvalidArgumentException("Unsupported JPEG components: $components"),
            },
        ];
    }
}
