<?php

declare(strict_types=1);

namespace PdfLib\Tests\Support;

/**
 * Provides a directory for files written by tests.
 *
 * Every test process gets its own directory below sys_get_temp_dir(). It is
 * removed at the end, unless PDFLIB_KEEP_TEST_OUTPUT is set to inspect the files.
 */
final class TestOutput
{
    private static ?string $root = null;

    /**
     * Get the directory for a group of tests, creating it if needed.
     *
     * @param string $area Name without slashes, for example "security"
     */
    public static function directory(string $area): string
    {
        $directory = self::root() . DIRECTORY_SEPARATOR . $area;
        if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
            throw new \RuntimeException("Could not create directory: $directory");
        }

        return $directory;
    }

    private static function root(): string
    {
        if (self::$root !== null) {
            return self::$root;
        }

        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdf-lib-tests-' . bin2hex(random_bytes(8));
        if (!mkdir($root, 0700)) {
            throw new \RuntimeException("Could not create directory: $root");
        }

        if (getenv('PDFLIB_KEEP_TEST_OUTPUT') === false) {
            $processId = getmypid();
            register_shutdown_function(static function () use ($root, $processId): void {
                if (getmypid() === $processId) {
                    self::remove($root);
                }
            });
        }

        return self::$root = $root;
    }

    /**
     * Remove the directory created by this process.
     */
    private static function remove(string $root): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }

        rmdir($root);
    }
}
