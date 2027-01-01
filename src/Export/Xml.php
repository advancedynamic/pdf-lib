<?php

declare(strict_types=1);

namespace PdfLib\Export;

/**
 * Escapes text for the XML parts of Office documents.
 *
 * @internal
 */
final class Xml
{
    /**
     * Escape text for element content and attribute values.
     *
     * Control characters that XML does not allow are removed. Invalid UTF-8 is
     * replaced by U+FFFD.
     */
    public static function escape(string $text): string
    {
        return htmlspecialchars(
            (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text),
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED,
            'UTF-8',
        );
    }
}
