<?php

declare(strict_types=1);

namespace PdfLib\Security\Encryption;

use PdfLib\Exception\ParseException;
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

/**
 * Decrypts documents that use the standard security handler.
 *
 * Supports RC4 with 40 to 128 bits (V 1, 2 and 4), AES-128 (V 4) and AES-256
 * (V 5, revisions 5 and 6), each with the user or the owner password. Crypt
 * filters are honoured, so strings and streams may use different methods.
 *
 * PdfParser creates and uses it; there is usually no need to do so directly.
 */
final class StandardDecryptor
{
    private const METHOD_NONE = 'None';
    private const METHOD_RC4 = 'V2';
    private const METHOD_AES_128 = 'AESV2';
    private const METHOD_AES_256 = 'AESV3';

    /**
     * Maximum nesting of arrays and dictionaries, the same as in the parser.
     */
    private const MAX_DEPTH = 500;

    private int $version;

    private int $revision;

    /**
     * File encryption key length in bytes.
     */
    private int $keyBytes;

    private string $ownerKey;

    private string $userKey;

    private int $permissions;

    private bool $encryptMetadata;

    private string $fileKey;

    private bool $isOwner = false;

    private string $stringMethod;

    private string $streamMethod;

    private string $embeddedFileMethod;

    /**
     * @param PdfDictionary $encrypt The encryption dictionary
     * @param string $documentId First element of /ID in the trailer, as raw bytes
     * @param string|null $password User or owner password. Without one the empty user
     *                              password is tried.
     * @param (\Closure(PdfReference): ?PdfObject)|null $resolver Resolves references
     *
     * @throws InvalidPasswordException if the password does not open the document
     * @throws ParseException if the encryption is unsupported or its dictionary damaged
     */
    public function __construct(
        private readonly PdfDictionary $encrypt,
        private readonly string $documentId,
        #[\SensitiveParameter]
        ?string $password = null,
        private readonly ?\Closure $resolver = null,
    ) {
        $filter = $this->getEntry($encrypt, 'Filter');
        if (!$filter instanceof PdfName || $filter->getValue() !== 'Standard') {
            throw ParseException::unsupportedFeature(
                'security handler ' . ($filter instanceof PdfName ? $filter->getValue() : '(none)'),
            );
        }

        $this->version = $this->getInt($encrypt, 'V', 0);
        $this->revision = $this->getInt($encrypt, 'R', 0);
        $this->permissions = $this->getInt($encrypt, 'P', 0);
        $flag = $this->getEntry($encrypt, 'EncryptMetadata');
        $this->encryptMetadata = $this->version < 4 || !$flag instanceof PdfBoolean || $flag->getValue();

        $this->assertSupported();
        $this->keyBytes = $this->findKeyLength();

        // From revision 5 on the values have 48 bytes; some files pad them.
        $length = $this->revision >= 5 ? 48 : 32;
        $this->ownerKey = $this->getString('O', $length);
        $this->userKey = $this->getString('U', $length);

        $this->streamMethod = $this->findDefaultMethod('StmF');
        $this->stringMethod = $this->findDefaultMethod('StrF');
        $this->embeddedFileMethod = $this->version >= 4 && $encrypt->has('EFF')
            ? $this->findDefaultMethod('EFF')
            : $this->streamMethod;

        $this->fileKey = $this->authenticate($password ?? '')
            ?? throw ($password === null
                ? InvalidPasswordException::passwordRequired()
                : InvalidPasswordException::wrongPassword());
    }

    /**
     * Check whether the password was the owner password.
     *
     * Also true if both passwords are the same.
     */
    public function isOwnerAuthenticated(): bool
    {
        return $this->isOwner;
    }

    /**
     * Get the permissions granted to users without the owner password.
     */
    public function getPermissions(): Permissions
    {
        // Producers write the value as signed or as unsigned number.
        return (new Permissions())->setValue($this->permissions & 0xFFFFFFFF);
    }

