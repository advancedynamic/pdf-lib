<?php

declare(strict_types=1);

namespace PdfLib\Security\Encryption;

/**
 * AES-128 encryption handler for PDF.
 *
 * Uses AES-128-CBC with PKCS#7 padding.
 * Requires PDF 1.5+ (V=4, R=4).
 */
final class Aes128Handler implements EncryptionHandler
{
    public function getAlgorithm(): string
    {
        return 'AES-128';
    }

    public function getKeyLength(): int
    {
        return 128;
    }

    public function getV(): int
    {
        return 4;
    }

    public function getR(): int
    {
        return 4;
    }

    public function encrypt(string $data, string $key, int $objectNumber, int $generationNumber): string
    {
        $objectKey = StandardKeyDerivation::computeObjectKey($key, $objectNumber, $generationNumber, true);

        // Generate random IV
        $iv = random_bytes(16);

        // Encrypt with AES-128-CBC
        $encrypted = openssl_encrypt(
            $data,
            'AES-128-CBC',
            $objectKey,
            OPENSSL_RAW_DATA,
            $iv,
        );

        if ($encrypted === false) {
            throw new \RuntimeException('AES-128 encryption failed');
        }

        // Prepend IV to encrypted data
        return $iv . $encrypted;
    }

    public function decrypt(string $data, string $key, int $objectNumber, int $generationNumber): string
    {
        if (strlen($data) < 16) {
            throw new \InvalidArgumentException('Encrypted data too short');
        }

        $objectKey = StandardKeyDerivation::computeObjectKey($key, $objectNumber, $generationNumber, true);

        // Extract IV
        $iv = substr($data, 0, 16);
        $encryptedData = substr($data, 16);

        // Decrypt with AES-128-CBC
        $decrypted = openssl_decrypt(
            $encryptedData,
            'AES-128-CBC',
            $objectKey,
            OPENSSL_RAW_DATA,
            $iv,
        );

        if ($decrypted === false) {
            throw new \RuntimeException('AES-128 decryption failed');
        }

        return $decrypted;
    }

    public function computeEncryptionKey(
        string $password,
        string $ownerKey,
        int $permissions,
        string $documentId,
        bool $encryptMetadata = true,
    ): string {
        return StandardKeyDerivation::computeFileKey(
            $password,
            $ownerKey,
            $permissions,
            $documentId,
            4,
            16,
            $encryptMetadata,
        );
    }

    public function computeOwnerKey(string $ownerPassword, string $userPassword): string
    {
        return StandardKeyDerivation::computeOwnerKey($ownerPassword, $userPassword, 4, 16);
    }

    /**
     * @param string $documentId First element of /ID
     */
    public function computeUserKey(string $encryptionKey, string $documentId = ''): string
    {
        return StandardKeyDerivation::computeUserKey($encryptionKey, $documentId, 4);
    }
}
