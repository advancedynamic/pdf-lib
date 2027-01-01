<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Algorithm;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\SignatureException;

/**
 * ECDSA signatures with the NIST curves P-256, P-384 and P-521.
 */
final class EcdsaAlgorithm implements SignatureAlgorithm
{
    private const EC_PUBLIC_KEY = '1.2.840.10045.2.1';

    /**
     * Curves and the digest of matching strength.
     */
    private const CURVES = [
        '1.2.840.10045.3.1.7' => 'sha256',
        '1.3.132.0.34' => 'sha384',
        '1.3.132.0.35' => 'sha512',
    ];

    private const SIGNATURE_OIDS = [
        'sha256' => '1.2.840.10045.4.3.2',
        'sha384' => '1.2.840.10045.4.3.3',
        'sha512' => '1.2.840.10045.4.3.4',
    ];

    public function getName(): string
    {
        return 'ECDSA';
    }

    public function supportsPublicKey(string $publicKeyInfo): bool
    {
        return $this->getCurve($publicKeyInfo) !== null;
    }

    public function supportsSignature(string $oid): bool
    {
        return in_array($oid, self::SIGNATURE_OIDS, true);
    }

    public function getDefaultDigest(string $publicKeyInfo): string
    {
        return self::CURVES[$this->getCurve($publicKeyInfo) ?? '']
            ?? throw new SignatureException('Unsupported elliptic curve');
    }

    public function loadPrivateKey(
        string $privateKey,
        #[\SensitiveParameter]
        string $password,
        string $publicKeyInfo,
    ): object {
        return OpenSslKey::loadPrivate($privateKey, $password, $publicKeyInfo);
    }

    public function getAlgorithmIdentifier(string $digest): string
    {
        // RFC 5758: the parameters are absent, not NULL.
        return Der::sequence(Der::oid(
            self::SIGNATURE_OIDS[$digest]
                ?? throw new SignatureException("ECDSA signatures with $digest are not supported"),
        ));
    }

    public function sign(string $message, string $digest, object $privateKey): string
    {
        return OpenSslKey::sign($message, $digest, $privateKey);
    }

    public function verify(
        string $message,
        string $signature,
        string $algorithmIdentifier,
        string $publicKeyInfo,
        ?string $digest = null,
    ): bool {
        $oid = Asn1Node::parse($algorithmIdentifier)->getSequence()[0]->toOid();
        $named = array_search($oid, self::SIGNATURE_OIDS, true);
        if ($named === false) {
            throw new SignatureException("Unsupported ECDSA signature algorithm: $oid");
        }
        if ($digest !== null && $digest !== $named) {
            throw new SignatureException('The signature and the message use different digest algorithms');
        }

        return OpenSslKey::verify($message, $signature, $named, $publicKeyInfo);
    }

    /**
     * Get the object identifier of a supported named curve.
     */
    private function getCurve(string $publicKeyInfo): ?string
    {
        $algorithm = Asn1Node::parse($publicKeyInfo)->getSequence(2)[0]->getSequence();
        if ($algorithm[0]->toOid() !== self::EC_PUBLIC_KEY || ($algorithm[1] ?? null)?->getTag() !== Der::OID) {
            return null;
        }

        $curve = $algorithm[1]->toOid();

        return isset(self::CURVES[$curve]) ? $curve : null;
    }
}
