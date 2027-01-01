<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Algorithm;

use PdfLib\Security\Signature\SignatureException;

/**
 * A family of public key signatures: how to sign and how to verify.
 *
 * Implementations are stateless. Everything that verifies a signature (CMS,
 * certificates, OCSP responses, revocation lists, timestamps) goes through
 * SignatureAlgorithms, so registering a new implementation there is enough to
 * support the algorithm everywhere.
 *
 * All methods take the complete message, never a digest, because some algorithms
 * (ML-DSA, for example) define their own hashing. $digest is the name of the
 * digest used in the CMS structure: "sha256", "sha384" or "sha512". Algorithms
 * with built-in hashing may ignore it.
 */
interface SignatureAlgorithm
{
    /**
     * Get a short name for messages, for example "RSA".
     */
    public function getName(): string;

    /**
     * Check whether a public key belongs to this algorithm.
     *
     * @param string $publicKeyInfo DER-encoded SubjectPublicKeyInfo
     */
    public function supportsPublicKey(string $publicKeyInfo): bool;

    /**
     * Check whether signatures with this object identifier can be verified.
     *
     * @param string $oid Algorithm identifier of the signature in dotted notation
     */
    public function supportsSignature(string $oid): bool;

    /**
     * Get the CMS digest to use when the caller did not choose one.
     *
     * @param string $publicKeyInfo DER-encoded SubjectPublicKeyInfo
     */
    public function getDefaultDigest(string $publicKeyInfo): string;

    /**
     * Load a private key.
     *
     * The result is opaque to the caller and only handed back to sign().
     *
     * @throws SignatureException if the key or password is wrong, or the key does
     *                            not belong to the public key
     */
    public function loadPrivateKey(
        string $privateKey,
        #[\SensitiveParameter]
        string $password,
        string $publicKeyInfo,
    ): object;

    /**
     * Get the DER-encoded AlgorithmIdentifier for a signature made by sign().
     */
    public function getAlgorithmIdentifier(string $digest): string;

    /**
     * Sign a message.
     *
     * @param object $privateKey Result of loadPrivateKey()
     *
     * @return string Signature value as it is stored in CMS
     *
     * @throws SignatureException on failure
     */
    public function sign(string $message, string $digest, object $privateKey): string;

    /**
     * Verify a signature.
     *
     * @param string $algorithmIdentifier DER-encoded AlgorithmIdentifier that came with the signature
     * @param string $publicKeyInfo DER-encoded SubjectPublicKeyInfo
     * @param string|null $digest Digest named next to the signature (CMS), null where there is none
     *
     * @return bool False if the signature does not match
     *
     * @throws SignatureException if the parameters, key or digest are not acceptable
     */
    public function verify(
        string $message,
        string $signature,
        string $algorithmIdentifier,
        string $publicKeyInfo,
        ?string $digest = null,
    ): bool;
}
