<?php

declare(strict_types=1);

namespace PdfLib\Writer;

use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Security\Encryption\EncryptionHandler;
use PdfLib\Security\Encryption\StandardDecryptor;

/**
 * Main PDF writer - generates complete PDF documents.
 */
final class PdfWriter
{
    private ObjectWriter $objectWriter;
    private StreamWriter $streamWriter;
    private XrefWriter $xrefWriter;

    /**
     * PDF version to write.
     */
    private string $version = '1.7';

    /**
     * Objects to write.
     *
     * @var array<int, array{object: PdfObject, generation: int}>
     */
    private array $objects = [];

    /**
     * Functions that create objects, by object number; see deferObject().
     *
     * @var array<int, \Closure(): PdfObject>
     */
    private array $deferred = [];

    /**
     * Next object number to assign.
     */
    private int $nextObjectNumber = 1;

    /**
     * Document catalog reference.
     */
    private ?PdfReference $catalogRef = null;

    /**
     * Document info reference.
     */
    private ?PdfReference $infoRef = null;

    /**
     * Encryption dictionary reference.
     */
    private ?PdfReference $encryptRef = null;

    /**
     * Encryption handler for encrypting streams/strings.
     */
    private ?EncryptionHandler $encryptionHandler = null;

    /**
     * Encryption key.
     */
    private string $encryptionKey = '';

    /**
     * First part of the file identifier, as raw bytes.
     */
    private ?string $documentId = null;

    public function __construct()
    {
        $this->objectWriter = new ObjectWriter();
        $this->streamWriter = new StreamWriter();
        $this->xrefWriter = new XrefWriter();
    }

    /**
     * Set PDF version.
     */
    public function setVersion(string $version): self
    {
        $this->version = $version;
        return $this;
    }

    /**
     * Get PDF version.
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * Set cross-reference format.
     */
    public function setXrefFormat(string $format): self
    {
        $this->xrefWriter->setFormat($format);
        return $this;
    }

    /**
     * Enable or disable compression.
     */
    public function setCompression(bool $enabled): self
    {
        if ($enabled) {
            $this->streamWriter->setDefaultFilter(StreamWriter::FILTER_FLATE);
        } else {
            $this->streamWriter->setDefaultFilter(null);
        }
        return $this;
    }

    /**
     * Set compression level (0-9).
     */
    public function setCompressionLevel(int $level): self
    {
        $this->streamWriter->setCompressionLevel($level);
        return $this;
    }

    /**
     * Reserve an object number for an object that is supplied later.
     *
     * Needed when objects refer to each other. Every reserved number must be
     * filled with setObject() before write() is called.
     */
    public function reserveObject(): PdfReference
    {
        return PdfReference::create($this->nextObjectNumber++);
    }

    /**
     * Set or replace the object behind a reference returned by this writer.
     */
    public function setObject(PdfReference $reference, PdfObject $object): self
    {
        $objectNumber = $reference->getObjectNumber();
        $generation = $reference->getGenerationNumber();

        if ($objectNumber < 1 || $objectNumber >= $this->nextObjectNumber) {
            throw WriteException::invalidObject("object number $objectNumber was not assigned by this writer");
        }

        $object->setIndirect($objectNumber, $generation);
        $this->objects[$objectNumber] = [
            'object' => $object,
            'generation' => $generation,
        ];
        unset($this->deferred[$objectNumber]);

        return $this;
    }

    /**
     * Add an object that is created only when it is written, and not kept.
     *
     * This saves memory for large streams that can be made from data that exists
     * anyway, such as compressed images.
     *
     * @param \Closure(): PdfObject $create Called whenever the object is needed, and
     *                                      must return an equal object each time
     */
    public function deferObject(\Closure $create): PdfReference
    {
        $reference = $this->reserveObject();
        $this->deferred[$reference->getObjectNumber()] = $create;

        return $reference;
    }

    /**
     * Set the file identifier written to /ID, as raw bytes.
     *
     * Encryption keys up to revision 4 depend on it, so it must be the same
     * value that was used to compute the key. A random one is used by default.
     */
    public function setDocumentId(string $id): self
    {
        if ($id === '') {
            throw new \InvalidArgumentException('Document ID must not be empty');
        }
        $this->documentId = $id;
        return $this;
    }

    /**
     * Number the objects from $objectNumber on, because they go into a file that
     * has others already.
     *
     * @internal
     */
    public function startAt(int $objectNumber): self
    {
        if ($this->nextObjectNumber !== 1 || $objectNumber < 1) {
            throw new \LogicException('The first object number must be positive and set before adding objects');
        }
        $this->nextObjectNumber = $objectNumber;

        return $this;
    }

