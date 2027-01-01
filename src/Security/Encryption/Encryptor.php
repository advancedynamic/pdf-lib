<?php

declare(strict_types=1);

namespace PdfLib\Security\Encryption;

use PdfLib\Document\PdfDocument;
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
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\XrefParser;
use PdfLib\Writer\ObjectWriter;
use PdfLib\Writer\XrefWriter;

/**
 * PDF Encryptor - Encrypt PDF documents with passwords and permissions.
 *
 * The document is written anew with all object numbers unchanged. Object streams
 * are unpacked, and earlier versions of incrementally updated objects are dropped.
 * Existing digital signatures become invalid, as with any change to a signed file.
 *
 * Without an owner password the user password also gives owner access, so the
 * permissions have no effect. Use RC4 only for very old readers; it is broken.
 *
 * @example
 * ```php
 * $encryptor = new Encryptor('document.pdf');
 * $encryptor->setUserPassword('user123')
 *           ->setOwnerPassword('owner456')
 *           ->setEncryptionMode(Encryptor::AES_256)
 *           ->allowPrinting()
 *           ->allowModifying(false)
 *           ->save('encrypted.pdf');
 * ```
 */
final class Encryptor
{
    // Encryption modes
    public const RC4_40 = 0;
    public const RC4_128 = 1;
    public const AES_128 = 2;
    public const AES_256 = 3;

    /**
     * Gaps in the object numbers up to this size are filled with free entries.
     */
    private const MAX_FREE_ENTRIES = 100000;

    private ?PdfParser $parser = null;

    private string $userPassword = '';
    private string $ownerPassword = '';
    private int $encryptionMode = self::AES_128;
    private Permissions $permissions;

    private string $documentId = '';

