<?php

declare(strict_types=1);

namespace PdfLib\Tests\Support;

/**
 * Checks generated files with qpdf, where it is installed.
 */
trait QpdfAssertions
{
    /**
     * Assert that qpdf finds neither errors nor warnings in a file.
     *
     * Does nothing if qpdf is not installed, so it must not be the only
     * assertion of a test.
     */
    protected static function assertQpdfAccepts(string $pdf, string $password = ''): void
    {
        if (self::findQpdf() === null) {
            return;
        }

        $path = TestOutput::directory('qpdf') . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.pdf';
        file_put_contents($path, $pdf);
        exec(escapeshellarg(self::findQpdf()) . ' --password=' . escapeshellarg($password)
            . ' --check ' . escapeshellarg($path) . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
    }

    private static function findQpdf(): ?string
    {
        static $path = false;
        if ($path === false) {
            $result = exec('command -v qpdf 2>/dev/null', result_code: $status);
            $path = $status === 0 && is_string($result) && $result !== '' ? $result : null;
        }

        return $path;
    }
}
