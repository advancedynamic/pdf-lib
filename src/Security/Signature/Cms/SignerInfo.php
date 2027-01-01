<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Cms;

use PdfLib\Security\Signature\Algorithm\Digest;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\SignatureException;

/**
 * One signature in a CMS message (RFC 5652, 5.3).
 *
 * @internal
 */
final class SignerInfo
{
    public const CONTENT_TYPE = '1.2.840.113549.1.9.3';
    public const MESSAGE_DIGEST = '1.2.840.113549.1.9.4';
    public const SIGNING_CERTIFICATE = '1.2.840.113549.1.9.16.2.12';
    public const SIGNING_CERTIFICATE_V2 = '1.2.840.113549.1.9.16.2.47';
    public const COUNTER_SIGNATURE = '1.2.840.113549.1.9.6';
    public const SIGNATURE_TIMESTAMP = '1.2.840.113549.1.9.16.2.14';

    private Asn1Node $identifier;
    private string $digestAlgorithm;
    private string $signedAttributesDer;

    /** @var array<string, Asn1Node> */
    private array $signedAttributes;

    /** @var array<string, Asn1Node> */
    private array $unsignedAttributes = [];

    /** @var list<Asn1Node> */
    private array $counterSignatures = [];

    private string $signatureAlgorithm;
    private string $signature;

    public function __construct(Asn1Node $node)
    {
        $fields = $node->getSequence(5);
        $this->identifier = $fields[1];
        $this->digestAlgorithm = Digest::getSecureName($fields[2]->getSequence()[0]->toOid());

        if (!$fields[3]->isContext(0)) {
            throw new SignatureException('CMS signatures without signed attributes are not supported');
        }
        if (count($fields) < 6) {
            throw new SignatureException('Incomplete CMS signer information');
        }

        // The signature covers the attributes with the tag of a SET instead of [0].
        $this->signedAttributesDer = Der::encode(Der::SET, $fields[3]->getContent());
        $this->signedAttributes = self::readAttributes($fields[3]);
        $this->signatureAlgorithm = $fields[4]->expect(Der::SEQUENCE)->getDer();
        $this->signature = $fields[5]->expect(Der::OCTET_STRING)->getContent();
        if (isset($fields[6]) && $fields[6]->isContext(1)) {
            $this->unsignedAttributes = self::readAttributes($fields[6], $this->counterSignatures);
        }
    }

    public function getDigestAlgorithm(): string
    {
        return $this->digestAlgorithm;
    }

    /**
     * Get the signature value, which is what a signature timestamp covers.
     */
    public function getSignature(): string
    {
        return $this->signature;
    }

    /**
     * Find the certificate the signer names.
     *
     * @param array<int, Certificate> $certificates
     */
    public function findCertificate(array $certificates): ?Certificate
    {
        if ($this->identifier->isContext(0)) {
            foreach ($certificates as $certificate) {
                if ($certificate->getSubjectKeyIdentifier() === $this->identifier->getContent()) {
                    return $certificate;
                }
            }

            return null;
        }

        $parts = $this->identifier->getSequence(2);
        foreach ($certificates as $certificate) {
            if ($certificate->getIssuerDer() === $parts[0]->getDer()
                && $certificate->getSerialNumberDer() === $parts[1]->getDer()) {
                return $certificate;
            }
        }

        return null;
    }

    /**
     * Verify the signature and everything it says about the content.
     *
     * @param string $contentType Expected object identifier of the content type
     * @param string $contentDigest Digest of the actual content, made with getDigestAlgorithm()
     * @param bool $requireSigningCertificate Whether the signer certificate has to be part of the signed data
     *
     * @throws SignatureException if anything does not match
     */
    public function verify(
        Certificate $certificate,
        string $contentType,
        string $contentDigest,
        bool $requireSigningCertificate,
    ): void {
        if ($this->getSignedAttribute(self::CONTENT_TYPE)?->toOid() !== $contentType) {
            throw new SignatureException('The signature is for another type of content');
        }

        $this->verifyValue($certificate, $contentDigest);
        $this->checkSigningCertificate($certificate, $requireSigningCertificate);
    }

    /**
     * Verify this as a countersignature of another signature (RFC 5652, 11.4).
     *
     * Besides its own certificate it has to name the one of the other signature.
     * The signature value alone does not tie it to a key, and so not to a document.
     *
     * @param Certificate $certificate Certificate of the countersigner
     * @param string $signature Signature value of the other signature
     * @param Certificate $signedCertificate Certificate of the other signature
     *
     * @throws SignatureException if anything does not match
     */
    public function verifyAsCounterSignature(
        Certificate $certificate,
        string $signature,
        Certificate $signedCertificate,
    ): void {
        if (isset($this->signedAttributes[self::CONTENT_TYPE])) {
            throw new SignatureException('A countersignature must not have a content type');
        }

        $this->verifyValue($certificate, hash($this->digestAlgorithm, $signature, true));
        $this->checkSigningCertificate($certificate, true);
        $identifiers = $this->getSignedAttribute(self::SIGNING_CERTIFICATE_V2)?->getSequence()[0]->getSequence() ?? [];
        foreach (array_slice($identifiers, 1, 10) as $identifier) {
            if (self::matchesCertificate($identifier, $signedCertificate, 'sha256')) {
                return;
            }
        }

        throw new SignatureException('The countersignature does not name the certificate of the signature');
    }

