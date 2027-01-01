<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

/**
 * Builds and checks the chain from a certificate to a trusted one.
 *
 * Covers the parts of RFC 5280 that matter here: names, signatures, validity
 * periods, CA flag, key usage and path length. Certificates with critical
 * extensions this class does not know, and CAs with name or policy constraints,
 * are rejected instead of being accepted without the check.
 */
final class CertificatePath
{
    private const MAX_LENGTH = 10;
    private const MAX_SIGNATURE_CHECKS = 200;
    private const MAX_STEPS = 1000;

    private const KNOWN_EXTENSIONS = [
        '2.5.29.15', // keyUsage
        '2.5.29.19', // basicConstraints
        '2.5.29.37', // extKeyUsage
        '2.5.29.32', // certificatePolicies, no policy is required
        '2.5.29.17', // subjectAltName
        '2.5.29.31', // cRLDistributionPoints
        '1.3.6.1.5.5.7.1.1', // authorityInfoAccess
    ];

    private const UNSUPPORTED_CONSTRAINTS = ['2.5.29.30', '2.5.29.36', '2.5.29.54'];

    private int $signatureChecks = 0;

    private int $steps = 0;

    /** @var array<string, bool> */
    private array $issued = [];

    private string $error = '';

    /**
     * @param array<int, Certificate> $trusted Certificates the caller trusts
     * @param array<int, Certificate> $candidates Certificates that may be used in between
     */
    private function __construct(
        private readonly array $trusted,
        private readonly array $candidates,
        private readonly \DateTimeInterface $time,
    ) {}

    /**
     * Find a valid path.
     *
     * @param array<int, Certificate> $trusted Certificates the caller trusts
     * @param array<int, Certificate> $candidates Untrusted certificates that may be used in between
     * @param \DateTimeInterface $time All certificates have to be valid at this time
     *
     * @return non-empty-list<Certificate> From the given certificate to the trusted one
     *
     * @throws SignatureException if there is none
     */
    public static function find(
        Certificate $certificate,
        array $trusted,
        array $candidates,
        \DateTimeInterface $time,
    ): array {
        $search = new self($trusted, $candidates, $time);

        return $search->extend([$certificate]) ?? throw new SignatureException($search->error);
    }

    /**
     * @param non-empty-list<Certificate> $path
     *
     * @return non-empty-list<Certificate>|null
     */
    private function extend(array $path): ?array
    {
        if (++$this->steps > self::MAX_STEPS) {
            throw new SignatureException('Too many certificates to search for a chain');
        }

        $current = $path[count($path) - 1];
        $problem = $this->findProblem($current, count($path) - 2);
        if ($problem !== null) {
            $this->error = "Certificate \"{$current->getSubjectName()}\" $problem";

            return null;
        }

        foreach ($this->trusted as $root) {
            if ($root->equals($current)) {
                return $path;
            }
        }
        if (count($path) >= self::MAX_LENGTH) {
            $this->error = 'The certificate chain is too long';

            return null;
        }

        $error = "No trusted issuer found for certificate \"{$current->getSubjectName()}\"";
        foreach ([...$this->trusted, ...$this->candidates] as $issuer) {
            foreach ($path as $used) {
                if ($used->equals($issuer)) {
                    continue 2;
                }
            }
            if (!$this->isIssued($current, $issuer)) {
                continue;
            }
            $result = $this->extend([...$path, $issuer]);
            if ($result !== null) {
                return $result;
            }
            $error = $this->error;
        }
        $this->error = $error;

        return null;
    }

    /**
     * Check a certificate on its own.
     *
     * @param int $below Number of intermediate certificates below; -1 for the end certificate
     */
    private function findProblem(Certificate $certificate, int $below): ?string
    {
        if (!$certificate->isValid($this->time)) {
            return 'is not valid at ' . $this->time->format(DATE_ATOM);
        }
        $unknown = array_diff($certificate->getCriticalExtensions(), self::KNOWN_EXTENSIONS);
        if ($unknown !== []) {
            return 'has an unsupported critical extension: ' . implode(', ', $unknown);
        }
        if ($below < 0) {
            return null;
        }

        if (!$certificate->isCertificateAuthority()) {
            return 'may not issue certificates';
        }
        $limit = $certificate->getPathLengthConstraint();
        if ($limit !== null && $below > $limit) {
            return 'allows fewer intermediate certificates';
        }
        foreach (self::UNSUPPORTED_CONSTRAINTS as $oid) {
            if ($certificate->hasExtension($oid)) {
                return "has constraints that are not supported: $oid";
            }
        }

        return null;
    }

    private function isIssued(Certificate $certificate, Certificate $issuer): bool
    {
        if ($certificate->getIssuerDer() !== $issuer->getSubjectDer()) {
            return false;
        }

        $key = $certificate->getFingerprint() . $issuer->getFingerprint();
        if (!isset($this->issued[$key])) {
            if (++$this->signatureChecks > self::MAX_SIGNATURE_CHECKS) {
                throw new SignatureException('Too many certificates to search for a chain');
            }
            $this->issued[$key] = $certificate->isIssuedBy($issuer);
        }

        return $this->issued[$key];
    }
}
