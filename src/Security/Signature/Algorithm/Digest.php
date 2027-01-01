<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Algorithm;

use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\SignatureException;

/**
 * Names and object identifiers of digest algorithms.
 *
 * SHA-1 is known because identifiers and timestamps may use it. It is never
 * accepted for a signature.
 *
 * @internal
 */
final class Digest
{
    private const OIDS = [
        'sha1' => '1.3.14.3.2.26',
        'sha256' => '2.16.840.1.101.3.4.2.1',
        'sha384' => '2.16.840.1.101.3.4.2.2',
        'sha512' => '2.16.840.1.101.3.4.2.3',
    ];

    public static function getOid(string $name): string
    {
        return self::OIDS[$name] ?? throw new SignatureException("Unsupported digest algorithm: $name");
    }

    public static function getName(string $oid): string
    {
        $name = array_search($oid, self::OIDS, true);

        return $name === false ? throw new SignatureException("Unsupported digest algorithm: $oid") : $name;
    }

    /**
     * Get the name of a digest that is strong enough for signatures.
     */
    public static function getSecureName(string $oid): string
    {
        $name = self::getName($oid);

        return $name === 'sha1' ? throw new SignatureException('SHA-1 is not accepted for signatures') : $name;
    }

    /**
     * Encode an AlgorithmIdentifier without parameters, as RFC 5754 recommends.
     */
    public static function getAlgorithmIdentifier(string $name): string
    {
        return Der::sequence(Der::oid(self::getOid($name)));
    }
}
