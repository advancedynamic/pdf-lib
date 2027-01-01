<?php

declare(strict_types=1);

namespace PdfLib\Extraction;

/**
 * An operator token in a content stream.
 *
 * @internal
 */
final class ContentOperator
{
    public function __construct(
        public readonly string $name,
    ) {}
}
