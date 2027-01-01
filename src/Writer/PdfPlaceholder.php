<?php

declare(strict_types=1);

namespace PdfLib\Writer;

use PdfLib\Parser\Object\PdfObject;

/**
 * A fixed-width region inside a written object that is filled in later.
 *
 * Signing needs this: /Contents and /ByteRange can only be computed once the
 * whole file has been laid out. The placeholder is written verbatim, and the
 * writer reports the exact byte offset at which it was written. Overwrite the
 * region with exactly getLength() bytes; see IncrementalWriter::patch().
 *
 * Use a separate instance for every place in the document.
 */
final class PdfPlaceholder extends PdfObject
{
    private function __construct(private readonly string $initial) {}

    /**
     * Reserve a hex string that can hold $byteCount bytes.
     *
     * Written as "<000...0>", so getLength() is 2 * $byteCount + 2. The first
     * byte of the region is "<" and the last one is ">".
     */
    public static function hexString(int $byteCount): self
    {
        if ($byteCount < 1) {
            throw new \InvalidArgumentException('Placeholder must reserve at least one byte');
        }

        return new self('<' . str_repeat('0', $byteCount * 2) . '>');
    }

    /**
     * Reserve an array of $count integers of up to ten digits each.
     *
     * Written as "[0000000000 0000000000 ...]". The default of four integers
     * fits a /ByteRange entry.
     */
    public static function integerArray(int $count = 4): self
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('Placeholder must reserve at least one integer');
        }

        return new self('[' . implode(' ', array_fill(0, $count, '0000000000')) . ']');
    }

    /**
     * Get the number of bytes reserved in the output, delimiters included.
     */
    public function getLength(): int
    {
        return strlen($this->initial);
    }

    public function getValue(): string
    {
        return $this->initial;
    }

    public function toPdfString(): string
    {
        return $this->initial;
    }
}