    /**
     * Get a decrypted copy of an object read from the body of the file.
     *
     * Must not be used for the encryption dictionary, for the trailer and for
     * objects out of object streams, which are not encrypted individually.
     *
     * @param int $objectNumber Number of the indirect object that contains $object
     */
    public function decryptObject(PdfObject $object, int $objectNumber, int $generationNumber): PdfObject
    {
        if ($object instanceof PdfStream) {
            return $this->decryptStream($object, $objectNumber, $generationNumber);
        }

        return $this->decryptStrings($object, $objectNumber, $generationNumber, 0);
    }

    private function decryptStream(PdfStream $stream, int $objectNumber, int $generationNumber): PdfStream
    {
        // Cross-reference streams have to be readable without the key.
        if ($stream->getDictionary()->getType() === 'XRef') {
            return $stream;
        }

        $method = $this->findStreamMethod($stream->getDictionary());
        $dictionary = $this->decryptStrings($stream->getDictionary(), $objectNumber, $generationNumber, 0);
        assert($dictionary instanceof PdfDictionary);

        return PdfStream::fromEncoded(
            $dictionary,
            $this->decryptData($stream->getData(), $method, $objectNumber, $generationNumber),
        );
    }

    /**
     * Replace all strings in an object.
     */
    private function decryptStrings(PdfObject $object, int $objectNumber, int $generationNumber, int $depth): PdfObject
    {
        if ($depth > self::MAX_DEPTH) {
            throw new ParseException('Objects nested deeper than ' . self::MAX_DEPTH . ' levels');
        }

        if ($object instanceof PdfString) {
            $value = $this->decryptData($object->getValue(), $this->stringMethod, $objectNumber, $generationNumber);

            return $object->getFormat() === PdfString::FORMAT_HEX
                ? PdfString::hex($value)
                : PdfString::literal($value);
        }

        if ($object instanceof PdfArray) {
            $items = [];
            foreach ($object->getValue() as $item) {
                $items[] = $this->decryptStrings($item, $objectNumber, $generationNumber, $depth + 1);
            }

            return new PdfArray($items);
        }

        if ($object instanceof PdfDictionary) {
            $isSignature = self::isSignature($object);
            $result = new PdfDictionary();
            foreach ($object->getValue() as $key => $value) {
                $key = (string) $key;
                $result->set(
                    $key,
                    $isSignature && $key === 'Contents'
                        ? $value
                        : $this->decryptStrings($value, $objectNumber, $generationNumber, $depth + 1),
                );
            }

            return $result;
        }

        return $object;
    }

    /**
     * Check for a signature dictionary, whose /Contents is never encrypted.
     *
     * @internal
     */
    public static function isSignature(PdfDictionary $dictionary): bool
    {
        return $dictionary->has('Contents')
            && $dictionary->has('ByteRange')
            && in_array($dictionary->getType(), [null, 'Sig', 'DocTimeStamp'], true);
    }

    /**
     * Get the dictionary of a stream without a Crypt filter.
     *
     * Such a filter refers to the encryption dictionary of the document it is in, so
     * it cannot be used in another one.
     *
     * @internal
     */
    public static function withoutCryptFilter(PdfStream $stream, PdfParser $parser): PdfDictionary
    {
        $resolve = static fn(?PdfObject $object): ?PdfObject => $object instanceof PdfReference
            ? $parser->resolveReference($object)
            : $object;

        $dictionary = $stream->getDictionary();
        $filter = $resolve($dictionary->get('Filter'));
        $filters = $filter instanceof PdfArray ? $filter->getValue() : array_filter([$filter]);
        $first = $resolve($filters[0] ?? null);
        if (!$first instanceof PdfName || $first->getValue() !== 'Crypt') {
            return $dictionary;
        }

        $dictionary = (clone $dictionary)->remove('Filter')->remove('DecodeParms');
        if (count($filters) > 1) {
            $dictionary->set('Filter', new PdfArray(array_slice($filters, 1)));
            $params = $resolve($stream->get('DecodeParms'));
            if ($params instanceof PdfArray && count($params) > 1) {
                $dictionary->set('DecodeParms', new PdfArray(array_slice($params->getValue(), 1)));
            }
        }

        return $dictionary;
    }

