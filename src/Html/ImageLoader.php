<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Content\Image\Image;
use PdfLib\Content\Image\ImageFactory;

/**
 * Loads the images of a document within configured limits.
 *
 * @internal
 */
final class ImageLoader
{
    private const MAX_BYTES = 20_000_000;
    private const MAX_PIXELS = 25_000_000;
    private const MAX_DOWNLOADS = 100;
    private const MAX_DOWNLOAD_SECONDS = 60.0;

    /** @var array<string, ?Image> */
    private array $images = [];

    /** @var list<string> */
    private array $warnings = [];

    private int $downloads = 0;
    private float $downloadSeconds = 0.0;
    private int $pixels = 0;

    /**
     * @param list<string> $directories Directories that local images are confined to, empty to allow none
     * @param string|null $baseUrl URL for relative sources
     * @param HttpFetcher|null $fetcher Null to allow no downloads
     */
    public function __construct(
        private readonly array $directories,
        private readonly ?string $baseUrl,
        private readonly ?HttpFetcher $fetcher,
    ) {}

    /**
     * Load an image. Returns null and records a warning if that is not possible.
     */
    public function load(string $source): ?Image
    {
        $key = strlen($source) > 200 ? hash('sha256', $source) : $source;
        if (!array_key_exists($key, $this->images)) {
            $this->images[$key] = null;
            try {
                $image = self::decode($this->read(trim($source)));
                $this->pixels += $image->getWidth() * $image->getHeight();
                if ($this->pixels > 4 * self::MAX_PIXELS) {
                    throw new ConversionException('The images of the document are too large');
                }
                $this->images[$key] = $image;
            } catch (ConversionException $e) {
                $this->warnings[] = 'Image ' . substr(TextRun::clean($source), 0, 200) . ': ' . $e->getMessage();
            }
        }

        return $this->images[$key];
    }

    /**
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Decode a JPEG or PNG image after checking its size.
     *
     * @throws ConversionException If the image is not usable
     */
    public static function decode(string $data): Image
    {
        $size = @getimagesizefromstring($data);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new ConversionException('not a supported image');
        }
        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw new ConversionException('more than ' . self::MAX_PIXELS . ' pixels');
        }

        try {
            return ImageFactory::fromString($data);
        } catch (\Throwable $e) {
            // Broken files must not stop the conversion, whatever the decoder does
            throw new ConversionException('not a supported image: ' . $e->getMessage(), 0, $e);
        }
    }

    private function read(string $source): string
    {
        if (strncasecmp($source, 'data:', 5) === 0) {
            return self::readDataUri($source);
        }

        if (preg_match('~^(?:https?:)?//~i', $source) === 1 || ($this->baseUrl !== null && preg_match('/^[a-z][a-z0-9+.-]*:/i', $source) !== 1)) {
            return $this->download($source);
        }

        return $this->readFile($source);
    }

    private static function readDataUri(string $source): string
    {
        if (strlen($source) > self::MAX_BYTES * 1.4) {
            throw new ConversionException('the data is too large');
        }
        $parts = explode(',', $source, 2);
        if (count($parts) !== 2) {
            throw new ConversionException('invalid data URI');
        }

        $data = preg_match('/;\s*base64\s*$/i', $parts[0]) === 1
            ? base64_decode(preg_replace('/\s+/', '', rawurldecode($parts[1])) ?? '', true)
            : rawurldecode($parts[1]);
        if ($data === false) {
            throw new ConversionException('invalid data URI');
        }

        return $data;
    }

    private function download(string $source): string
    {
        if ($this->fetcher === null) {
            throw new ConversionException('remote images are not allowed, see HtmlConverter::allowRemoteImages()');
        }
        if (++$this->downloads > self::MAX_DOWNLOADS || $this->downloadSeconds > self::MAX_DOWNLOAD_SECONDS) {
            throw new ConversionException('too many or too slow downloads');
        }

        $start = microtime(true);
        try {
            return $this->fetcher->fetch(HttpFetcher::resolveUrl($this->baseUrl ?? 'http://invalid/', $source))['body'];
        } finally {
            $this->downloadSeconds += microtime(true) - $start;
        }
    }

    private function readFile(string $source): string
    {
        if ($this->directories === []) {
            throw new ConversionException('local images are not allowed, see HtmlConverter::setImageDirectory()');
        }
        $file = rawurldecode(explode('?', $source, 2)[0]);
        if (str_contains($file, "\0") || preg_match('/^[a-z][a-z0-9+.-]*:/i', $source) === 1) {
            throw new ConversionException('only paths below an image directory are allowed');
        }

        $path = $this->findFile($file);
        $data = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($data === false) {
            throw new ConversionException('the file can not be read');
        }
        if (strlen($data) > self::MAX_BYTES) {
            throw new ConversionException('the file is larger than ' . self::MAX_BYTES . ' bytes');
        }

        return $data;
    }

    /**
     * Find a file by its path in one of the directories, or its absolute path.
     */
    private function findFile(string $file): string
    {
        $candidates = [];
        $allowed = [];
        foreach ($this->directories as $directory) {
            $start = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR;
            $candidates[] = $start . ltrim($file, '/\\');
            if (str_starts_with($file, $start)) {
                array_unshift($candidates, $file);
            }
            $directory = realpath($directory);
            if ($directory !== false) {
                $allowed[] = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            }
        }

        $isFound = false;
        foreach ($candidates as $candidate) {
            // This resolves links and "..", so a file can only be used if it is really in a directory.
            $path = realpath($candidate);
            if ($path === false || !is_file($path)) {
                continue;
            }
            foreach ($allowed as $directory) {
                if (str_starts_with($path, $directory)) {
                    return $path;
                }
            }
            $isFound = true;
        }

        throw new ConversionException($isFound ? 'only paths below an image directory are allowed' : 'file not found');
    }
}
