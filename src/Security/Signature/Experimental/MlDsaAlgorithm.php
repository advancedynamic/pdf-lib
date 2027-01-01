<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Experimental;

use PdfLib\Security\Signature\Algorithm\OpenSslKey;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithm;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\SignatureException;

/**
 * EXPERIMENTAL: one parameter set of ML-DSA as used in CMS (RFC 9882).
 *
 * This is pure ML-DSA with an empty context string, not HashML-DSA. The digest of
 * the CMS structure is always SHA-512, the one every implementation has to support.
 *
 * The PDF standard does not define ML-DSA signatures yet, common PDF viewers cannot
 * validate them, and the format may change. See MlDsa for how to enable them.
 *
 * @internal
 */
final class MlDsaAlgorithm implements SignatureAlgorithm
{
    /** Object identifier, size of the public key and size of a signature (FIPS 204, RFC 9881) */
    public const PARAMETER_SETS = [
        MlDsa::ML_DSA_44 => ['oid' => '2.16.840.1.101.3.4.3.17', 'key' => 1312, 'signature' => 2420],
        MlDsa::ML_DSA_65 => ['oid' => '2.16.840.1.101.3.4.3.18', 'key' => 1952, 'signature' => 3309],
        MlDsa::ML_DSA_87 => ['oid' => '2.16.840.1.101.3.4.3.19', 'key' => 2592, 'signature' => 4627],
    ];

    public const DIGEST = 'sha512';

    /** @var array{oid: string, key: int, signature: int} */
    private readonly array $parameters;

    /**
     * @param string $name Name of the parameter set, for example "ML-DSA-65"
     */
    public function __construct(private readonly string $name)
    {
        $this->parameters = self::PARAMETER_SETS[$name]
            ?? throw new \InvalidArgumentException("Unknown ML-DSA parameter set: $name");
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function supportsPublicKey(string $publicKeyInfo): bool
    {
        return self::isIdentifier(
            Asn1Node::parse($publicKeyInfo)->getSequence(2)[0],
            $this->parameters['oid'],
        );
    }

    public function supportsSignature(string $oid): bool
    {
        return $oid === $this->parameters['oid'];
    }

    public function getDefaultDigest(string $publicKeyInfo): string
    {
        return self::DIGEST;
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
        self::checkDigest($digest);

        return Der::sequence(Der::oid($this->parameters['oid']));
    }

    public function sign(string $message, string $digest, object $privateKey): string
    {
        self::checkDigest($digest);
        if (!$privateKey instanceof \OpenSSLAsymmetricKey) {
            throw new \InvalidArgumentException('The private key was not loaded by this algorithm');
        }

        $signature = MlDsaEngine::sign($message, $privateKey);
        if (strlen($signature) !== $this->parameters['signature']) {
            throw new SignatureException("The private key is not an {$this->name} key");
        }

        return $signature;
    }

    public function verify(
        string $message,
        string $signature,
        string $algorithmIdentifier,
        string $publicKeyInfo,
        ?string $digest = null,
    ): bool {
        if ($digest !== null) {
            self::checkDigest($digest);
        }
        if (!self::isIdentifier(Asn1Node::parse($algorithmIdentifier), $this->parameters['oid'])) {
            throw new SignatureException("Invalid algorithm identifier for {$this->name}");
        }

        $key = Asn1Node::parse($publicKeyInfo)->getSequence(2);
        if (!self::isIdentifier($key[0], $this->parameters['oid'])
            || strlen($key[1]->toBitString()) !== $this->parameters['key']) {
            throw new SignatureException("Invalid {$this->name} public key");
        }

        return strlen($signature) === $this->parameters['signature']
            && MlDsaEngine::verify($message, $signature, $publicKeyInfo);
    }

    /**
     * Check an AlgorithmIdentifier. RFC 9881 does not allow parameters.
     */
    private static function isIdentifier(Asn1Node $node, string $oid): bool
    {
        $fields = $node->getSequence();

        return count($fields) === 1 && $fields[0]->toOid() === $oid;
    }

    private static function checkDigest(string $digest): void
    {
        if ($digest !== self::DIGEST) {
            throw new SignatureException("ML-DSA signatures need the digest algorithm sha512, not $digest");
        }
    }
}