    /**
     * @param string|null $password Password of the file, if it is encrypted already
     */
    public function __construct(?string $filePath = null, #[\SensitiveParameter] ?string $password = null)
    {
        $this->permissions = Permissions::allowAll();

        if ($filePath !== null) {
            $this->loadFile($filePath, $password);
        }
    }

    /**
     * Load PDF from file.
     *
     * @param string|null $password Password of the file, if it is encrypted already
     */
    public function loadFile(string $filePath, #[\SensitiveParameter] ?string $password = null): self
    {
        if (!file_exists($filePath)) {
            throw new \InvalidArgumentException("PDF file not found: $filePath");
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $filePath");
        }

        return $this->loadContent($content, $password);
    }

    /**
     * Load PDF from string content.
     *
     * A document that is encrypted already is only accepted with its user or owner
     * password, which may be empty. Its encryption is replaced with the new one.
     *
     * @throws InvalidPasswordException if that password is missing or wrong
     */
    public function loadContent(string $content, #[\SensitiveParameter] ?string $password = null): self
    {
        if (!str_starts_with($content, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF content');
        }

        $parser = PdfParser::parseString($content, $password);
        if ($password === null && $parser->isEncrypted()) {
            // It opened with the empty user password, but replacing the
            // encryption has to be asked for.
            throw InvalidPasswordException::alreadyEncrypted();
        }

        $this->parser = $parser;
        $this->documentId = '';

        return $this;
    }

    /**
     * Set user password (required to open document).
     */
    public function setUserPassword(string $password): self
    {
        $this->userPassword = $password;
        return $this;
    }

    /**
     * Set owner password (required for full access).
     */
    public function setOwnerPassword(string $password): self
    {
        $this->ownerPassword = $password;
        return $this;
    }

    /**
     * Set both passwords at once.
     */
    public function setPasswords(string $userPassword, string $ownerPassword): self
    {
        $this->userPassword = $userPassword;
        $this->ownerPassword = $ownerPassword;
        return $this;
    }

    /**
     * Set encryption mode.
     */
    public function setEncryptionMode(int $mode): self
    {
        if (!in_array($mode, [self::RC4_40, self::RC4_128, self::AES_128, self::AES_256], true)) {
            throw new \InvalidArgumentException('Invalid encryption mode');
        }

        $this->encryptionMode = $mode;
        return $this;
    }

    /**
     * Set permissions object.
     */
    public function setPermissions(Permissions $permissions): self
    {
        $this->permissions = $permissions;
        return $this;
    }

    /**
     * Allow all permissions.
     */
    public function allowAllPermissions(): self
    {
        $this->permissions = Permissions::allowAll();
        return $this;
    }

    /**
     * Deny all permissions.
     */
    public function denyAllPermissions(): self
    {
        $this->permissions = Permissions::denyAll();
        return $this;
    }

    /**
     * Allow printing.
     */
    public function allowPrinting(bool $allow = true): self
    {
        $this->permissions->allowPrinting($allow);
        return $this;
    }

    /**
     * Allow high-quality printing.
     */
    public function allowHighQualityPrinting(bool $allow = true): self
    {
        $this->permissions->allowHighQualityPrinting($allow);
        return $this;
    }

    /**
     * Allow modifying.
     */
    public function allowModifying(bool $allow = true): self
    {
        $this->permissions->allowModifying($allow);
        return $this;
    }

    /**
     * Allow copying.
     */
    public function allowCopying(bool $allow = true): self
    {
        $this->permissions->allowCopying($allow);
        return $this;
    }

    /**
     * Allow annotations.
     */
    public function allowAnnotations(bool $allow = true): self
    {
        $this->permissions->allowAnnotations($allow);
        return $this;
    }

    /**
     * Allow form filling.
     */
    public function allowFormFilling(bool $allow = true): self
    {
        $this->permissions->allowFormFilling($allow);
        return $this;
    }

    /**
     * Allow extraction.
     */
    public function allowExtraction(bool $allow = true): self
    {
        $this->permissions->allowExtraction($allow);
        return $this;
    }

    /**
     * Allow assembly.
     */
    public function allowAssembly(bool $allow = true): self
    {
        $this->permissions->allowAssembly($allow);
        return $this;
    }

    /**
     * Get the encryption handler for the current mode.
     */
    public function getHandler(): EncryptionHandler
    {
        return match ($this->encryptionMode) {
            self::RC4_40 => Rc4Handler::rc4_40(),
            self::RC4_128 => Rc4Handler::rc4_128(),
            self::AES_128 => new Aes128Handler(),
            default => new Aes256Handler(),
        };
    }

    /**
     * Get minimum PDF version for current encryption mode.
     */
    public function getMinimumVersion(): string
    {
        return match ($this->encryptionMode) {
            self::RC4_40 => '1.1',
            self::RC4_128 => '1.4',
            self::AES_128 => '1.5',
            default => '1.7',
        };
    }

    /**
     * Encrypt and return the PDF content as a string.
     *
     * @throws WriteException if the document has no catalog
     */
    public function encryptToString(): string
    {
        $parser = $this->getParser();
        $root = $parser->getTrailer()?->get('Root');
        if (!$root instanceof PdfReference || $parser->getCatalog() === null) {
            throw new WriteException('Cannot encrypt a document without a catalog');
        }

        $security = $this->buildSecurity();
        $handler = $this->getHandler();
        $objectWriter = new ObjectWriter();

        $version = $parser->getVersion();
        if (version_compare($version, $this->getMinimumVersion(), '<')) {
            $version = $this->getMinimumVersion();
        }

        $output = "%PDF-{$version}\n%\xE2\xE3\xCF\xD3\n";
        $entries = [];
        $write = static function (PdfObject $object, int $number, int $generation) use (&$output, &$entries, $objectWriter): void {
            $entries[$number] = ['offset' => strlen($output), 'generation' => $generation, 'inUse' => true];
            $output .= $objectWriter->writeIndirect($object, $number, $generation);
        };

        foreach ($this->getObjectNumbers($parser) as $number) {
            $object = $parser->getObject($number);
            if ($object === null || $this->isFileStructure($object)) {
                continue;
            }

            if ($number === $root->getObjectNumber() && $object instanceof PdfDictionary) {
                $object = $this->declareExtension($object, $version);
            }
            // Read it after the object, whose entry may have been corrected.
            $generation = $parser->getXref()[$number]['generation'];
            $write($this->encryptObject($object, $handler, $security['key'], $number, $generation), $number, $generation);
        }

        $nextNumber = $parser->getNextObjectId();
        $trailer = new PdfDictionary();
        $trailer->set('Root', $root);

        $info = $parser->getTrailer()->get('Info');
        if ($info instanceof PdfDictionary) {
            // Strings in the trailer itself are never encrypted.
            $write($this->encryptObject($info, $handler, $security['key'], $nextNumber, 0), $nextNumber, 0);
            $info = PdfReference::create($nextNumber++);
        }
        if ($info instanceof PdfReference) {
            $trailer->set('Info', $info);
        }

        $write($security['dictionary'], $nextNumber, 0);
        $trailer->set('Encrypt', PdfReference::create($nextNumber));
        $trailer->set('ID', new PdfArray([PdfString::hex($this->getDocumentId()), PdfString::hex(random_bytes(16))]));
        $trailer->set('Size', PdfNumber::int($nextNumber + 1));

        $xrefOffset = strlen($output);
        $output .= (new XrefWriter())->write($this->addFreeEntries($entries, $nextNumber), $trailer, $xrefOffset);

        return $output . "startxref\n{$xrefOffset}\n%%EOF\n";
    }

    /**
     * Not available: PdfDocument cannot represent an encrypted document.
     *
     * It would be written again without encryption, and without the content of
     * its pages.
     *
     * @deprecated Use encryptToString() or save()
     *
     * @throws \LogicException always
     */
    public function encrypt(): PdfDocument
    {
        throw new \LogicException(
            'PdfDocument cannot hold an encrypted document. Use encryptToString() or save() instead.',
        );
    }

    /**
     * Get the numbers of the objects to write, in ascending order.
     *
     * @return list<int>
     */
    private function getObjectNumbers(PdfParser $parser): array
    {
        $oldEncrypt = $parser->getTrailer()?->get('Encrypt');
        $numbers = [];

        foreach ($parser->getXref() as $number => $entry) {
            $isOldEncrypt = $oldEncrypt instanceof PdfReference && $oldEncrypt->getObjectNumber() === $number;
            if ($number > 0 && $entry['type'] !== XrefParser::ENTRY_FREE && !$isOldEncrypt) {
                $numbers[] = $number;
            }
        }
        sort($numbers);

        return $numbers;
    }

    /**
     * Check for streams that belong to the structure of the old file.
     *
     * Their objects are written one by one, and the new file has its own table.
     */
    private function isFileStructure(PdfObject $object): bool
    {
        return $object instanceof PdfStream
            && in_array($object->getDictionary()->getType(), ['XRef', 'ObjStm'], true);
    }

    /**
     * Announce AES-256 in the catalog of files before PDF 2.0.
     */
    private function declareExtension(PdfDictionary $catalog, string $version): PdfDictionary
    {
        if ($this->encryptionMode !== self::AES_256 || version_compare($version, '2.0', '>=')) {
            return $catalog;
        }

        $extensions = $catalog->get('Extensions');
        if ($extensions instanceof PdfReference) {
            $extensions = $this->getParser()->resolveReference($extensions);
        }
        $extensions = $extensions instanceof PdfDictionary ? clone $extensions : new PdfDictionary();
        $extensions->set('ADBE', PdfDictionary::fromValues([
            'BaseVersion' => PdfName::create('1.7'),
            'ExtensionLevel' => 8,
        ]));

        return (clone $catalog)->set('Extensions', $extensions);
    }

    /**
     * Mark object numbers that are not used as free.
     *
     * @param array<int, array{offset: int, generation: int, inUse: bool}> $entries
     * @return array<int, array{offset: int, generation: int, inUse: bool}>
     */
    private function addFreeEntries(array $entries, int $lastNumber): array
    {
        $free = ['offset' => 0, 'generation' => 65535, 'inUse' => false];
        $entries[0] = $free;

        // A table without gaps is what the specification asks for. With very
        // large gaps, separate subsections are the lesser evil.
        if ($lastNumber + 1 - count($entries) <= self::MAX_FREE_ENTRIES) {
            for ($number = 1; $number < $lastNumber; $number++) {
                $entries[$number] ??= $free;
            }
        }

        return $entries;
    }

    /**
     * Get an encrypted copy of an object.
     */
    private function encryptObject(
        PdfObject $object,
        EncryptionHandler $handler,
        string $key,
        int $number,
        int $generation,
    ): PdfObject {
        if ($object instanceof PdfStream) {
            $dictionary = StandardDecryptor::withoutCryptFilter($object, $this->getParser());
            $dictionary = $this->encryptObject($dictionary, $handler, $key, $number, $generation);
            assert($dictionary instanceof PdfDictionary);

            return PdfStream::fromEncoded(
                $dictionary,
                $handler->encrypt($object->getData(), $key, $number, $generation),
            );
        }

        if ($object instanceof PdfString) {
            return PdfString::hex($handler->encrypt($object->getValue(), $key, $number, $generation));
        }

        if ($object instanceof PdfArray) {
            $items = [];
            foreach ($object->getValue() as $item) {
                $items[] = $this->encryptObject($item, $handler, $key, $number, $generation);
            }

            return new PdfArray($items);
        }

        if ($object instanceof PdfDictionary) {
            $isSignature = StandardDecryptor::isSignature($object);
            $entries = new PdfDictionary();
            foreach ($object->getValue() as $name => $value) {
                $name = (string) $name;
                $entries->set(
                    $name,
                    $isSignature && $name === 'Contents'
                        ? $value
                        : $this->encryptObject($value, $handler, $key, $number, $generation),
                );
            }

            return $entries;
        }

        return $object;
    }

    /**
     * Get the first part of the file identifier, which the keys depend on.
     */
    private function getDocumentId(): string
    {
        if ($this->documentId === '') {
            $id = $this->parser?->getTrailer()?->get('ID');
            if ($id instanceof PdfReference) {
                $id = $this->parser?->resolveReference($id);
            }
            $id = $id instanceof PdfArray ? $id->get(0) : null;
            $this->documentId = $id instanceof PdfString && $id->length() > 0 ? $id->getValue() : random_bytes(16);
        }

        return $this->documentId;
    }

    /**
     * Create the file encryption key and the encryption dictionary.
     *
     * @return array{key: string, dictionary: PdfDictionary}
     */
    private function buildSecurity(): array
    {
        $handler = $this->getHandler();
        $revision = $handler->getR();
        $permissions = $this->permissions->getValue();
        $userPassword = StandardKeyDerivation::encodeNewPassword($this->userPassword, $revision);
        $ownerPassword = $this->ownerPassword === ''
            ? $userPassword
            : StandardKeyDerivation::encodeNewPassword($this->ownerPassword, $revision);

        $dictionary = new PdfDictionary();
        $dictionary->set('Filter', PdfName::create('Standard'));
        $dictionary->set('V', PdfNumber::int($handler->getV()));
        $dictionary->set('R', PdfNumber::int($revision));
        $dictionary->set('Length', PdfNumber::int($handler->getKeyLength()));
        $dictionary->set('P', PdfNumber::int($permissions));

        if ($handler instanceof Aes256Handler) {
            $data = $handler->generateEncryptionData($userPassword, $ownerPassword, $permissions);
            $key = $data['key'];
            foreach (['O', 'U', 'OE', 'UE', 'Perms'] as $name) {
                $dictionary->set($name, PdfString::hex($data[$name]));
            }
        } else {
            $ownerKey = $handler->computeOwnerKey($ownerPassword, $userPassword);
            $key = $handler->computeEncryptionKey($userPassword, $ownerKey, $permissions, $this->getDocumentId());
            $dictionary->set('O', PdfString::hex($ownerKey));
            $dictionary->set('U', PdfString::hex(
                StandardKeyDerivation::computeUserKey($key, $this->getDocumentId(), $revision),
            ));
        }

        if ($handler->getV() >= 4) {
            $filter = PdfDictionary::fromValues([
                'Type' => PdfName::create('CryptFilter'),
                'AuthEvent' => PdfName::create('DocOpen'),
                'CFM' => PdfName::create($handler->getV() === 5 ? 'AESV3' : 'AESV2'),
                'Length' => intdiv($handler->getKeyLength(), 8),
            ]);
            $dictionary->set('CF', PdfDictionary::fromValues(['StdCF' => $filter]));
            $dictionary->set('StmF', PdfName::create('StdCF'));
            $dictionary->set('StrF', PdfName::create('StdCF'));
            $dictionary->set('EncryptMetadata', PdfBoolean::create(true));
        }

        return ['key' => $key, 'dictionary' => $dictionary];
    }

    /**
     * Get encryption dictionary values.
     *
     * For AES-256 the file key is random, so O, U, OE, UE and Perms differ from
     * call to call and from those in the output of encryptToString().
     *
     * @return array{
     *     Filter: string,
     *     V: int,
     *     R: int,
     *     Length: int,
     *     O: string,
     *     U: string,
     *     P: int,
     *     EncryptMetadata: bool,
     *     CF?: array<string, array<string, int|string>>,
     *     StmF?: string,
     *     StrF?: string,
     *     OE?: string,
     *     UE?: string,
     *     Perms?: string
     * }
     */
    public function getEncryptionDictionary(): array
    {
        $dictionary = $this->buildSecurity()['dictionary'];
        $getString = static function (string $name) use ($dictionary): string {
            $value = $dictionary->get($name);
            return $value instanceof PdfString ? $value->getValue() : '';
        };
        $handler = $this->getHandler();

        $result = [
            'Filter' => 'Standard',
            'V' => $handler->getV(),
            'R' => $handler->getR(),
            'Length' => $handler->getKeyLength(),
            'O' => $getString('O'),
            'U' => $getString('U'),
            'P' => $this->permissions->getValue(),
            'EncryptMetadata' => true,
        ];

        if ($handler->getV() >= 4) {
            $result['CF'] = [
                'StdCF' => [
                    'AuthEvent' => 'DocOpen',
                    'CFM' => $handler->getV() === 5 ? 'AESV3' : 'AESV2',
                    'Length' => intdiv($handler->getKeyLength(), 8),
                ],
            ];
            $result['StmF'] = 'StdCF';
            $result['StrF'] = 'StdCF';
        }

        if ($handler->getV() === 5) {
            $result['OE'] = $getString('OE');
            $result['UE'] = $getString('UE');
            $result['Perms'] = $getString('Perms');
        }

        return $result;
    }

    /**
     * Encrypt and save to file.
     */
    public function save(string $outputPath): bool
    {
        $content = $this->encryptToString();
        return file_put_contents($outputPath, $content) !== false;
    }

    /**
     * Encrypt and save to file (alias for save).
     */
    public function encryptToFile(string $outputPath): bool
    {
        return $this->save($outputPath);
    }

    /**
     * Get the parser of the loaded document.
     */
    private function getParser(): PdfParser
    {
        return $this->parser
            ?? throw new \RuntimeException('No PDF loaded. Call loadFile() or loadContent() first.');
    }
}
