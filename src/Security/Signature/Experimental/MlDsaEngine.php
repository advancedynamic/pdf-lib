<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Experimental;

use PdfLib\Security\Signature\Algorithm\Digest;
use PdfLib\Security\Signature\Algorithm\OpenSslKey;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Cms\SignedData;
use PdfLib\Security\Signature\SignatureException;

/**
 * EXPERIMENTAL: the ML-DSA operation itself, done by the openssl extension.
 *
 * The PDF standard does not define ML-DSA signatures yet, common PDF viewers cannot
 * validate them, and the format may change. See MlDsa.
 *
 * openssl_sign() and openssl_verify() of PHP 8.1 cannot use ML-DSA, and
 * openssl_cms_sign() on its own uses SHAKE256 and adds S/MIME attributes that do not
 * belong in a PDF. Without signed attributes, however, the signature in a CMS message
 * is exactly the pure ML-DSA signature of the content (RFC 9882). So the message to
 * sign, which is the signed attributes built by this library, is passed as content
 * and the signature value is taken out. Verification goes the other way round.
 *
 * CMS wants a certificate. A placeholder with the right public key is made for
 * that; it never leaves this class.
 *
 * @internal
 */
final class MlDsaEngine
{
    private const MINIMUM_OPENSSL = 0x30500000;

    private const FLAGS = OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY | OPENSSL_CMS_NOATTR;

    /** False if not tested yet */
    private static string|false|null $problem = false;

    /**
     * Find out why ML-DSA does not work here, by signing and verifying a message.
     */
    public static function findProblem(): ?string
    {
        if (self::$problem === false) {
            self::$problem = self::checkVersion(OPENSSL_VERSION_NUMBER, OPENSSL_VERSION_TEXT) ?? self::test();
        }

        return self::$problem;
    }

    public static function checkVersion(int $version, string $text): ?string
    {
        return $version >= self::MINIMUM_OPENSSL && str_starts_with($text, 'OpenSSL ')
            ? null
            : "ML-DSA signatures need OpenSSL 3.5 or later, but PHP uses $text";
    }

    public static function generatePrivateKey(string $parameterSet): string
    {
        $oid = MlDsaAlgorithm::PARAMETER_SETS[$parameterSet]['oid']
            ?? throw new \InvalidArgumentException("Unknown ML-DSA parameter set: $parameterSet");
        $der = Der::sequence(
            Der::integer(0),
            Der::sequence(Der::oid($oid)),
            Der::octetString(Der::encode(0x80, random_bytes(32))),
        );

        return "-----BEGIN PRIVATE KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PRIVATE KEY-----\n";
    }

    /**
     * Make a pure ML-DSA signature with an empty context string.
     */
    public static function sign(string $message, \OpenSSLAsymmetricKey $privateKey): string
    {
        $files = [];
        try {
            $input = $files[] = self::createFile($message);
            $output = $files[] = self::createFile('');
            $certificate = self::derToPem(self::buildCertificate(self::getPublicKeyInfo($privateKey)));
            $done = @openssl_cms_sign(
                $input,
                $output,
                $certificate,
                $privateKey,
                null,
                self::FLAGS | OPENSSL_CMS_NOCERTS,
                OPENSSL_ENCODING_DER,
            );
            $error = OpenSslKey::getError();
            if (!$done) {
                throw new SignatureException("Could not sign with ML-DSA: $error");
            }

            return self::readSignature((string) file_get_contents($output));
        } finally {
            array_map(unlink(...), $files);
        }
    }

    /**
     * Verify a pure ML-DSA signature with an empty context string.
     */
    public static function verify(string $message, string $signature, string $publicKeyInfo): bool
    {
        $files = [];
        try {
            $input = $files[] = self::createFile($message);
            $cms = $files[] = self::createFile(self::buildMessage($signature, $publicKeyInfo));
            // The signature is checked, the placeholder certificate is not.
            $result = @openssl_cms_verify(
                $input,
                self::FLAGS | OPENSSL_CMS_NOVERIFY,
                sigfile: $cms,
                encoding: OPENSSL_ENCODING_DER,
            );
            OpenSslKey::getError();

            return $result === true;
        } finally {
            array_map(unlink(...), $files);
        }
    }

