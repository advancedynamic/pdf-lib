<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Experimental;

use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\SignatureException;

/**
 * EXPERIMENTAL: post-quantum signatures with ML-DSA (FIPS 204).
 *
 * The PDF standard (ISO 32000) and PAdES do not define ML-DSA signatures yet.
 * Common PDF viewers cannot validate them, and the format written here may change
 * in any release without a way to migrate. Do not rely on it for documents that
 * have to be verified later.
 *
 * Everything is off until enable() is called, for signing and for verification.
 * The setting applies to the whole process. There are two modes:
 *
 * - Hybrid (recommended): an ordinary RSA or ECDSA signature with an additional
 *   ML-DSA countersignature, see MlDsaCounterSigner. Viewers validate the ordinary
 *   signature as usual and ignore the other one.
 * - Pure: give Signer an ML-DSA certificate and key. The result is a detached CMS
 *   signature as in RFC 9882, which common viewers report as invalid or unknown.
 *
 * While it is enabled, SignatureVerifier fills the "postQuantum" entry of each
 * signature, and ML-DSA is accepted wherever the library verifies signatures,
 * including certificates, timestamps and revocation data.
 *
 * ML-DSA needs a PHP openssl extension whose openssl_cms_sign() can use it.
 * OpenSSL got the algorithm in version 3.5, but that alone is not enough:
 * OpenSSL 3.6.0 cannot do it through PHP, OpenSSL 4.0 can. isSupported() tries it.
 *
 * Certificates can be made with the openssl command line tool, for example:
 *
 *     openssl req -x509 -newkey ML-DSA-65 -noenc -keyout key.pem -out cert.pem \
 *         -subj "/CN=Alice" -addext keyUsage=critical,digitalSignature
 *
 * @experimental
 */
final class MlDsa
{
    public const ML_DSA_44 = 'ML-DSA-44';
    public const ML_DSA_65 = 'ML-DSA-65';
    public const ML_DSA_87 = 'ML-DSA-87';

    /** @var list<MlDsaAlgorithm> */
    private static array $algorithms = [];

    /**
     * Turn the experimental support on for this process.
     *
     * @throws SignatureException if PHP's OpenSSL cannot do it
     */
    public static function enable(): void
    {
        if (self::$algorithms !== []) {
            return;
        }

        $problem = self::getUnsupportedReason();
        if ($problem !== null) {
            throw new SignatureException($problem);
        }
        foreach (MlDsaAlgorithm::PARAMETER_SETS as $name => $_) {
            $algorithm = new MlDsaAlgorithm($name);
            SignatureAlgorithms::register($algorithm);
            self::$algorithms[] = $algorithm;
        }
    }

    /**
     * Turn the experimental support off again.
     */
    public static function disable(): void
    {
        foreach (self::$algorithms as $algorithm) {
            SignatureAlgorithms::unregister($algorithm);
        }
        self::$algorithms = [];
    }

    public static function isEnabled(): bool
    {
        return self::$algorithms !== [];
    }

    /**
     * Check if PHP's OpenSSL can sign and verify with ML-DSA.
     */
    public static function isSupported(): bool
    {
        return self::getUnsupportedReason() === null;
    }

    /**
     * Get the reason why ML-DSA cannot be used.
     *
     * @return string|null Null if it is supported
     */
    public static function getUnsupportedReason(): ?string
    {
        return MlDsaEngine::findProblem();
    }

    /**
     * Create a private key.
     *
     * @param string $parameterSet One of the ML_DSA constants
     *
     * @return string Unencrypted PKCS#8 key in PEM, in the seed format of RFC 9881
     */
    public static function generatePrivateKey(string $parameterSet = self::ML_DSA_65): string
    {
        $problem = self::getUnsupportedReason();
        if ($problem !== null) {
            throw new SignatureException($problem);
        }

        return MlDsaEngine::generatePrivateKey($parameterSet);
    }

    /**
     * Get the parameter set of a public key.
     *
     * @internal
     *
     * @param string $publicKeyInfo DER-encoded SubjectPublicKeyInfo
     *
     * @return string|null Null if it is not an ML-DSA key
     */
    public static function getParameterSet(string $publicKeyInfo): ?string
    {
        foreach (self::$algorithms as $algorithm) {
            if ($algorithm->supportsPublicKey($publicKeyInfo)) {
                return $algorithm->getName();
            }
        }

        return null;
    }

    /**
     * @internal
     */
    public static function assertEnabled(): void
    {
        if (self::$algorithms === []) {
            throw new SignatureException('ML-DSA signatures are experimental and off by default, call MlDsa::enable()');
        }
    }
}
