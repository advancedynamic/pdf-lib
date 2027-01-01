<?php

declare(strict_types=1);

namespace PdfLib\Import;

/**
 * Limits for Office files, which can be far larger than their ZIP archive.
 *
 * A file that exceeds a limit is refused with a ConversionException. Raise a
 * limit only for files from a trusted source. Files close to the limits need
 * several hundred MB of memory.
 */
final class OfficeLimits
{
    /**
     * @param int $maxEntries Files in the archive
     * @param int $maxEntryBytes Uncompressed size of one file
     * @param int $maxTotalBytes Uncompressed size of all files that are read
     * @param int $maxXmlNodes Elements, attributes and texts in one XML file
     * @param int $maxCells Cells with content in a workbook
     * @param int $maxTextBytes Text in all cells, slides or paragraphs, counting repeated text each time
     * @param int $maxPages Pages of the PDF file
     */
    public function __construct(
        public readonly int $maxEntries = 10_000,
        public readonly int $maxEntryBytes = 50_000_000,
        public readonly int $maxTotalBytes = 150_000_000,
        public readonly int $maxXmlNodes = 500_000,
        public readonly int $maxCells = 100_000,
        public readonly int $maxTextBytes = 10_000_000,
        public readonly int $maxPages = 2000,
    ) {}
}
