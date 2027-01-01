<?php

declare(strict_types=1);

namespace PdfLib\Document;

/**
 * Builds the HTTP header that names a download (RFC 6266).
 *
 * @internal
 */
final class ContentDisposition
{
    /**
     * Get the header value for a file name from an untrusted source.
     *
     * Directories, control characters and everything else that could end the
     * quoted name or start another header is removed.
     */
    public static function create(string $filename, bool $isAttachment): string
    {
        $filename = mb_scrub($filename, 'UTF-8');
        $filename = (string) preg_replace('/^.*[\/\\\\]/s', '', $filename);
        $filename = trim((string) preg_replace('/[\p{C}\p{Zl}\p{Zp}]/u', '', $filename));
        if ($filename === '' || trim($filename, '.') === '') {
            $filename = 'document.pdf';
        }

        $ascii = (string) preg_replace('/[^ -~]/u', '_', $filename);
        $ascii = str_replace(['"', '%', ';'], '_', $ascii);

        $value = ($isAttachment ? 'attachment' : 'inline') . '; filename="' . $ascii . '"';
        if ($ascii !== $filename) {
            $value .= "; filename*=UTF-8''" . rawurlencode($filename);
        }

        return $value;
    }
}
