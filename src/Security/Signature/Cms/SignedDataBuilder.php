<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Cms;

use PdfLib\Security\Signature\Algorithm\Digest;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithm;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;

/**
 * Builds the detached CMS signature of a PAdES signature (ETSI EN 319 142-1).
 *
 * The signing time is not a CMS attribute: PAdES wants it in the /M entry of the
 * signature dictionary only.
 *
 * @internal
 */
final class SignedDataBuilder
{
    /**
     * @param array<int, Certificate> $chain Further certificates to embed
     */
    public function __construct(
        private readonly Certificate $certificate,
        private readonly array $chain,
        private readonly SignatureAlgorithm $algorithm,
        private readonly object $privateKey,
        private readonly string $digestAlgorithm,
        private readonly ?CounterSigner $counterSigner = null,
    ) {}

    /**
     * Sign a document digest.
     *
     * @param string $digest Digest of the signed bytes, made with the digest algorithm
     * @param (\Closure(string): (string|null))|null $timestamp Gets the signature value, returns a timestamp token or null
     *
     * @return string DER-encoded ContentInfo
     */
    public function build(string $digest, ?\Closure $timestamp = null): string
    {
        $attributes = $this->buildSignedAttributes($digest);
        $signature = $this->algorithm->sign(Der::setOf($attributes), $this->digestAlgorithm, $this->privateKey);
        $unsigned = [];
        if ($this->counterSigner !== null) {
            $unsigned[] = self::attribute(
                SignerInfo::COUNTER_SIGNATURE,
                $this->counterSigner->counterSign($signature, $this->certificate),
            );
        }
        $token = $timestamp === null ? null : $timestamp($signature);
        if ($token !== null) {
            $unsigned[] = self::attribute(SignerInfo::SIGNATURE_TIMESTAMP, $token);
        }

        $digestIdentifier = Digest::getAlgorithmIdentifier($this->digestAlgorithm);
        $signerInfo = Der::sequence(
            Der::integer(1),
            Der::sequence($this->certificate->getIssuerDer(), $this->certificate->getSerialNumberDer()),
            $digestIdentifier,
            Der::setOf($attributes, 0xA0),
            $this->algorithm->getAlgorithmIdentifier($this->digestAlgorithm),
            Der::octetString($signature),
            $unsigned === [] ? '' : Der::setOf($unsigned, 0xA1),
        );

        $certificates = [];
        $additional = $this->counterSigner?->getCertificates() ?? [];
        foreach ([$this->certificate, ...$this->chain, ...$additional] as $certificate) {
            $certificates[$certificate->getFingerprint()] = $certificate->getDer();
        }

        return Der::sequence(
            Der::oid(SignedData::OID),
            Der::context(0, Der::sequence(
                Der::integer(1),
                Der::setOf([$digestIdentifier]),
                Der::sequence(Der::oid(SignedData::DATA)),
                Der::setOf(array_values($certificates), 0xA0),
                Der::setOf([$signerInfo]),
            )),
        );
    }

    /**
     * @return list<string>
     */
    private function buildSignedAttributes(string $digest): array
    {
        $certificateHash = hash('sha256', $this->certificate->getDer(), true);

        return [
            self::attribute(SignerInfo::CONTENT_TYPE, Der::oid(SignedData::DATA)),
            self::attribute(SignerInfo::MESSAGE_DIGEST, Der::octetString($digest)),
            // SHA-256 is the default of ESSCertIDv2 and therefore not written.
            self::attribute(
                SignerInfo::SIGNING_CERTIFICATE_V2,
                Der::sequence(Der::sequence(Der::sequence(Der::octetString($certificateHash)))),
            ),
        ];
    }

    private static function attribute(string $oid, string $value): string
    {
        return Der::sequence(Der::oid($oid), Der::setOf([$value]));
    }
}
