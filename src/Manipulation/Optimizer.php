<?php

declare(strict_types=1);

namespace PdfLib\Manipulation;

use PdfLib\Exception\ParseException;
use PdfLib\Exception\WriteException;
use PdfLib\Page\PageTree;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\XrefParser;
use PdfLib\Writer\ObjectCopier;
use PdfLib\Writer\ObjectWriter;
use PdfLib\Writer\PdfWriter;

/**
 * PDF Optimizer - Reduce PDF file size.
 *
 * The document is written as a new file, with everything that can be reached from
 * its catalog and without what is left of earlier versions. If that does not
 * make it smaller, the result is the original file. Signatures do not survive a
 * new file, so signed documents are refused, and so are encrypted ones.
 *
 * @example
 * ```php
 * $optimizer = new Optimizer('document.pdf');
 * $optimizer->setLevel(Optimizer::LEVEL_MAXIMUM)
 *           ->save('optimized.pdf');
 *
 * $stats = $optimizer->getStatistics();
 * echo "Reduced by {$stats['compressionRatio']}%";
 * ```
 */
final class Optimizer
{
    // Optimization levels
    public const LEVEL_MINIMAL = 1;   // Drop unused objects, compress uncompressed streams
    public const LEVEL_STANDARD = 2;  // Also compress Flate streams again, where that helps
    public const LEVEL_MAXIMUM = 3;   // Also merge identical streams, fonts and graphics states

    /**
     * Largest stream that is unpacked to compress it again.
     */
    private const MAX_STREAM_SIZE = 64 * 1024 * 1024;

    /**
     * Types of dictionaries that only describe something. Others, such as pages
     * and form fields, are objects of their own even if they look the same.
     */
    private const MERGEABLE_TYPES = ['Font', 'FontDescriptor', 'Encoding', 'ExtGState'];

    /**
     * How many levels of objects that refer to merged objects are merged, too.
     */
    private const MAX_MERGE_PASSES = 10;

    private string $content = '';
    private string $optimizedContent = '';
    private int $level = self::LEVEL_STANDARD;
    private int $compressionLevel = 6;

