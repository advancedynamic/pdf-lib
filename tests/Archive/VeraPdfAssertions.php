<?php

declare(strict_types=1);

namespace PdfLib\Tests\Archive;

use PdfLib\Tests\Support\TestOutput;

/**
 * Validates PDF/A files with veraPDF, where it is installed.
 */
trait VeraPdfAssertions
{
    /**
     * Get the verdict of veraPDF for each file, or null if it is not installed.
     *
     * @param array<string, string> $files Documents by a name for the file
     * @return array<string, bool>|null
     */
    private static function validate(string $flavour, array $files): ?array
    {
        $program = exec('command -v verapdf 2>/dev/null', result_code: $status);
        if ($status !== 0 || !is_string($program) || $program === '') {
            return null;
        }

        $paths = [];
        foreach ($files as $name => $content) {
            $paths[$name] = TestOutput::directory('verapdf') . DIRECTORY_SEPARATOR . "$flavour-$name.pdf";
            file_put_contents($paths[$name], $content);
        }
        exec(escapeshellarg($program) . ' -f ' . escapeshellarg($flavour) . ' --format text '
            . implode(' ', array_map(escapeshellarg(...), $paths)) . ' 2>/dev/null', $output);

        $verdicts = [];
        foreach ($paths as $name => $path) {
            $lines = array_filter($output, static fn(string $line): bool => str_contains($line, $path));
            self::assertCount(1, $lines, implode("\n", $output));
            $verdicts[$name] = str_starts_with(implode('', $lines), 'PASS ');
        }

        return $verdicts;
    }
}
