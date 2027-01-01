<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Algorithm;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\SignatureException;

/**
 * The signature algorithms the library can use.
 */
final class SignatureAlgorithms
{
    /** @var list<SignatureAlgorithm> */
    private static array $algorithms = [];

    /**
     * Add an algorithm. It takes precedence over the ones added before.
     */
    public static function register(SignatureAlgorithm $algorithm): void
    {
        self::$algorithms = [$algorithm, ...self::all()];
    }

    /**
     * Remove an algorithm added with register().
     */
    public static function unregister(SignatureAlgorithm $algorithm): void
    {
        self::$algorithms = array_values(array_filter(
            self::all(),
            static fn(SignatureAlgorithm $item): bool => $item !== $algorithm,
        ));
    }

    /**
     * Get the algorithm for a public key.
     *
     * @param string $publicKeyInfo DER-encoded SubjectPublicKeyInfo
     *
     * @throws SignatureException if the key type is not supported
     */
    public static function forPublicKey(string $publicKeyInfo): SignatureAlgorithm
    {
        foreach (self::all() as $algorithm) {
            if ($algorithm->supportsPublicKey($publicKeyInfo)) {
                return $algorithm;
            }
        }

        throw new SignatureException('Unsupported public key type: ' . self::getOid($publicKeyInfo));
    }

    /**
     * Verify a signature made with any supported algorithm.
     *
     * @see SignatureAlgorithm::verify()
     */
    public static function verify(
        string $message,
        string $signature,
        string $algorithmIdentifier,
        string $publicKeyInfo,
        ?string $digest = null,
    ): bool {
        $oid = Asn1Node::parse($algorithmIdentifier)->getSequence()[0]->toOid();
        foreach (self::all() as $algorithm) {
            if ($algorithm->supportsSignature($oid)) {
                return $algorithm->supportsPublicKey($publicKeyInfo)
                    && $algorithm->verify($message, $signature, $algorithmIdentifier, $publicKeyInfo, $digest);
            }
        }

        throw new SignatureException("Unsupported signature algorithm: $oid");
    }

    /**
     * @return list<SignatureAlgorithm>
     */
    private static function all(): array
    {
        if (self::$algorithms === []) {
            self::$algorithms = [new RsaAlgorithm(), new EcdsaAlgorithm()];
        }

        return self::$algorithms;
    }

    private static function getOid(string $publicKeyInfo): string
    {
        return Asn1Node::parse($publicKeyInfo)->getSequence(2)[0]->getSequence()[0]->toOid();
    }
}
