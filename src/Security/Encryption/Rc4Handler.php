<?php

declare(strict_types=1);

namespace PdfLib\Security\Encryption;

/**
 * RC4 encryption handler for PDF.
 *
 * Supports keys from 40 bits (V 1, R 2) to 128 bits (V 2, R 3).
 */
final class Rc4Handler implements EncryptionHandler
{
    private int $keyLength;
    private int $v;
    private int $r;

    /**
     * @param int $keyLength Key length in bits, a multiple of 8 from 40 to 128
     */
    public function __construct(int $keyLength = 128)
    {
        if ($keyLength < 40 || $keyLength > 128 || $keyLength % 8 !== 0) {
            throw new \InvalidArgumentException('RC4 key length must be a multiple of 8 from 40 to 128 bits');
        }

        $this->keyLength = $keyLength;

        if ($keyLength === 40) {
            $this->v = 1;
            $this->r = 2;
        } else {
            $this->v = 2;
            $this->r = 3;
        }
    }

    /**
     * Create 40-bit RC4 handler.
     */
    public static function rc4_40(): self
    {
        return new self(40);
    }

    /**
     * Create 128-bit RC4 handler.
     */
    public static function rc4_128(): self
    {
        return new self(128);
    }

    public function getAlgorithm(): string
    {
        return 'RC4';
    }

    public function getKeyLength(): int
    {
        return $this->keyLength;
    }

    public function getV(): int
    {
        return $this->v;
    }

    public function getR(): int
    {
        return $this->r;
    }

    public function encrypt(string $data, string $key, int $objectNumber, int $generationNumber): string
    {
        return StandardKeyDerivation::rc4(
            $data,
            StandardKeyDerivation::computeObjectKey($key, $objectNumber, $generationNumber, false),
        );
    }

    public function decrypt(string $data, string $key, int $objectNumber, int $generationNumber): string
    {
        // RC4 is symmetric - encryption and decryption are the same
        return $this->encrypt($data, $key, $objectNumber, $generationNumber);
    }

    public function computeEncryptionKey(
        string $password,
        string $ownerKey,
        int $permissions,
        string $documentId,
    ): string {
        return StandardKeyDerivation::computeFileKey(
            $password,
            $ownerKey,
            $permissions,
            $documentId,
            $this->r,
            intdiv($this->keyLength, 8),
        );
    }

    public function computeOwnerKey(string $ownerPassword, string $userPassword): string
    {
        return StandardKeyDerivation::computeOwnerKey(
            $ownerPassword,
            $userPassword,
            $this->r,
            intdiv($this->keyLength, 8),
        );
    }

    /**
     * @param string $documentId First element of /ID; significant for revision 3
     */
    public function computeUserKey(string $encryptionKey, string $documentId = ''): string
    {
        return StandardKeyDerivation::computeUserKey($encryptionKey, $documentId, $this->r);
    }
}
