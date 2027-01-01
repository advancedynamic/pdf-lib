<?php

declare(strict_types=1);

namespace PdfLib\Export;

use PdfLib\Exception\ParseException;
use PdfLib\Extraction\TextExtractor;

/**
 * Lists the pages that a converter has to process.
 *
 * @internal
 */
final class PageSelection
{
    /**
     * @param array<int>|null $pages Page numbers (1-based) or null for all; numbers
     *     that do not exist are left out
     * @return \Generator<int, int> Zero-based page indexes
     * @throws ParseException If no page of the document can be found
     */
    public static function indexes(TextExtractor $extractor, ?array $pages): \Generator
    {
        // The declared number may be far too high, so the pages themselves decide.
        $count = $extractor->getPageCount();
        if ($count < 1 || !$extractor->hasPage(0)) {
            throw ParseException::corruptedFile('The document has no pages');
        }

        if ($pages !== null) {
            foreach ($pages as $page) {
                if ($page >= 1 && $page <= $count && $extractor->hasPage($page - 1)) {
                    yield $page - 1;
                }
            }

            return;
        }

        for ($index = 0; $index < $count && $extractor->hasPage($index); $index++) {
            yield $index;
        }
    }
}