    private function decryptData(string $data, string $method, int $objectNumber, int $generationNumber): string
    {
        return match ($method) {
            self::METHOD_NONE => $data,
            self::METHOD_RC4 => StandardKeyDerivation::rc4(
                $data,
                StandardKeyDerivation::computeObjectKey($this->fileKey, $objectNumber, $generationNumber, false),
            ),
            self::METHOD_AES_128 => $this->decryptAes(
                $data,
                StandardKeyDerivation::computeObjectKey($this->fileKey, $objectNumber, $generationNumber, true),
            ),
            default => $this->decryptAes($data, $this->fileKey),
        };
    }

    /**
     * Decrypt AES-CBC data that starts with the initialization vector.
     *
     * Incomplete blocks and wrong padding are tolerated, as in other readers:
     * the data has no integrity protection that could be relied on anyway.
     */
    private function decryptAes(string $data, string $key): string
    {
        $length = strlen($data) - strlen($data) % 16;
        if ($length < 32) {
            return '';
        }

        $decrypted = openssl_decrypt(
            substr($data, 16, $length - 16),
            strlen($key) === 32 ? 'AES-256-CBC' : 'AES-128-CBC',
            $key,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            substr($data, 0, 16),
        );
        if ($decrypted === false) {
            throw new ParseException('AES decryption failed');
        }

        $padding = ord($decrypted[strlen($decrypted) - 1]);

        return $padding >= 1 && $padding <= 16 ? substr($decrypted, 0, -$padding) : $decrypted;
    }

    /**
     * Find out how a stream is encrypted.
     */
    private function findStreamMethod(PdfDictionary $dictionary): string
    {
        if ($this->version < 4) {
            return $this->streamMethod;
        }

        // A Crypt filter overrides the default of the document.
        $filter = $this->getEntry($dictionary, 'Filter');
        $params = $this->getEntry($dictionary, 'DecodeParms');
        if ($filter instanceof PdfArray) {
            $filter = $this->resolve($filter->get(0));
            $params = $params instanceof PdfArray ? $this->resolve($params->get(0)) : $params;
        }
        if ($filter instanceof PdfName && $filter->getValue() === 'Crypt') {
            $name = $params instanceof PdfDictionary ? $this->getEntry($params, 'Name') : null;
            return $this->findMethod($name instanceof PdfName ? $name->getValue() : 'Identity');
        }

        $type = $dictionary->getType();
        if ($type === 'Metadata' && !$this->encryptMetadata) {
            return self::METHOD_NONE;
        }

        return $type === 'EmbeddedFile' ? $this->embeddedFileMethod : $this->streamMethod;
    }

    /**
     * Get the method for one of the entries StmF, StrF and EFF.
     */
    private function findDefaultMethod(string $entry): string
    {
        if ($this->version < 4) {
            return self::METHOD_RC4;
        }

        $name = $this->getEntry($this->encrypt, $entry);

        return $this->findMethod($name instanceof PdfName ? $name->getValue() : 'Identity');
    }

    /**
     * Get the method of a crypt filter.
     */
    private function findMethod(string $filterName): string
    {
        if ($filterName === 'Identity') {
            return self::METHOD_NONE;
        }

        $filters = $this->getEntry($this->encrypt, 'CF');
        $filter = $filters instanceof PdfDictionary ? $this->getEntry($filters, $filterName) : null;
        if (!$filter instanceof PdfDictionary) {
            throw new ParseException("Crypt filter $filterName is not defined");
        }

        $method = $this->getEntry($filter, 'CFM');
        $method = $method instanceof PdfName ? $method->getValue() : self::METHOD_NONE;

        $allowed = $this->version === 5
            ? [self::METHOD_NONE, self::METHOD_AES_256]
            : [self::METHOD_NONE, self::METHOD_RC4, self::METHOD_AES_128];
        if (!in_array($method, $allowed, true)) {
            throw ParseException::unsupportedFeature("crypt filter method $method with V {$this->version}");
        }

        return $method;
    }

    private function assertSupported(): void
    {
        $isSupported = match ($this->version) {
            1, 2 => $this->revision === 2 || $this->revision === 3,
            4 => $this->revision === 4,
            5 => $this->revision === 5 || $this->revision === 6,
            default => false,
        };

        if (!$isSupported) {
            throw ParseException::unsupportedFeature(
                "encryption with V {$this->version} and R {$this->revision}",
            );
        }
    }