    private int $objectsRemoved = 0;
    private int $duplicatesRemoved = 0;

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null) {
            $this->loadFile($filePath);
        }
    }

    /**
     * Load PDF from file.
     */
    public function loadFile(string $filePath): self
    {
        if (!is_file($filePath)) {
            throw new \InvalidArgumentException("PDF file not found: $filePath");
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $filePath");
        }

        return $this->loadContent($content);
    }

    /**
     * Load PDF from string content.
     */
    public function loadContent(string $content): self
    {
        if (!str_starts_with($content, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF content');
        }

        $this->content = $content;
        $this->optimizedContent = '';
        $this->objectsRemoved = 0;
        $this->duplicatesRemoved = 0;

        return $this;
    }

    /**
     * Set optimization level.
     */
    public function setLevel(int $level): self
    {
        if (!in_array($level, [self::LEVEL_MINIMAL, self::LEVEL_STANDARD, self::LEVEL_MAXIMUM], true)) {
            throw new \InvalidArgumentException('Invalid optimization level');
        }

        $this->level = $level;

        // Set compression level based on optimization level
        $this->compressionLevel = match ($level) {
            self::LEVEL_MINIMAL => 6,
            self::LEVEL_STANDARD => 9,
            self::LEVEL_MAXIMUM => 9,
        };

        return $this;
    }

    /**
     * Set compression level (0-9).
     */
    public function setCompressionLevel(int $level): self
    {
        $this->compressionLevel = max(0, min(9, $level));
        return $this;
    }

    /**
     * Optimize the PDF and return content.
     *
     * @throws WriteException if the document is encrypted or signed
     */
    public function optimize(): string
    {
        $this->ensureLoaded();

        $parser = PdfParser::parseString($this->content);
        $catalog = $parser->getCatalog() ?? throw new ParseException('The document has no catalog');
        $infoEntry = $parser->getTrailer()?->get('Info');
        $info = PageTree::resolve($parser, $infoEntry);
        $originalCount = count(array_filter(
            $parser->getXref(),
            static fn(array $entry): bool => $entry['type'] !== XrefParser::ENTRY_FREE,
        ));

        $writer = new PdfWriter();
        $copier = new ObjectCopier($parser, $writer);
        $root = $copier->copyObject($catalog);
        $info = $info instanceof PdfDictionary ? $copier->copyObject($info) : null;
        assert($root instanceof PdfDictionary);

        foreach ($writer->getObjects() as $entry) {
            $object = $entry['object'];
            if ($object instanceof PdfDictionary && $object->has('ByteRange') && $object->has('Contents')) {
                throw new WriteException('Cannot optimize a signed document: its signatures would become invalid');
            }
            if ($object instanceof PdfStream) {
                $writer->setObject(
                    PdfReference::create((int) $object->getObjectNumber()),
                    $this->optimizeStream($object, $writer),
                );
            }
        }

        $duplicates = $this->level >= self::LEVEL_MAXIMUM ? $this->findDuplicates($writer) : [];
        $result = $this->rebuild($writer, $root, $info instanceof PdfDictionary ? $info : null, $duplicates, $parser);

        $this->duplicatesRemoved = count($duplicates);
        // The catalog and, unless it was part of the trailer, the document information.
        $keptCount = count($writer->getObjects()) + ($info !== null && $infoEntry instanceof PdfReference ? 2 : 1);
        $this->objectsRemoved = max(0, $originalCount - $keptCount);
        if (strlen($result) >= strlen($this->content)) {
            $result = $this->content;
            $this->duplicatesRemoved = $this->objectsRemoved = 0;
        }

        return $this->optimizedContent = $result;
    }

    /**
     * Optimize and save to file.
     */
    public function save(string $outputPath): bool
    {
        $content = $this->optimize();
        return file_put_contents($outputPath, $content) !== false;
    }

    /**
     * Optimize and save to file (alias for save).
     */
    public function optimizeToFile(string $outputPath): bool
    {
        return $this->save($outputPath);
    }

    /**
     * Get optimization statistics.
     *
     * @return array{
     *     originalSize: int,
     *     optimizedSize: int,
     *     compressionRatio: float,
     *     objectsRemoved: int,
     *     duplicatesRemoved: int
     * }
     */
    public function getStatistics(): array
    {
        $originalSize = strlen($this->content);
        $optimizedSize = strlen($this->optimizedContent ?: $this->content);

        $ratio = 0.0;
        if ($originalSize > 0) {
            $ratio = (1 - ($optimizedSize / $originalSize)) * 100;
        }

        return [
            'originalSize' => $originalSize,
            'optimizedSize' => $optimizedSize,
            'compressionRatio' => round($ratio, 2),
            'objectsRemoved' => $this->objectsRemoved,
            'duplicatesRemoved' => $this->duplicatesRemoved,
        ];
    }

    /**
     * Ensure PDF is loaded.
     */
    private function ensureLoaded(): void
    {
        if ($this->content === '') {
            throw new \RuntimeException('No PDF loaded. Call loadFile() or loadContent() first.');
        }
    }

    /**
     * Get a smaller version of a stream, or the stream itself.
     */
    private function optimizeStream(PdfStream $stream, PdfWriter $writer): PdfStream
    {
        $dictionary = $stream->getDictionary();
        $filter = self::resolve($writer, $dictionary->get('Filter'));
        if ($filter instanceof PdfArray) {
            $filter = match (count($filter)) {
                0 => null,
                1 => self::resolve($writer, $filter->get(0)),
                default => $filter,
            };
        }
        $data = $stream->getData();

        if ($dictionary->has('F') || $dictionary->getType() === 'Metadata') {
            // Data in another file, or metadata that other programs look for as plain text.
            return $stream;
        }

        if ($filter === null || $filter instanceof PdfNull) {
            $plain = $data;
        } elseif ($filter instanceof PdfName && $filter->getValue() === 'FlateDecode'
            && $this->level >= self::LEVEL_STANDARD) {
            // A predictor is applied before the compression, so it is not affected.
            $plain = @gzuncompress($data, self::MAX_STREAM_SIZE);
        } else {
            return $stream;
        }

        $compressed = $plain === false || $plain === '' ? false : gzcompress($plain, $this->compressionLevel);
        if ($compressed === false || strlen($compressed) >= strlen($data)) {
            return $stream;
        }

        $dictionary = clone $dictionary;
        $dictionary->set('Filter', PdfName::create('FlateDecode'));
        if ($filter === null || $filter instanceof PdfNull) {
            $dictionary->remove('DecodeParms');
        }

        return PdfStream::fromEncoded($dictionary, $compressed);
    }

    /**
     * Find objects that can be replaced with an identical one.
     *
     * @return array<int, int> Object number to use instead, by object number
     */
    private function findDuplicates(PdfWriter $writer): array
    {
        $candidates = [];
        foreach ($writer->getObjects() as $number => ['object' => $object]) {
            if ($object instanceof PdfStream
                || ($object instanceof PdfDictionary && in_array($object->getType(), self::MERGEABLE_TYPES, true))) {
                $candidates[$number] = $object;
            }
        }

        $serializer = new ObjectWriter();
        $duplicates = [];
        $passes = 0;

        do {
            // Objects can become identical once the objects they refer to are merged.
            $known = [];
            $found = 0;
            foreach ($candidates as $number => $object) {
                $hash = hash('sha256', $serializer->write($this->replaceReferences($object, $duplicates)));
                if (isset($known[$hash])) {
                    $duplicates[$number] = $known[$hash];
                    unset($candidates[$number]);
                    $found++;
                } else {
                    $known[$hash] = $number;
                }
            }
            foreach ($duplicates as $number => $target) {
                $duplicates[$number] = $duplicates[$target] ?? $target;
            }
        } while ($found > 0 && ++$passes < self::MAX_MERGE_PASSES);

        return $duplicates;
    }

    /**
     * Write all objects but the duplicates.
     *
     * @param array<int, int> $duplicates
     */
    private function rebuild(
        PdfWriter $source,
        PdfDictionary $root,
        ?PdfDictionary $info,
        array $duplicates,
        PdfParser $parser,
    ): string {
        $writer = new PdfWriter();
        $numbers = [];
        foreach (array_keys(array_diff_key($source->getObjects(), $duplicates)) as $number) {
            $numbers[$number] = $writer->reserveObject()->getObjectNumber();
        }
        $mapping = $numbers;
        foreach ($duplicates as $number => $target) {
            $mapping[$number] = $numbers[$target];
        }

        foreach ($numbers as $old => $new) {
            $object = $source->getObject($old);
            assert($object !== null);
            $copy = $this->replaceReferences($object, $mapping);
            $writer->setObject(PdfReference::create($new), $copy === $object ? clone $copy : $copy);
        }

        $root = $this->replaceReferences($root, $mapping);
        assert($root instanceof PdfDictionary);
        $writer->setCatalog($root);
        if ($info !== null) {
            $info = $this->replaceReferences($info, $mapping);
            assert($info instanceof PdfDictionary);
            $writer->setInfo($info);
        }

        $writer->setVersion($parser->getVersion());
        $identifiers = PageTree::resolve($parser, $parser->getTrailer()?->get('ID'));
        $identifier = $identifiers instanceof PdfArray ? $identifiers->get(0) : null;
        if ($identifier instanceof PdfString && $identifier->getValue() !== '') {
            $writer->setDocumentId($identifier->getValue());
        }

        return $writer->write();
    }

    /**
     * Get a copy of an object with other object numbers in its references.
     *
     * @param array<int, int> $numbers New object numbers by old object number
     */
    private function replaceReferences(PdfObject $object, array $numbers): PdfObject
    {
        if ($object instanceof PdfReference) {
            $number = $object->getObjectNumber();

            return PdfReference::create($numbers[$number] ?? $number);
        }

        if ($object instanceof PdfArray) {
            return new PdfArray(array_map(
                fn(PdfObject $item): PdfObject => $this->replaceReferences($item, $numbers),
                $object->getValue(),
            ));
        }

        if ($object instanceof PdfDictionary) {
            return new PdfDictionary(array_map(
                fn(PdfObject $item): PdfObject => $this->replaceReferences($item, $numbers),
                $object->getValue(),
            ));
        }

        if ($object instanceof PdfStream) {
            $dictionary = $this->replaceReferences($object->getDictionary(), $numbers);
            assert($dictionary instanceof PdfDictionary);

            return PdfStream::fromEncoded($dictionary, $object->getData());
        }

        return $object;
    }

    private static function resolve(PdfWriter $writer, ?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference && $i < 32; $i++) {
            $object = $writer->getObject($object->getObjectNumber());
        }

        return $object;
    }
}
