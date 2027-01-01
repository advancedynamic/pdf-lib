<?php

declare(strict_types=1);

namespace PdfLib\Content\Image;

/**
 * Factory for creating Image objects from various sources.
 */
final class ImageFactory
{
    private const MAX_FILE_SIZE = 64 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;
    private const TIMEOUT = 30;

    /**
     * Load an image from a local file.
     *
     * URLs and stream wrappers are refused. The path itself is not restricted:
     * callers that take it from a document must check it.
     */
    public static function fromFile(string $path): Image
    {
        return self::fromString(self::readFile($path), $path);
    }

    /**
     * Load an image from binary string data.
     */
    public static function fromString(string $data, ?string $filename = null): Image
    {
        $type = self::detectImageType($data);

        return match ($type) {
            'jpeg' => Image::fromJpegData($data),
            'png' => Image::fromPngData($data),
            default => throw new \InvalidArgumentException(
                $filename
                    ? "Unsupported image format in file: $filename"
                    : "Unsupported image format"
            ),
        };
    }

    /**
     * Load a JPEG image from file.
     */
    public static function jpeg(string $path): Image
    {
        return Image::fromJpegData(self::readFile($path));
    }

    /**
     * Load a PNG image from file.
     */
    public static function png(string $path): Image
    {
        return Image::fromPngData(self::readFile($path));
    }

    /**
     * Create an image from a GD resource.
     *
     * @param \GdImage $image GD image resource
     */
    public static function fromGd(\GdImage $image, string $format = 'png'): Image
    {
        // Validate format before starting output buffer
        if (!in_array($format, ['jpeg', 'jpg', 'png'], true)) {
            throw new \InvalidArgumentException("Unsupported GD format: $format");
        }

        ob_start();

        $success = match ($format) {
            'jpeg', 'jpg' => imagejpeg($image, null, 90),
            'png' => imagepng($image),
        };

        $data = ob_get_clean();

        if (!$success || $data === false) {
            throw new \RuntimeException("Failed to encode GD image");
        }

        return match ($format) {
            'jpeg', 'jpg' => Image::fromJpegData($data),
            'png' => Image::fromPngData($data),
        };
    }

    /**
     * Create an image from Imagick object.
     *
     * @param \Imagick $imagick Imagick object
     */
    public static function fromImagick(\Imagick $imagick, string $format = 'png'): Image
    {
        if (!in_array($format, ['jpeg', 'jpg', 'png'], true)) {
            throw new \InvalidArgumentException("Unsupported format: $format");
        }

        $imagick->setImageFormat($format);
        $data = $imagick->getImageBlob();

        return match ($format) {
            'jpeg', 'jpg' => Image::fromJpegData($data),
            'png' => Image::fromPngData($data),
        };
    }

    /**
     * Download an image over HTTP or HTTPS.
     *
     * By default only public Internet addresses are contacted, also after a
     * redirect, so that a URL from a document cannot reach internal services.
     *
     * @param bool $allowPrivateHosts Also allow loopback, private and link-local
     *                                addresses. Only for URLs that you trust.
     *
     * @throws \InvalidArgumentException if the URL is not allowed or the data is
     *                                   not a supported image
     * @throws \RuntimeException if the download fails
     */
    public static function fromUrl(string $url, bool $allowPrivateHosts = false): Image
    {
        return self::fromString((new ImageDownloader(
            self::MAX_FILE_SIZE,
            self::MAX_REDIRECTS,
            self::TIMEOUT,
            $allowPrivateHosts,
        ))->download($url), $url);
    }

    /**
     * Create a placeholder image (solid color).
     */
    public static function placeholder(
        int $width,
        int $height,
        int $red = 200,
        int $green = 200,
        int $blue = 200
    ): Image {
        Image::checkDimensions($width, $height);

        // Create raw RGB data
        $pixel = chr($red) . chr($green) . chr($blue);
        $row = str_repeat($pixel, $width);
        $data = str_repeat($row, $height);

        return Image::fromRawData($data, $width, $height, Image::COLORSPACE_RGB, 8);
    }

    /**
     * Detect image type from binary data.
     */
    public static function detectImageType(string $data): string
    {
        if (strlen($data) < 8) {
            return 'unknown';
        }

        // JPEG: FF D8 FF
        if (substr($data, 0, 3) === "\xFF\xD8\xFF") {
            return 'jpeg';
        }

        // PNG: 89 50 4E 47 0D 0A 1A 0A
        if (substr($data, 0, 8) === "\x89PNG\r\n\x1a\n") {
            return 'png';
        }

        // GIF: GIF87a or GIF89a
        if (substr($data, 0, 6) === 'GIF87a' || substr($data, 0, 6) === 'GIF89a') {
            return 'gif';
        }

        // BMP: BM
        if (substr($data, 0, 2) === 'BM') {
            return 'bmp';
        }

        // TIFF: II (little-endian) or MM (big-endian)
        $tiffHeader = substr($data, 0, 4);
        if ($tiffHeader === "II\x2A\x00" || $tiffHeader === "MM\x00\x2A") {
            return 'tiff';
        }

        // WebP: RIFF....WEBP
        if (substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return 'unknown';
    }

    /**
     * Check if a file is a supported image format.
     */
    public static function isSupported(string $path): bool
    {
        if (!self::isLocalFile($path)) {
            return false;
        }

        $data = @file_get_contents($path, false, null, 0, 16);
        if ($data === false) {
            return false;
        }

        $type = self::detectImageType($data);
        return in_array($type, ['jpeg', 'png'], true);
    }

    /**
     * Get supported image formats.
     *
     * @return array<int, string>
     */
    public static function getSupportedFormats(): array
    {
        return ['jpeg', 'jpg', 'png'];
    }

    private static function isLocalFile(string $path): bool
    {
        // A single letter is a Windows drive, anything longer a stream wrapper.
        return preg_match('/^[a-z][a-z0-9+.-]+:/i', $path) !== 1 && is_file($path);
    }

    private static function readFile(string $path): string
    {
        if (!self::isLocalFile($path)) {
            throw new \InvalidArgumentException("Image file not found: $path");
        }

        $data = @file_get_contents($path, false, null, 0, self::MAX_FILE_SIZE + 1);
        if ($data === false) {
            throw new \RuntimeException("Could not read image file: $path");
        }
        if (strlen($data) > self::MAX_FILE_SIZE) {
            throw new \InvalidArgumentException("Image file is too large: $path");
        }

        return $data;
    }
}
