<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Pdf;

use PdfLib\Parser\Object\PdfString;

/**
 * Text strings in signature dictionaries.
 *
 * @internal
 */
final class PdfText
{
    /**
     * Encode UTF-8 text: ASCII as it is, anything else as UTF-16BE.
     */
    public static function encode(string $utf8): PdfString
    {
        if (!mb_check_encoding($utf8, 'UTF-8')) {
            throw new \InvalidArgumentException('Text is not valid UTF-8');
        }

        return preg_match('/^[\t\n\r -~]*$/D', $utf8) === 1
            ? PdfString::literal($utf8)
            : PdfString::hex("\xFE\xFF" . mb_convert_encoding($utf8, 'UTF-16BE', 'UTF-8'));
    }

    /**
     * Decode to UTF-8. Bytes that only PDFDocEncoding defines are read as Latin-1.
     */
    public static function decode(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFE\xFF") => mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($bytes, "\xFF\xFE") => mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($bytes, "\xEF\xBB\xBF") => mb_scrub(substr($bytes, 3), 'UTF-8'),
            default => mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1'),
        };
    }
}
