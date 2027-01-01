<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Pdf;

use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;

/**
 * A terminal form field of an existing document with its first widget.
 *
 * @internal
 */
final class SignatureFieldNode
{
    /**
     * @param string $name Fully qualified name
     * @param string|null $type Value of /FT, possibly inherited
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $type,
        public readonly ?PdfReference $reference,
        public readonly PdfDictionary $dictionary,
        public readonly ?PdfReference $widgetReference,
        public readonly PdfDictionary $widget,
    ) {}

    public function isSignature(): bool
    {
        return $this->type === 'Sig';
    }
}
