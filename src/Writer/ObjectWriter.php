<?php

declare(strict_types=1);

namespace PdfLib\Writer;

use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;

/**
 * Writes PDF objects to a byte stream.
 *
 * This is the only place where objects become bytes, so names and strings taken
 * from untrusted files cannot break out of the token they belong to.
 */
final class ObjectWriter
{
    /**
     * Maximum nesting of direct arrays and dictionaries.
     */
    private const MAX_DEPTH = 500;

    private const STREAM_END = "\nendstream";

    /**
     * Offsets of the placeholders in the most recently written object.
     *
     * @var \SplObjectStorage<PdfPlaceholder, int>
     */
    private \SplObjectStorage $placeholderOffsets;

    public function __construct()
    {
        $this->placeholderOffsets = new \SplObjectStorage();
    }

    /**
     * Write a PDF object to string.
     */
    public function write(PdfObject $object): string
    {
        $this->placeholderOffsets = new \SplObjectStorage();
        $output = '';
        $this->append($object, $output, 0);

        return $output;
    }

    /**
     * Write an indirect object definition.
     */
    public function writeIndirect(PdfObject $object, int $objectNumber, int $generationNumber = 0): string
    {
        $output = $this->beginIndirect($objectNumber, $generationNumber);
        $this->append($object, $output, 0);

        return $output . "\nendobj\n";
    }

    private function beginIndirect(int $objectNumber, int $generationNumber): string
    {
        if ($objectNumber < 1 || $generationNumber < 0 || $generationNumber > 65535) {
            throw WriteException::invalidObject("indirect object $objectNumber $generationNumber");
        }
        $this->placeholderOffsets = new \SplObjectStorage();

        return "$objectNumber $generationNumber obj\n";
    }

    /**
     * Pass an indirect object definition to $sink, in one or more pieces.
     *
     * The pieces together are what writeIndirect() returns. The data of a stream
     * is a piece of its own, so it is not copied.
     *
     * @param callable(string): void $sink
     */
    public function writeIndirectTo(
        PdfObject $object,
        int $objectNumber,
        int $generationNumber,
        callable $sink,
    ): void {
        if (!$object instanceof PdfStream) {
            $sink($this->writeIndirect($object, $objectNumber, $generationNumber));
            return;
        }

        $start = $this->beginIndirect($objectNumber, $generationNumber);
        $this->appendStreamStart($object, $start);
        $sink($start);
        $sink($object->getData());
        $sink(self::STREAM_END . "\nendobj\n");
    }

    /**
     * Get the placeholders in the string returned by the last write call.
     *
     * The value attached to each placeholder is its byte offset in that string.
     *
     * @return \SplObjectStorage<PdfPlaceholder, int>
     */
    public function getPlaceholderOffsets(): \SplObjectStorage
    {
        return $this->placeholderOffsets;
    }

    /**
     * Append the serialized object to $output.
     */
    private function append(PdfObject $object, string &$output, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw WriteException::invalidObject('structure nested deeper than ' . self::MAX_DEPTH . ' levels');
        }

        switch (true) {
            case $object instanceof PdfNull:
                $output .= 'null';
                break;
            case $object instanceof PdfBoolean:
                $output .= $object->getValue() ? 'true' : 'false';
                break;
            case $object instanceof PdfNumber:
                $output .= $this->formatNumber($object->getValue());
                break;
            case $object instanceof PdfString:
                $output .= $object->getFormat() === PdfString::FORMAT_HEX
                    ? '<' . strtoupper(bin2hex($object->getValue())) . '>'
                    : '(' . $this->escapeString($object->getValue()) . ')';
                break;
            case $object instanceof PdfName:
                $output .= $this->formatName($object->getValue());
                break;
            case $object instanceof PdfArray:
                $this->appendArray($object, $output, $depth);
                break;
            case $object instanceof PdfDictionary:
                $this->appendDictionary($object, $output, $depth);
                break;
            case $object instanceof PdfReference:
                $output .= $object->getObjectNumber() . ' ' . $object->getGenerationNumber() . ' R';
                break;
            case $object instanceof PdfStream:
                $this->appendStream($object, $output, $depth);
                break;
            case $object instanceof PdfPlaceholder:
                if ($this->placeholderOffsets->offsetExists($object)) {
                    throw WriteException::invalidObject('placeholder used more than once');
                }
                $this->placeholderOffsets[$object] = strlen($output);
                $output .= $object->getValue();
                break;
            default:
                throw new \InvalidArgumentException('Unknown PDF object type');
        }
    }

    private function appendArray(PdfArray $object, string &$output, int $depth): void
    {
        $output .= '[';
        $separator = '';
        foreach ($object->getValue() as $item) {
            $output .= $separator;
            $this->append($item, $output, $depth + 1);
            $separator = ' ';
        }
        $output .= ']';
    }

    private function appendDictionary(PdfDictionary $object, string &$output, int $depth): void
    {
        if ($object->isEmpty()) {
            $output .= '<< >>';
            return;
        }

        $output .= "<<\n";
        foreach ($object->getValue() as $key => $value) {
            // PHP turns keys such as "1" into integers.
            $output .= $this->formatName((string) $key) . ' ';
            $this->append($value, $output, $depth + 1);
            $output .= "\n";
        }
        $output .= '>>';
    }

    private function appendStream(PdfStream $object, string &$output, int $depth): void
    {
        if ($depth > 0) {
            throw WriteException::invalidObject('stream inside another object; streams must be indirect');
        }

        $this->appendStreamStart($object, $output);
        $output .= $object->getData();
        $output .= self::STREAM_END;
    }

    /**
     * Append everything of a stream that comes before its data.
     */
    private function appendStreamStart(PdfStream $object, string &$output): void
    {
        // Work on a copy: the dictionary may belong to a parsed document.
        $dictionary = clone $object->getDictionary();
        $dictionary->set(PdfName::LENGTH, PdfNumber::int(strlen($object->getData())));

        $this->appendDictionary($dictionary, $output, 0);
        $output .= "\nstream\n";
    }

    private function formatNumber(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (!is_finite($value)) {
            throw WriteException::invalidObject('number that is not finite');
        }

        // %F is independent of the locale, unlike %f.
        $formatted = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');

        return $formatted === '-0' ? '0' : $formatted;
    }

    private function formatName(string $value): string
    {
        // Regular characters stay as they are, everything else becomes #XX.
        return '/' . preg_replace_callback(
            '/[^!-~]|[#()<>\[\]{}\/%]/',
            static fn(array $match): string => sprintf('#%02X', ord($match[0])),
            $value,
        );
    }

    private function escapeString(string $value): string
    {
        return (string) preg_replace_callback(
            '/[^ -~]|[()\\\\]/',
            static fn(array $match): string => match ($match[0]) {
                "\n" => '\n',
                "\r" => '\r',
                "\t" => '\t',
                "\x08" => '\b',
                "\x0C" => '\f',
                '(' => '\(',
                ')' => '\)',
                '\\' => '\\\\',
                default => sprintf('\\%03o', ord($match[0])),
            },
            $value,
        );
    }
}