    /**
     * Add an object and return its reference.
     */
    public function addObject(PdfObject $object, int $generation = 0): PdfReference
    {
        $objectNumber = $this->nextObjectNumber++;
        $object->setIndirect($objectNumber, $generation);

        $this->objects[$objectNumber] = [
            'object' => $object,
            'generation' => $generation,
        ];

        return PdfReference::create($objectNumber, $generation);
    }

    /**
     * Set the document catalog.
     */
    public function setCatalog(PdfDictionary $catalog): PdfReference
    {
        $catalog->set('Type', PdfName::create('Catalog'));
        $this->catalogRef = $this->addObject($catalog);
        return $this->catalogRef;
    }

    /**
     * Set the document info dictionary.
     */
    public function setInfo(PdfDictionary $info): PdfReference
    {
        $this->infoRef = $this->addObject($info);
        return $this->infoRef;
    }

    /**
     * Set the encryption dictionary.
     */
    public function setEncrypt(PdfDictionary $encrypt): PdfReference
    {
        $this->encryptRef = $this->addObject($encrypt);
        return $this->encryptRef;
    }

    /**
     * Set encryption handler and key for encrypting streams/strings.
     *
     * Requires setEncrypt() with the matching encryption dictionary, and
     * setDocumentId() if the key was derived from a document ID. All strings
     * and streams are encrypted by write(), except the encryption dictionary.
     */
    public function setEncryption(
        EncryptionHandler $handler,
        string $key,
    ): self {
        $this->encryptionHandler = $handler;
        $this->encryptionKey = $key;
        return $this;
    }

    /**
     * Check if encryption is enabled.
     */
    public function isEncrypted(): bool
    {
        return $this->encryptionHandler !== null;
    }

    /**
     * Get the stream writer for creating compressed streams.
     */
    public function getStreamWriter(): StreamWriter
    {
        return $this->streamWriter;
    }

    /**
     * Get the object writer.
     */
    public function getObjectWriter(): ObjectWriter
    {
        return $this->objectWriter;
    }

    /**
     * Get next available object number.
     */
    public function getNextObjectNumber(): int
    {
        return $this->nextObjectNumber;
    }

    /**
     * Write the complete PDF document to a string.
     */
    public function write(): string
    {
        $output = '';
        $this->produce(static function (string $bytes) use (&$output): void {
            $output .= $bytes;
        });

        return $output;
    }

    /**
     * Write the complete PDF document to an open stream, object by object.
     *
     * The bytes are those that write() returns, but they are never held in memory
     * as a whole. The stream does not have to be seekable, and is left open.
     *
     * If this fails, an incomplete document may have been written already.
     *
     * @param resource $handle Writable stream, for example from fopen()
     * @return int Number of bytes written
     */
    public function writeToStream($handle): int
    {
        if (!is_resource($handle) || get_resource_type($handle) !== 'stream') {
            throw new \InvalidArgumentException('Expected an open stream');
        }

        $size = 0;
        $this->produce(static function (string $bytes) use ($handle, &$size): void {
            self::writeBytes($handle, $bytes);
            $size += strlen($bytes);
        });

        return $size;
    }

    /**
     * Write all bytes, also to streams that accept only a part at a time.
     *
     * @param resource $handle
     *
     * @internal
     */
    public static function writeBytes($handle, string $bytes): void
    {
        if (!is_resource($handle) || get_resource_type($handle) !== 'stream') {
            throw new \InvalidArgumentException('Expected an open stream');
        }

        $length = strlen($bytes);
        for ($position = 0; $position < $length; $position += $written) {
            // Chunks, because substr() copies what is left after a partial write.
            $written = @fwrite($handle, $position === 0 ? $bytes : substr($bytes, $position, 65536));
            if ($written === false || $written === 0) {
                throw WriteException::streamError('the output stream does not accept more data');
            }
        }
    }