    /**
     * Get the countersignatures, unchecked.
     *
     * @return list<Asn1Node> Each should be a SignerInfo
     */
    public function getCounterSignatures(): array
    {
        return $this->counterSignatures;
    }

    /**
     * Get the object identifier of the signature algorithm of a SignerInfo.
     */
    public static function readSignatureAlgorithm(Asn1Node $node): string
    {
        $fields = $node->getSequence(5);

        return $fields[$fields[3]->isContext(0) ? 4 : 3]->getSequence()[0]->toOid();
    }

    private function verifyValue(Certificate $certificate, string $contentDigest): void
    {
        $digest = $this->getSignedAttribute(self::MESSAGE_DIGEST)?->expect(Der::OCTET_STRING)->getContent();
        if ($digest === null || !hash_equals($contentDigest, $digest)) {
            throw new SignatureException('The content does not match the signed digest');
        }

        $valid = SignatureAlgorithms::verify(
            $this->signedAttributesDer,
            $this->signature,
            $this->signatureAlgorithm,
            $certificate->getPublicKeyInfo(),
            $this->digestAlgorithm,
        );
        if (!$valid) {
            throw new SignatureException('The signature value is wrong');
        }
    }

    /**
     * Get the signature timestamp token, if there is one.
     */
    public function getTimestampToken(): ?string
    {
        $values = ($this->unsignedAttributes[self::SIGNATURE_TIMESTAMP] ?? null)?->getChildren() ?? [];

        return isset($values[0]) ? $values[0]->getDer() : null;
    }

    private function getSignedAttribute(string $oid): ?Asn1Node
    {
        return ($this->signedAttributes[$oid] ?? null)?->getOnlyChild();
    }

    /**
     * Compare the certificate with the hash in the signed attributes (RFC 5035).
     */
    private function checkSigningCertificate(Certificate $certificate, bool $required): void
    {
        $attribute = $this->getSignedAttribute(self::SIGNING_CERTIFICATE_V2);
        $default = 'sha256';
        if ($attribute === null) {
            $attribute = $this->getSignedAttribute(self::SIGNING_CERTIFICATE);
            $default = 'sha1';
        }
        if ($attribute === null) {
            if ($required) {
                throw new SignatureException('The signature does not name the signer certificate');
            }

            return;
        }

        if (!self::matchesCertificate($attribute->getSequence()[0]->getSequence()[0], $certificate, $default)) {
            throw new SignatureException('The signature was made with another certificate');
        }
    }

    /**
     * Compare a certificate with an ESSCertID or ESSCertIDv2.
     *
     * @param string $default Digest algorithm if none is named: "sha1" for an ESSCertID
     */
    private static function matchesCertificate(Asn1Node $identifier, Certificate $certificate, string $default): bool
    {
        $fields = $identifier->getSequence();
        $algorithm = $default;
        if ($default === 'sha256' && $fields[0]->getTag() === Der::SEQUENCE) {
            $algorithm = Digest::getSecureName($fields[0]->getSequence()[0]->toOid());
            array_shift($fields);
        }

        $hash = ($fields[0] ?? null)?->expect(Der::OCTET_STRING)->getContent() ?? '';

        return hash_equals(hash($algorithm, $certificate->getDer(), true), $hash);
    }

    /**
     * @param list<Asn1Node>|null $counterSignatures Receives the countersignatures, which may
     *                                               be spread over several attributes
     *
     * @return array<string, Asn1Node> The SET of values by attribute type
     */
    private static function readAttributes(Asn1Node $node, ?array &$counterSignatures = null): array
    {
        $attributes = [];
        foreach ($node->getChildren() as $attribute) {
            $parts = $attribute->getSequence(2);
            $oid = $parts[0]->toOid();
            if ($counterSignatures !== null && $oid === self::COUNTER_SIGNATURE) {
                array_push($counterSignatures, ...$parts[1]->expect(Der::SET)->getChildren());
                continue;
            }
            if (isset($attributes[$oid])) {
                throw new SignatureException("CMS attribute $oid is present twice");
            }
            $attributes[$oid] = $parts[1]->expect(Der::SET);
        }

        return $attributes;
    }
}