    /**
     * Get the length of the file encryption key in bytes.
     */
    private function findKeyLength(): int
    {
        if ($this->version !== 2) {
            // The length follows from V. /Length is often missing or wrong here.
            return match ($this->version) {
                1 => 5,
                4 => 16,
                default => 32,
            };
        }

        $bits = $this->getInt($this->encrypt, 'Length', 40);
        if ($bits >= 5 && $bits <= 16) {
            $bits *= 8; // Some producers give the length in bytes.
        }
        if ($bits < 40 || $bits > 128 || $bits % 8 !== 0) {
            throw new ParseException("Invalid encryption key length $bits");
        }

        return intdiv($bits, 8);
    }

    /**
     * Check a password and compute the file encryption key.
     *
     * @return string|null Null if the password is wrong
     */
    private function authenticate(string $password): ?string
    {
        foreach (StandardKeyDerivation::encodePassword($password, $this->revision) as $candidate) {
            $key = $this->revision >= 5
                ? $this->authenticateAes256($candidate)
                : $this->authenticateOwnerKey($candidate) ?? $this->authenticateUserKey($candidate);
            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Check a user password up to revision 4 (algorithm 6).
     */
    private function authenticateUserKey(string $password): ?string
    {
        $key = StandardKeyDerivation::computeFileKey(
            $password,
            $this->ownerKey,
            $this->permissions,
            $this->documentId,
            $this->revision,
            $this->keyBytes,
            $this->encryptMetadata,
        );

        $significant = $this->revision === 2 ? 32 : 16;
        $expected = substr(StandardKeyDerivation::computeUserKey($key, $this->documentId, $this->revision), 0, $significant);

        return hash_equals($expected, substr($this->userKey, 0, $significant)) ? $key : null;
    }

    /**
     * Check an owner password up to revision 4 (algorithm 7).
     */
    private function authenticateOwnerKey(string $password): ?string
    {
        $key = $this->authenticateUserKey(StandardKeyDerivation::recoverUserPassword(
            $password,
            $this->ownerKey,
            $this->revision,
            $this->keyBytes,
        ));
        $this->isOwner = $key !== null;

        return $key;
    }

    /**
     * Check a password for revisions 5 and 6 (algorithm 2.A).
     */
    private function authenticateAes256(string $password): ?string
    {
        $attempts = [
            ['stored' => $this->ownerKey, 'extra' => $this->userKey, 'key' => 'OE', 'owner' => true],
            ['stored' => $this->userKey, 'extra' => '', 'key' => 'UE', 'owner' => false],
        ];

        foreach ($attempts as $attempt) {
            $stored = $attempt['stored'];
            $hash = StandardKeyDerivation::computeHash($password, substr($stored, 32, 8), $attempt['extra'], $this->revision);
            if (!hash_equals($hash, substr($stored, 0, 32))) {
                continue;
            }

            $key = openssl_decrypt(
                $this->getString($attempt['key'], 32),
                'AES-256-CBC',
                StandardKeyDerivation::computeHash($password, substr($stored, 40, 8), $attempt['extra'], $this->revision),
                OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
                str_repeat("\x00", 16),
            );
            if ($key === false) {
                throw new ParseException('Could not decrypt the file encryption key');
            }
            $this->isOwner = $attempt['owner'];

            return $key;
        }

        return null;
    }

    /**
     * Get a string of the encryption dictionary, cut to the expected length.
     */
    private function getString(string $key, int $length): string
    {
        $value = $this->getEntry($this->encrypt, $key);
        if (!$value instanceof PdfString || $value->length() < $length) {
            throw new ParseException("Invalid /$key value in the encryption dictionary");
        }

        return substr($value->getValue(), 0, $length);
    }

    private function getInt(PdfDictionary $dictionary, string $key, int $default): int
    {
        $value = $this->getEntry($dictionary, $key);

        return $value instanceof PdfNumber ? $value->toInt() : $default;
    }

    private function getEntry(PdfDictionary $dictionary, string $key): ?PdfObject
    {
        return $this->resolve($dictionary->get($key));
    }

    private function resolve(?PdfObject $object): ?PdfObject
    {
        return $object instanceof PdfReference && $this->resolver !== null
            ? ($this->resolver)($object)
            : $object;
    }
}