    private static function test(): ?string
    {
        $advice = 'PHP uses ' . OPENSSL_VERSION_TEXT . '. ML-DSA came with OpenSSL 3.5, but not every version '
            . 'since then can use it through openssl_cms_sign(); OpenSSL 4.0 can.';
        try {
            $key = openssl_pkey_get_private(self::generatePrivateKey(MlDsa::ML_DSA_65));
            if ($key === false) {
                return 'The openssl extension does not know ML-DSA: ' . OpenSslKey::getError() . ". $advice";
            }

            $publicKey = self::getPublicKeyInfo($key);
            $signature = self::sign('message', $key);
            $works = self::verify('message', $signature, $publicKey)
                && !self::verify('Message', $signature, $publicKey);

            return $works ? null : "The openssl extension cannot verify ML-DSA signatures. $advice";
        } catch (\RuntimeException $e) {
            return "{$e->getMessage()}. $advice";
        }
    }

    private static function getPublicKeyInfo(\OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        $pem = is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : '';
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        if ($der === false || $der === '') {
            throw new SignatureException('Could not read the public key: ' . OpenSslKey::getError());
        }

        return $der;
    }

    /**
     * Build a CMS message without signed attributes around a signature value.
     */
    private static function buildMessage(string $signature, string $publicKeyInfo): string
    {
        $digest = Digest::getAlgorithmIdentifier(MlDsaAlgorithm::DIGEST);
        $algorithm = Asn1Node::parse($publicKeyInfo)->getSequence(2)[0]->getDer();

        return Der::sequence(
            Der::oid(SignedData::OID),
            Der::context(0, Der::sequence(
                Der::integer(1),
                Der::setOf([$digest]),
                Der::sequence(Der::oid(SignedData::DATA)),
                Der::context(0, self::buildCertificate($publicKeyInfo)),
                Der::setOf([Der::sequence(
                    Der::integer(1),
                    Der::sequence(self::buildName(), Der::integer(1)),
                    $digest,
                    $algorithm,
                    Der::octetString($signature),
                )]),
            )),
        );
    }

    /**
     * Get the signature value from a CMS message made without signed attributes.
     */
    private static function readSignature(string $cms): string
    {
        $fields = Asn1Node::parse($cms)->getSequence(2)[1]->getOnlyChild()->getSequence(4);
        $signer = $fields[count($fields) - 1]->expect(Der::SET)->getOnlyChild()->getSequence(5);

        return $signer[4]->expect(Der::OCTET_STRING)->getContent();
    }

    /**
     * Build a certificate that only carries a public key. Its signature is empty.
     */
    private static function buildCertificate(string $publicKeyInfo): string
    {
        $algorithm = Asn1Node::parse($publicKeyInfo)->getSequence(2)[0]->getDer();

        return Der::sequence(
            Der::sequence(
                Der::context(0, Der::integer(2)),
                Der::integer(1),
                $algorithm,
                self::buildName(),
                Der::sequence(
                    Der::encode(Der::UTC_TIME, '200101000000Z'),
                    Der::encode(Der::UTC_TIME, '491231235959Z'),
                ),
                self::buildName(),
                $publicKeyInfo,
            ),
            $algorithm,
            Der::encode(Der::BIT_STRING, "\x00\x00"),
        );
    }

    private static function buildName(): string
    {
        // UTF8String
        return Der::sequence(Der::setOf([Der::sequence(Der::oid('2.5.4.3'), Der::encode(0x0C, 'placeholder'))]));
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END CERTIFICATE-----\n";
    }

    /**
     * The CMS functions only work with files.
     */
    private static function createFile(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pdfsig');
        if ($file === false) {
            throw new SignatureException('Could not create a temporary file');
        }
        if (file_put_contents($file, $content) !== strlen($content)) {
            unlink($file);
            throw new SignatureException('Could not write a temporary file');
        }

        return $file;
    }
}