    /**
     * Produce the bytes of the document in order.
     *
     * @param callable(string): void $sink
     */
    private function produce(callable $sink): void
    {
        if ($this->catalogRef === null) {
            throw WriteException::invalidObject('Document catalog not set');
        }

        if (($this->encryptionHandler === null) !== ($this->encryptRef === null)) {
            throw new WriteException('Encryption needs both setEncryption() and setEncrypt()');
        }

        for ($objNum = 1; $objNum < $this->nextObjectNumber; $objNum++) {
            if (!isset($this->objects[$objNum]) && !isset($this->deferred[$objNum])) {
                throw WriteException::invalidObject("object number $objNum was reserved but never set");
            }
        }

        $position = 0;
        $write = static function (string $bytes) use ($sink, &$position): void {
            $sink($bytes);
            $position += strlen($bytes);
        };

        $write($this->writeHeader());

        // Object 0 is always free
        $xrefEntries = [0 => [
            'offset' => 0,
            'generation' => 65535,
            'inUse' => false,
        ]];

        for ($objNum = 1; $objNum < $this->nextObjectNumber; $objNum++) {
            $generation = $this->objects[$objNum]['generation'] ?? 0;
            $object = $this->getObject($objNum);
            assert($object !== null);
            $xrefEntries[$objNum] = [
                'offset' => $position,
                'generation' => $generation,
                'inUse' => true,
            ];
            $this->objectWriter->writeIndirectTo(
                $this->encryptObject($object, $objNum, $generation),
                $objNum,
                $generation,
                $write,
            );
            // Before the next one is created.
            unset($object);
        }

        $xrefOffset = $position;
        $trailer = $this->xrefWriter->createTrailer(
            $this->nextObjectNumber,
            $this->catalogRef,
            $this->infoRef,
            $this->documentId ?? random_bytes(16),
            $this->encryptRef,
        );
        $write($this->xrefWriter->write($xrefEntries, $trailer, $xrefOffset));
        $write("startxref\n$xrefOffset\n%%EOF\n");
    }

    /**
     * Write PDF to a file.
     */
    public function writeToFile(string $path): void
    {
        $content = $this->write();

        $result = file_put_contents($path, $content);
        if ($result === false) {
            throw WriteException::fileError($path, 'Could not write to file');
        }
    }

    /**
     * Write PDF to a file, object by object.
     *
     * The document goes to a temporary file in the same directory first, which
     * replaces $path once it is complete. An error therefore leaves an existing
     * file as it was. Only local files are supported; use writeToStream() for
     * anything else.
     */
    public function streamToFile(string $path): void
    {
        self::replaceFile($path, function ($handle): void {
            $this->writeToStream($handle);
        });
    }

    /**
     * Create or replace a local file with what $write writes to a stream.
     *
     * @param callable(resource): void $write
     *
     * @internal
     */
    public static function replaceFile(string $path, callable $write): void
    {
        if (str_contains($path, '://')) {
            throw WriteException::fileError($path, 'Only local files can be replaced');
        }
        if (file_exists($path) && !is_file($path)) {
            throw WriteException::fileError($path, 'It is not a regular file');
        }

        // The target of a symbolic link is replaced, not the link.
        $target = is_link($path) ? realpath($path) : $path;
        if ($target === false) {
            throw WriteException::fileError($path, 'It is a broken link');
        }
        $exists = is_file($target);
        if ($exists && !is_writable($target)) {
            throw WriteException::fileError($path, 'It is not writable');
        }

        $temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw WriteException::fileError($path, 'Could not create a file in its directory');
        }

