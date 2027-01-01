<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Algorithm;

/**
 * Uses phpseclib 3 or 4, whichever is installed. They differ only in their namespace.
 *
 * @internal
 */
final class PhpSecLib
{
    /** Value of RSA::SIGNATURE_PSS */
    private const SIGNATURE_PSS = 16;

    /**
     * Read a private key in any format and write it as PKCS#8 without encryption.
     *
     * @return string|null Null if it is not a private key
     *
     * @throws \Throwable If the key cannot be read
     */
    public static function convertPrivateKey(
        string $privateKey,
        #[\SensitiveParameter]
        string $password,
    ): ?string {
        $key = self::load('load', $password === '' ? [$privateKey] : [$privateKey, $password]);
        if (!is_a($key, self::getNamespace() . '\Crypt\Common\PrivateKey')) {
            return null;
        }
        $pem = self::call($key, 'toString', 'PKCS8', ['password' => false]);

        return is_string($pem) ? $pem : null;
    }

    /**
     * Verify an RSASSA-PSS signature.
     *
     * @throws \Throwable If the key cannot be read
     */
    public static function verifyPss(
        string $message,
        string $signature,
        string $publicKey,
        string $hash,
        string $maskHash,
        int $saltLength,
    ): bool {
        $key = self::load('loadPublicKey', [$publicKey]);
        if (!is_a($key, self::getNamespace() . '\Crypt\RSA\PublicKey')) {
            return false;
        }
        $key = self::call($key, 'withPadding', self::SIGNATURE_PSS);
        $key = self::call($key, 'withHash', $hash);
        $key = self::call($key, 'withMGFHash', $maskHash);
        $key = self::call($key, 'withSaltLength', $saltLength);

        return self::call($key, 'verify', $message, $signature) === true;
    }

    /**
     * @param list<string> $arguments
     */
    private static function load(string $method, #[\SensitiveParameter] array $arguments): object
    {
        $function = [self::getNamespace() . '\Crypt\PublicKeyLoader', $method];
        $key = is_callable($function) ? $function(...$arguments) : null;

        return is_object($key) ? $key : throw new \LogicException('phpseclib is not installed');
    }

    private static function call(mixed $object, string $method, mixed ...$arguments): mixed
    {
        $function = [$object, $method];

        return is_callable($function)
            ? $function(...$arguments)
            : throw new \LogicException("This version of phpseclib has no method $method()");
    }

    private static function getNamespace(): string
    {
        return class_exists('phpseclib4\Crypt\PublicKeyLoader') ? 'phpseclib4' : 'phpseclib3';
    }
}
