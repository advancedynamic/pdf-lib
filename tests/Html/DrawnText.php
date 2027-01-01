<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Document\PdfDocument;

/**
 * Text drawn on a page with a standard font, read from the content stream.
 */
final class DrawnText
{
    private function __construct(
        public readonly string $text,
        public readonly float $x,
        public readonly float $y,
        public readonly float $size,
        public readonly string $font,
        public readonly string $color,
    ) {}

    /**
     * @return list<list<self>> Texts by page
     */
    public static function read(PdfDocument $pdf): array
    {
        $pages = [];
        foreach ($pdf->getPages() as $page) {
            $texts = [];
            $fonts = $page->getContentStream()->getFonts();
            $color = $font = '';
            $size = $x = $y = 0.0;
            foreach (explode("\n", $page->getRenderedContent() ?? '') as $line) {
                if (preg_match('/^([\d. ]+) rg$/', $line, $match) === 1) {
                    $color = $match[1];
                } elseif (preg_match('~^/(\S+) ([\d.]+) Tf$~', $line, $match) === 1) {
                    $font = isset($fonts[$match[1]]) ? $fonts[$match[1]]->getName() : '';
                    $size = (float) $match[2];
                } elseif (preg_match('/ (-?[\d.]+) (-?[\d.]+) Tm$/', $line, $match) === 1) {
                    [$x, $y] = [(float) $match[1], (float) $match[2]];
                } elseif (preg_match('/^(?:\((.*)\)|<([0-9a-f]*)>) Tj$/is', $line, $match) === 1) {
                    $bytes = isset($match[2]) ? (string) hex2bin($match[2]) : stripslashes($match[1]);
                    $text = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
                    $texts[] = new self((string) $text, $x, $y, $size, $font, $color);
                }
            }
            $pages[] = $texts;
        }

        return $pages;
    }

    /**
     * @return list<string> One string for each page, with lines and segments separated by |
     */
    public static function readStrings(PdfDocument $pdf): array
    {
        return array_map(
            static fn(array $texts): string => implode('|', array_map(static fn(self $text): string => $text->text, $texts)),
            self::read($pdf),
        );
    }

    /**
     * Find the first drawn text that contains a string.
     */
    public static function find(PdfDocument $pdf, string $text): self
    {
        foreach (self::read($pdf) as $page) {
            foreach ($page as $drawn) {
                if (str_contains($drawn->text, $text)) {
                    return $drawn;
                }
            }
        }

        throw new \RuntimeException("Text not drawn: $text");
    }
}
