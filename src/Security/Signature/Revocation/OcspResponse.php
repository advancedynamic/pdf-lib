<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Revocation;

use PdfLib\Security\Signature\Algorithm\Digest;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\LtvValidator;
use PdfLib\Security\Signature\SignatureException;

/**
 * Reads and checks OCSP responses (RFC 6960).
 *
 * @internal
 */
final class OcspResponse
{
    private const BASIC_RESPONSE = '1.3.6.1.5.5.7.48.1.1';
    private const NONCE = '1.3.6.1.5.5.7.48.1.2';

    private const MAX_CERTIFICATES = 20;
    private const MAX_RESPONSES = 1000;

    private const STATUS_NAMES = [
        LtvValidator::OCSP_MALFORMED_REQUEST => 'malformed request',
        LtvValidator::OCSP_INTERNAL_ERROR => 'internal error',
        LtvValidator::OCSP_TRY_LATER => 'try later',
        LtvValidator::OCSP_SIG_REQUIRED => 'signature required',
        LtvValidator::OCSP_UNAUTHORIZED => 'unauthorized',
    ];

    private string $signedPart;
    private string $signatureAlgorithm;
    private string $signature;

    /** @var list<Certificate> */
    private array $certificates = [];

    private Asn1Node $responderId;
    private \DateTimeImmutable $producedAt;
    private Asn1Node $responses;
    private ?string $nonce = null;

    private function __construct(string $der)
    {
        $response = Asn1Node::parse($der)->getSequence();
        $status = $response[0]->expect(Der::ENUMERATED)->toInteger();
        if ($status !== LtvValidator::OCSP_SUCCESSFUL) {
            throw new SignatureException(
                'The OCSP responder refused to answer: ' . (self::STATUS_NAMES[$status] ?? "status $status"),
            );
        }

        $bytes = ($response[1] ?? throw new SignatureException('Empty OCSP response'))->getOnlyChild()->getSequence(2);
        if ($bytes[0]->toOid() !== self::BASIC_RESPONSE) {
            throw new SignatureException('Unsupported type of OCSP response');
        }

        $basic = $bytes[1]->unwrapOctetString()->getSequence(3);
        $this->signedPart = $basic[0]->getDer();
        $this->signatureAlgorithm = $basic[1]->getDer();
        $this->signature = $basic[2]->toBitString();
        foreach (isset($basic[3]) ? $basic[3]->getOnlyChild()->getSequence() : [] as $index => $certificate) {
            if ($index === self::MAX_CERTIFICATES) {
                throw new SignatureException('The OCSP response has too many certificates');
            }
            try {
                $this->certificates[] = Certificate::fromDer($certificate->getDer());
            } catch (\InvalidArgumentException $e) {
                throw new SignatureException('The OCSP response has a damaged certificate', 0, $e);
            }
        }

        $data = $basic[0]->getSequence(3);
        if ($data[0]->isContext(0)) {
            array_shift($data);
        }
        if (count($data) < 3) {
            throw new SignatureException('Incomplete OCSP response');
        }
        $this->responderId = $data[0];
        $this->producedAt = $data[1]->toTime();
        $this->responses = $data[2]->expect(Der::SEQUENCE);
        if (isset($data[3])) {
            foreach (Certificate::parseExtensions($data[3]->getOnlyChild()) as $oid => $extension) {
                if ($oid === self::NONCE) {
                    $this->nonce = $extension['value'];
                } elseif ($extension['critical']) {
                    throw new SignatureException("The OCSP response has an unsupported critical extension: $oid");
                }
            }
        }
    }

    public static function fromDer(string $der): self
    {
        return new self($der);
    }

    /**
     * Build a request for one certificate.
     *
     * @param string $nonce Random bytes
     */
    public static function buildRequest(Certificate $certificate, Certificate $issuer, string $nonce): string
    {
        // SHA-1 is only used to name the issuer, and not every responder knows others.
        $id = Der::sequence(
            Der::sequence(Der::oid(Digest::getOid('sha1')), Der::null()),
            Der::octetString(hash('sha1', $issuer->getSubjectDer(), true)),
            Der::octetString(hash('sha1', $issuer->getPublicKeyBits(), true)),
            $certificate->getSerialNumberDer(),
        );
        $extension = Der::sequence(Der::oid(self::NONCE), Der::octetString(Der::octetString($nonce)));

        return Der::sequence(Der::sequence(
            Der::sequence(Der::sequence($id)),
            Der::context(2, Der::sequence($extension)),
        ));
    }

