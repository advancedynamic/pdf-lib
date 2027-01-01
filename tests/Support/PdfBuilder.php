<?php

declare(strict_types=1);

namespace PdfLib\Tests\Support;

/**
 * Builds small PDF files from raw object bodies, including malformed ones.
 */
final class PdfBuilder
{
    /**
     * Build a file with a cross-reference table.
     *
     * @param array<int, string> $objects Object bodies by object number; 1 is the catalog
     * @param string $trailer Additional trailer entries
     * @param array<int, int> $generations Generation numbers other than 0
     */
    public static function withTable(array $objects, string $trailer = '', array $generations = []): string
    {
        ksort($objects);
        $pdf = "%PDF-1.7\n";
        $size = (int) max(array_keys($objects)) + 1;
        $entries = array_fill(0, $size, "0000000000 65535 f \n");

        foreach ($objects as $number => $body) {
            $generation = $generations[$number] ?? 0;
            $entries[$number] = sprintf("%010d %05d n \n", strlen($pdf), $generation);
            $pdf .= "$number $generation obj\n$body\nendobj\n";
        }

        $xref = strlen($pdf);

        return $pdf . "xref\n0 $size\n" . implode('', $entries)
            . "trailer\n<< /Size $size /Root 1 0 R $trailer >>\nstartxref\n$xref\n%%EOF\n";
    }

    /**
     * Build a file with a cross-reference stream.
     *
     * @param array<int, string> $objects Object bodies by object number; 1 is the catalog
     * @param string $trailer Additional trailer entries
     * @param array<int, string> $compressed Bodies to put into an object stream
     */
    public static function withStream(array $objects, string $trailer = '', array $compressed = []): string
    {
        $pdf = "%PDF-1.7\n";
        $entries = [0 => pack('CNn', 0, 0, 65535)];
        $next = (int) max(array_keys($objects + $compressed)) + 1;

        if ($compressed !== []) {
            $header = $data = '';
            $index = 0;
            foreach ($compressed as $number => $body) {
                $header .= "$number " . strlen($data) . ' ';
                $data .= "$body ";
                $entries[$number] = pack('CNn', 2, $next, $index++);
            }
            $objects[$next++] = self::stream(
                $header . $data,
                "/Type /ObjStm /N $index /First " . strlen($header),
            );
        }

        ksort($objects);
        foreach ($objects as $number => $body) {
            $entries[$number] = pack('CNn', 1, strlen($pdf), 0);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }

        $xref = strlen($pdf);
        $entries[$next] = pack('CNn', 1, $xref, 0);
        ksort($entries);
        $index = implode(' ', array_map(static fn(int $number): string => "$number 1", array_keys($entries)));
        $stream = self::stream(
            implode('', $entries),
            '/Type /XRef /W [1 4 2] /Size ' . ($next + 1) . " /Index [$index] /Root 1 0 R $trailer",
        );

        return $pdf . "$next 0 obj\n$stream\nendobj\nstartxref\n$xref\n%%EOF\n";
    }

    /**
     * Build a stream object body.
     */
    public static function stream(string $data, string $entries = ''): string
    {
        return "<< $entries /Length " . strlen($data) . " >>\nstream\n$data\nendstream";
    }

    /**
     * Get the objects of a one-page document: 1 catalog, 2 pages, 3 page, 4 content.
     *
     * @return array<int, string>
     */
    public static function onePage(): array
    {
        return [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << >> /Contents 4 0 R >>',
            4 => self::stream('0 0 m 10 10 l S'),
        ];
    }
}
