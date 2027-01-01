<?php

declare(strict_types=1);

namespace PdfLib\Export;

use ZipArchive;

/**
 * A ZIP package with the parts of an Office document.
 *
 * Parts are kept in memory, so no copy of the content is left in the temporary
 * directory if something fails.
 *
 * @internal
 */
final class OfficePackage
{
    /** @var array<string, string> Content by name */
    private array $parts = [];

    public function add(string $name, string $content): self
    {
        $this->parts[$name] = $content;

        return $this;
    }

    /**
     * Write the package to a file, replacing an existing one.
     *
     * @throws \RuntimeException If the file cannot be written
     */
    public function save(string $path): void
    {
        $zip = new ZipArchive();
        $result = is_dir($path) ? false : $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($result !== true) {
            throw new \RuntimeException("Could not create file: $path");
        }

        foreach ($this->parts as $name => $content) {
            if (!$zip->addFromString($name, $content)) {
                $zip->unchangeAll();
                @$zip->close();

                throw new \RuntimeException("Could not add $name to file: $path");
            }
        }

        // The file is written here. A failure only raises a warning.
        if (!@$zip->close()) {
            throw new \RuntimeException("Could not write file: $path");
        }
    }

    /**
     * Get the package as a binary string.
     *
     * @throws \RuntimeException If the temporary directory is not writable
     */
    public function getContent(): string
    {
        // ZipArchive writes to files only. The directory is private to this user.
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdflib-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            throw new \RuntimeException('Could not create a temporary directory');
        }

        $path = $directory . DIRECTORY_SEPARATOR . 'package.zip';
        try {
            $this->save($path);
            $content = file_get_contents($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($directory);
        }

        if ($content === false) {
            throw new \RuntimeException('Could not read the temporary file');
        }

        return $content;
    }
}