    /**
     * Check the nonce. Responders may leave it out, but must not return another one.
     */
    public function matchesNonce(string $nonce): bool
    {
        return $this->nonce === null || hash_equals(Der::octetString($nonce), $this->nonce);
    }

    /**
     * Get the status of a certificate.
     *
     * @param Certificate $issuer The CA that issued the certificate
     *
     * @return RevocationStatus|null Null if the response is about other certificates
     *
     * @throws SignatureException if the response was not signed by the CA or its delegate
     */
    public function getStatus(Certificate $certificate, Certificate $issuer): ?RevocationStatus
    {
        $count = 0;
        foreach ($this->responses->iterate() as $response) {
            if (++$count > self::MAX_RESPONSES) {
                throw new SignatureException('The OCSP response covers too many certificates');
            }
            $fields = $response->getSequence(3);
            if ($this->isAbout($fields[0], $certificate, $issuer)) {
                $responder = $this->verifySignature($issuer);

                return $this->readStatus($fields, $responder->equals($issuer) ? null : $responder);
            }
        }

        return null;
    }

    private function isAbout(Asn1Node $id, Certificate $certificate, Certificate $issuer): bool
    {
        $fields = $id->getSequence(4);
        if ($fields[3]->getDer() !== $certificate->getSerialNumberDer()) {
            return false;
        }
        $algorithm = Digest::getName($fields[0]->getSequence()[0]->toOid());

        return $fields[1]->getContent() === hash($algorithm, $issuer->getSubjectDer(), true)
            && $fields[2]->getContent() === hash($algorithm, $issuer->getPublicKeyBits(), true);
    }

    /**
     * Find the certificate that signed the response (RFC 6960, 4.2.2.2).
     */
    private function verifySignature(Certificate $issuer): Certificate
    {
        foreach ([$issuer, ...$this->certificates] as $candidate) {
            if (!$this->isNamed($candidate)) {
                continue;
            }
            if (!$candidate->equals($issuer)) {
                // A delegate needs a certificate from the same CA that says so.
                $allowed = in_array(Certificate::EKU_OCSP_SIGNING, $candidate->getExtendedKeyUsage() ?? [], true)
                    && $candidate->isValid($this->producedAt)
                    && $candidate->isIssuedBy($issuer);
                if (!$allowed) {
                    continue;
                }
            }
            if (SignatureAlgorithms::verify(
                $this->signedPart,
                $this->signature,
                $this->signatureAlgorithm,
                $candidate->getPublicKeyInfo(),
            )) {
                return $candidate;
            }
        }

        throw new SignatureException('The OCSP response was not signed by the CA or a responder it authorized');
    }

    private function isNamed(Certificate $candidate): bool
    {
        $value = $this->responderId->getOnlyChild();

        return $this->responderId->isContext(1)
            ? $value->getDer() === $candidate->getSubjectDer()
            : $this->responderId->isContext(2)
                && $value->getContent() === hash('sha1', $candidate->getPublicKeyBits(), true);
    }

    /**
     * @param non-empty-list<Asn1Node> $fields Fields of the SingleResponse
     */
    private function readStatus(array $fields, ?Certificate $responder): RevocationStatus
    {
        $thisUpdate = $fields[2]->toTime();
        $nextUpdate = null;
        foreach (array_slice($fields, 3) as $field) {
            if ($field->isContext(0)) {
                $nextUpdate = $field->getOnlyChild()->toTime();
            } elseif ($field->isContext(1)) {
                foreach (Certificate::parseExtensions($field->getOnlyChild()) as $oid => $extension) {
                    if ($extension['critical']) {
                        throw new SignatureException("The OCSP response has an unsupported critical extension: $oid");
                    }
                }
            }
        }

        if ($fields[1]->getTag() === 0x80) {
            return new RevocationStatus(
                LtvValidator::CERT_GOOD,
                'Certificate is not revoked (OCSP)',
                $thisUpdate,
                $nextUpdate,
                null,
                $responder,
            );
        }
        if ($fields[1]->getTag() === 0xA1) {
            $revokedAt = ($fields[1]->getChildren()[0] ?? null)?->toTime()
                ?? throw new SignatureException('Incomplete OCSP response');

            return new RevocationStatus(
                LtvValidator::CERT_REVOKED,
                'Certificate was revoked on ' . $revokedAt->format(DATE_ATOM) . ' (OCSP)',
                $thisUpdate,
                $nextUpdate,
                $revokedAt,
                $responder,
            );
        }

        return new RevocationStatus(
            LtvValidator::CERT_UNKNOWN,
            'The OCSP responder does not know the certificate',
            $thisUpdate,
            $nextUpdate,
            null,
            $responder,
        );
    }
}
