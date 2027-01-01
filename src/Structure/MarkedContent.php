<?php

declare(strict_types=1);

namespace PdfLib\Structure;

use PdfLib\Page\Page;

/**
 * Part of a page that belongs to a structure element.
 *
 * @internal
 */
final class MarkedContent
{
    /**
     * @param int $id Marked-content identifier (MCID), unique on its page
     */
    public function __construct(
        public readonly Page $page,
        public readonly int $id,
    ) {}
}
