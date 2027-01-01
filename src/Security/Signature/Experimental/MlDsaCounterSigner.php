<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Experimental;

use PdfLib\Security\Signature\Algorithm\Digest;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithm;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Cms\CounterSigner;
use PdfLib\Security\Signature\Cms\SignerInfo;
use PdfLib\Security\Signature\SignatureException;

/**
 * EXPERIMENTAL: adds an ML-DSA layer to an ordinary RSA or ECDSA signature.
 *
 * The PDF standard does not define this yet. Common PDF viewers validate the
 * ordinary signature and cannot validate the ML-DSA layer; they do not report it
 * either. The format may change in any release.
 *
 * The layer is a CMS countersignature (RFC 5652, 11.4) over the signature value. It
 * also names the certificate of the ordinary signature. Without that, somebody who
 * can issue forged RSA or ECDSA certificates could find another key under which the
 * same signature value fits another document.
 *
 * Countersignatures are unsigned attributes: anybody can remove one, and the
 * ordinary signature stays valid. Who depends on the ML-DSA layer has to check
 * "postQuantumProtected" in the result of SignatureVerifier. That needs both
 * certificates to have the same subject, which is why it is required here.
 *
 * @example
 * ```php
 * MlDsa::enable();
 * (new Signer('document.pdf'))
 *     ->setCertificate('ecdsa-cert.pem', 'ecdsa-key.pem')
 *     ->setCounterSigner(MlDsaCounterSigner::fromFiles('mldsa-cert.pem', 'mldsa-key.pem'))
 *     ->signToFile('signed.pdf');
 * ```
 *
 * @experimental
 */
final class MlDsaCounterSigner implements CounterSigner
{
    private readonly SignatureAlgorithm $algorithm;
    private readonly object $privateKey;

    /**
     * @param non-empty-list<Certificate> $certificates
     */
    private function __construct(
        private readonly array $certificates,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        string $password,
    ) {
        MlDsa::assertEnabled();
        $publicKey = $certificates[0]->getPublicKeyInfo();
        if (MlDsa::getParameterSet($publicKey) === null) {
            throw new SignatureException('The countersigner needs an ML-DSA certificate');
        }
        if (!$certificates[0]->canSign()) {
            throw new SignatureException('The ML-DSA certificate is not meant for signatures');
        }

        $this->algorithm = SignatureAlgorithms::forPublicKey($publicKey);
        $this->privateKey = $this->algorithm->loadPrivateKey($key, $password, $publicKey);
    }

    /**
     * Use a certificate and key in PEM.
     *
     * Further certificates in the string are embedded to help build the chain.
     */
    public static function fromPem(
        string $certificate,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        string $password = '',
    ): self {
        return new self(Certificate::listFromPem($certificate), $key, $password);
    }

    /**
     * Use a certificate and key from PEM files.
     */
    public static function fromFiles(
        string $certificatePath,
        string $keyPath,
        #[\SensitiveParameter]
        string $password = '',
    ): self {
        $certificate = is_file($certificatePath) ? file_get_contents($certificatePath) : false;
        if ($certificate === false) {
            throw new \InvalidArgumentException("Could not read certificate file: $certificatePath");
        }
        $key = is_file($keyPath) ? file_get_contents($keyPath) : false;
        if ($key === false) {
            throw new \InvalidArgumentException("Could not read private key file: $keyPath");
        }

        return self::fromPem($certificate, $key, $password);
    }

    public function getCertificates(): array
    {
        return $this->certificates;
    }

    public function counterSign(string $signature, Certificate $certificate): string
    {
        MlDsa::assertEnabled();
        if (MlDsa::getParameterSet($certificate->getPublicKeyInfo()) !== null) {
            throw new SignatureException('A hybrid signature needs an RSA or ECDSA certificate for the first layer');
        }
        $own = $this->certificates[0];
        if (!PostQuantumLayer::hasSameSubject($own, $certificate)) {
            throw new SignatureException('The ML-DSA certificate and the signer certificate must have the same subject');
        }

        // RFC 5652 does not allow the content type attribute here.
        $attributes = [
            self::attribute(
                SignerInfo::MESSAGE_DIGEST,
                Der::octetString(hash(MlDsaAlgorithm::DIGEST, $signature, true)),
            ),
            self::attribute(SignerInfo::SIGNING_CERTIFICATE_V2, Der::sequence(Der::sequence(
                self::identifyCertificate($own),
                self::identifyCertificate($certificate),
            ))),
        ];

        return Der::sequence(
            Der::integer(1),
            Der::sequence($own->getIssuerDer(), $own->getSerialNumberDer()),
            Digest::getAlgorithmIdentifier(MlDsaAlgorithm::DIGEST),
            Der::setOf($attributes, 0xA0),
            $this->algorithm->getAlgorithmIdentifier(MlDsaAlgorithm::DIGEST),
            Der::octetString($this->algorithm->sign(Der::setOf($attributes), MlDsaAlgorithm::DIGEST, $this->privateKey)),
        );
    }

    /**
     * Build an ESSCertIDv2 (RFC 5035).
     */
    private static function identifyCertificate(Certificate $certificate): string
    {
        return Der::sequence(
            Digest::getAlgorithmIdentifier(MlDsaAlgorithm::DIGEST),
            Der::octetString(hash(MlDsaAlgorithm::DIGEST, $certificate->getDer(), true)),
        );
    }

    private static function attribute(string $oid, string $value): string
    {
        return Der::sequence(Der::oid($oid), Der::setOf([$value]));
    }
}
