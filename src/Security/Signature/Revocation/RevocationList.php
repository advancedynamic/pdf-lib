<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Revocation;

use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\LtvValidator;
use PdfLib\Security\Signature\SignatureException;

/**
 * Reads and checks certificate revocation lists (RFC 5280, 5).
 *
 * Delta and indirect lists are refused.
 *
 * @internal
 */
final class RevocationList
{
    private const ISSUING_DISTRIBUTION_POINT = '2.5.29.28';
    private const KNOWN_EXTENSIONS = ['2.5.29.20', '2.5.29.35', self::ISSUING_DISTRIBUTION_POINT];

    private string $signedPart;
    private string $signatureAlgorithm;
    private string $signature;
    private string $issuer;
    private \DateTimeImmutable $thisUpdate;
    private ?\DateTimeImmutable $nextUpdate = null;
    private ?Asn1Node $entries = null;

    /** @var array<string, array{critical: bool, value: string}> */
    private array $extensions = [];

    /** @var array<string, bool> Result of the signature check by certificate */
    private array $verified = [];

    private function __construct(string $der)
    {
        $list = Asn1Node::parse($der)->getSequence(3);
        $this->signedPart = $list[0]->getDer();
        $this->signatureAlgorithm = $list[1]->getDer();
        $this->signature = $list[2]->toBitString();

        $fields = $list[0]->getSequence(3);
        if ($fields[0]->getTag() === Der::INTEGER) {
            array_shift($fields);
        }
        if (count($fields) < 3 || $fields[0]->getDer() !== $this->signatureAlgorithm) {
            throw new SignatureException('Invalid revocation list');
        }
        $this->issuer = $fields[1]->getDer();
        $this->thisUpdate = $fields[2]->toTime();

        foreach (array_slice($fields, 3) as $field) {
            if ($field->getTag() === Der::SEQUENCE) {
                $this->entries = $field;
            } elseif ($field->isContext(0)) {
                $this->extensions = Certificate::parseExtensions($field->getOnlyChild());
            } else {
                $this->nextUpdate = $field->toTime();
            }
        }
    }

    public static function fromDer(string $der): self
    {
        return new self($der);
    }

    /**
     * Get the status of a certificate.
     *
     * @return RevocationStatus|null Null if the list is about other certificates
     *
     * @throws SignatureException if the list is not signed by the CA or not usable
     */
    public function getStatus(Certificate $certificate, Certificate $issuer): ?RevocationStatus
    {
        if ($this->issuer !== $certificate->getIssuerDer() || $this->issuer !== $issuer->getSubjectDer()) {
            return null;
        }
        if (!$issuer->canSignCrl() || !$this->isSignedBy($issuer)) {
            throw new SignatureException('The revocation list was not signed by the CA');
        }
        foreach ($this->extensions as $oid => $extension) {
            if ($extension['critical'] && !in_array($oid, self::KNOWN_EXTENSIONS, true)) {
                throw new SignatureException("The revocation list has an unsupported critical extension: $oid");
            }
        }
        if (!$this->covers($certificate)) {
            return null;
        }

        $serialNumber = $certificate->getSerialNumberDer();
        foreach ($this->entries?->iterate() ?? [] as $entry) {
            $number = null;
            foreach ($entry->expect(Der::SEQUENCE)->iterate() as $index => $field) {
                if ($index === 0) {
                    $number = $field->getDer();
                } elseif ($index === 1 && $number === $serialNumber) {
                    $revokedAt = $field->toTime();

                    return new RevocationStatus(
                        LtvValidator::CERT_REVOKED,
                        'Certificate was revoked on ' . $revokedAt->format(DATE_ATOM) . ' (CRL)',
                        $this->thisUpdate,
                        $this->nextUpdate,
                        $revokedAt,
                    );
                }
                if ($number !== $serialNumber) {
                    break;
                }
            }
        }

        return new RevocationStatus(
            LtvValidator::CERT_GOOD,
            'Certificate is not on the revocation list (CRL)',
            $this->thisUpdate,
            $this->nextUpdate,
        );
    }

    private function isSignedBy(Certificate $issuer): bool
    {
        return $this->verified[$issuer->getFingerprint()] ??= SignatureAlgorithms::verify(
            $this->signedPart,
            $this->signature,
            $this->signatureAlgorithm,
            $issuer->getPublicKeyInfo(),
        );
    }

    /**
     * Check whether the list is complete for this certificate (RFC 5280, 5.2.5).
     */
    private function covers(Certificate $certificate): bool
    {
        $value = $this->extensions[self::ISSUING_DISTRIBUTION_POINT]['value'] ?? null;
        if ($value === null) {
            return true;
        }

        foreach (Asn1Node::parse($value)->expect(Der::SEQUENCE)->getChildren() as $field) {
            if ($field->isContext(0)) {
                $urls = [];
                $name = $field->getOnlyChild();
                foreach ($name->isContext(0) ? $name->getChildren() : [] as $generalName) {
                    if ($generalName->getTag() === 0x86) {
                        $urls[] = $generalName->getContent();
                    }
                }
                if (array_intersect($urls, $certificate->getCrlUrls()) === []) {
                    return false;
                }
            } elseif ($field->isContext(1)) {
                if ($field->getContent() !== "\x00" && $certificate->isCertificateAuthority()) {
                    return false;
                }
            } elseif ($field->isContext(2)) {
                if ($field->getContent() !== "\x00" && !$certificate->isCertificateAuthority()) {
                    return false;
                }
            } elseif (!$field->isContext(4) && !$field->isContext(5) || $field->getContent() !== "\x00") {
                return false; // Only some reasons, indirect, or only attribute certificates.
            }
        }

        return true;
    }
}
