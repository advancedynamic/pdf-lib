<?php

declare(strict_types=1);

namespace PdfLib\Archive;

/**
 * Supported parts and levels of PDF/A (ISO 19005).
 */
enum PdfAConformance: string
{
    /** ISO 19005-2, level B. Files cannot be attached. */
    case PdfA2b = '2B';

    /** ISO 19005-3, level B. Files of any kind can be attached. */
    case PdfA3b = '3B';

    public function getPart(): int
    {
        return (int) $this->value[0];
    }

    public function getLevel(): string
    {
        return $this->value[1];
    }

    public function allowsAttachments(): bool
    {
        return $this === self::PdfA3b;
    }
}
