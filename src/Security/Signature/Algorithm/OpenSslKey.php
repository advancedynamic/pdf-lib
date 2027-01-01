<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Algorithm;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\SignatureException;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;

/**
 * Key handling shared by the algorithms that use the openssl extension.
 *
 * @internal
 */
final class OpenSslKey
{
    /**
     * Load a private key and check that it belongs to a public key.
     */
    public static function loadPrivate(
        string $privateKey,
        #[\SensitiveParameter]
        string $password,
        string $publicKeyInfo,
    ): \OpenSSLAsymmetricKey {
        // The extension would take this for a path and read the file.
        $key = str_starts_with(strtolower(ltrim($privateKey)), 'file:')
            ? false
            : openssl_pkey_get_private($privateKey, $password);

        if ($key === false) {
            self::getError();
            $key = self::convert($privateKey, $password);
        }

        $details = openssl_pkey_get_details($key);
        $public = is_array($details) && is_string($details['key'] ?? null) ? self::pemToDer($details['key']) : '';
        if ($public === '' || !self::isSameKey($public, $publicKeyInfo)) {
            throw new SignatureException('The private key does not belong to the certificate');
        }

        return $key;
    }

    /**
     * Sign with the openssl extension.
     */
    public static function sign(string $message, string $digest, object $privateKey): string
    {
        if (!$privateKey instanceof \OpenSSLAsymmetricKey) {
            throw new \InvalidArgumentException('The private key was not loaded by this algorithm');
        }

        $signature = '';
        if (!openssl_sign($message, $signature, $privateKey, $digest) || !is_string($signature)) {
            throw new SignatureException('Could not sign: ' . self::getError());
        }

        return $signature;
    }

    /**
     * Verify with the openssl extension: PKCS#1 v1.5 for RSA, DER values for ECDSA.
     */
    public static function verify(string $message, string $signature, string $digest, string $publicKeyInfo): bool
    {
        $key = openssl_pkey_get_public(self::derToPem($publicKeyInfo));
        if ($key === false) {
            throw new SignatureException('Invalid public key: ' . self::getError());
        }

        $result = openssl_verify($message, $signature, $key, $digest);
        self::getError();

        return $result === 1;
    }

    public static function derToPem(string $publicKeyInfo): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($publicKeyInfo), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Get the last error and empty the queue, which is shared by the process.
     */
    public static function getError(): string
    {
        $last = 'unknown error';
        while (($error = openssl_error_string()) !== false) {
            $last = $error;
        }

        return $last;
    }

    /**
     * Read formats that the extension does not know, such as plain DER.
     */
    private static function convert(
        string $privateKey,
        #[\SensitiveParameter]
        string $password,
    ): \OpenSSLAsymmetricKey {
        try {
            $loaded = $password === ''
                ? PublicKeyLoader::load($privateKey)
                : PublicKeyLoader::load($privateKey, $password);
            $pem = $loaded instanceof PrivateKey ? $loaded->toString('PKCS8', ['password' => false]) : null;
        } catch (\Throwable $e) {
            throw new SignatureException('Invalid private key or password', 0, $e);
        }

        $key = is_string($pem) ? openssl_pkey_get_private($pem) : false;
        if ($key === false) {
            self::getError();
            throw new SignatureException('Invalid private key or password');
        }

        return $key;
    }

    private static function pemToDer(string $pem): string
    {
        return (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
    }

    /**
     * Compare the key bits. Algorithm parameters may be written in different ways.
     */
    private static function isSameKey(string $first, string $second): bool
    {
        $read = static fn(string $der): string
            => Asn1Node::parse($der)->getSequence(2)[1]->toBitString();

        return hash_equals($read($first), $read($second));
    }
}