        $isComplete = false;
        try {
            $write($handle);
            $isFlushed = fflush($handle);
            $isComplete = fclose($handle) && $isFlushed;
            if ($isComplete && $exists) {
                @chmod($temporary, fileperms($target) & 0777);
            }
            $isComplete = $isComplete && @rename($temporary, $target);
        } finally {
            if (!$isComplete) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                @unlink($temporary);
            }
        }

        if (!$isComplete) {
            throw WriteException::fileError($path, 'Could not write to file');
        }
    }

    /**
     * Return an encrypted copy of an object, or the object if nothing applies.
     */
    private function encryptObject(PdfObject $object, int $objNum, int $generation): PdfObject
    {
        if ($this->encryptionHandler === null || $objNum === $this->encryptRef?->getObjectNumber()) {
            return $object;
        }

        if ($object instanceof PdfString) {
            return PdfString::hex(
                $this->encryptionHandler->encrypt($object->getValue(), $this->encryptionKey, $objNum, $generation),
            );
        }

        if ($object instanceof PdfArray) {
            $items = [];
            foreach ($object->getValue() as $item) {
                $items[] = $this->encryptObject($item, $objNum, $generation);
            }
            return new PdfArray($items);
        }

        if ($object instanceof PdfDictionary) {
            $isSignature = StandardDecryptor::isSignature($object);
            $entries = new PdfDictionary();
            foreach ($object->getValue() as $key => $value) {
                // Readers take the signature itself as it is.
                $entries->set((string) $key, $isSignature && (string) $key === 'Contents'
                    ? $value
                    : $this->encryptObject($value, $objNum, $generation));
            }
            return $entries;
        }

        if ($object instanceof PdfStream) {
            if ($object->getDictionary()->getType() === 'Metadata' && !$this->encryptsMetadata()) {
                return $object;
            }

            $filter = $object->getDictionary()->get('Filter');
            $filter = $filter instanceof PdfArray ? $filter->get(0) : $filter;
            if ($filter instanceof PdfName && $filter->getValue() === 'Crypt') {
                throw WriteException::invalidObject('stream with a Crypt filter, which is not supported here');
            }

            $dictionary = $this->encryptObject($object->getDictionary(), $objNum, $generation);
            assert($dictionary instanceof PdfDictionary);
            return PdfStream::fromEncoded(
                $dictionary,
                $this->encryptionHandler->encrypt($object->getData(), $this->encryptionKey, $objNum, $generation),
            );
        }

        return $object;
    }

    /**
     * Check the /EncryptMetadata flag of the encryption dictionary.
     */
    private function encryptsMetadata(): bool
    {
        $encrypt = $this->encryptRef === null ? null : $this->getObject($this->encryptRef->getObjectNumber());
        $flag = $encrypt instanceof PdfDictionary ? $encrypt->get('EncryptMetadata') : null;

        return !$flag instanceof PdfBoolean || $flag->getValue();
    }

    /**
     * Write PDF header.
     */
    private function writeHeader(): string
    {
        $version = $this->version;
        if ($this->xrefWriter->getFormat() === XrefWriter::FORMAT_STREAM && version_compare($version, '1.5', '<')) {
            // Cross-reference streams do not exist before PDF 1.5.
            $version = '1.5';
        }
        $header = "%PDF-$version\n";

        // Add binary marker (4 bytes with high bit set)
        // This helps identify the file as binary
        $header .= "%\xE2\xE3\xCF\xD3\n";

        return $header;
    }

    /**
     * Reset the writer for a new document.
     */
    public function reset(): self
    {
        $this->objects = [];
        $this->deferred = [];
        $this->nextObjectNumber = 1;
        $this->catalogRef = null;
        $this->infoRef = null;
        $this->encryptRef = null;
        $this->encryptionHandler = null;
        $this->encryptionKey = '';
        $this->documentId = null;
        return $this;
    }

    /**
     * Get encryption handler.
     */
    public function getEncryptionHandler(): ?EncryptionHandler
    {
        return $this->encryptionHandler;
    }

    /**
     * Get encryption key.
     */
    public function getEncryptionKey(): string
    {
        return $this->encryptionKey;
    }

    /**
     * Create a simple PDF document with minimal content.
     */
    public static function createMinimalDocument(): self
    {
        $writer = new self();

        // Create empty page
        $mediaBox = PdfArray::fromValues([0, 0, 612, 792]); // Letter size

        $page = new PdfDictionary();
        $page->set('Type', PdfName::create('Page'));
        $page->set('MediaBox', $mediaBox);
        $page->set('Resources', new PdfDictionary());
        $pageRef = $writer->addObject($page);

        // Create pages dictionary
        $pages = new PdfDictionary();
        $pages->set('Type', PdfName::create('Pages'));
        $pages->set('Kids', PdfArray::fromValues([$pageRef]));
        $pages->set('Count', PdfNumber::int(1));
        $pagesRef = $writer->addObject($pages);

        // Update page parent
        $page->set('Parent', $pagesRef);

        // Create catalog
        $catalog = new PdfDictionary();
        $catalog->set('Pages', $pagesRef);
        $writer->setCatalog($catalog);

        // Create info
        $info = new PdfDictionary();
        $info->set('Producer', PdfString::literal('PdfLib'));
        $info->set('CreationDate', PdfString::literal(
            'D:' . date('YmdHis') . 'Z',
        ));
        $writer->setInfo($info);

        return $writer;
    }

    /**
     * Get all registered objects.
     *
     * @return array<int, array{object: PdfObject, generation: int}>
     */
    public function getObjects(): array
    {
        $objects = $this->objects;
        foreach ($this->deferred as $objectNumber => $create) {
            $objects[$objectNumber] = ['object' => $create(), 'generation' => 0];
        }
        ksort($objects);

        return $objects;
    }

    /**
     * Get an object by its number.
     */
    public function getObject(int $objectNumber): ?PdfObject
    {
        if (isset($this->deferred[$objectNumber])) {
            return ($this->deferred[$objectNumber])()->setIndirect($objectNumber);
        }

        return $this->objects[$objectNumber]['object'] ?? null;
    }
}
