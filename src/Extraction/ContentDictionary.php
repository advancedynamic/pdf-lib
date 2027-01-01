<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * An inline dictionary in a content stream or CMap.
 *
 * @internal
 */
final class ContentDictionary
{
    /**
     * @param array<array-key, mixed> $entries Operands by key, without the leading slash
     */
    public function __construct(
        public readonly array $entries,
    ) {}
}
