<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

use PdfLib\Security\Signature\Http\CurlHttpClient;
use PdfLib\Security\Signature\Http\HttpClient;
use PdfLib\Security\Signature\Revocation\OcspResponse;
use PdfLib\Security\Signature\Revocation\RevocationList;
use PdfLib\Security\Signature\Revocation\RevocationStatus;

/**
 * Long-Term Validation (LTV) for PDF signatures.
 *
 * Provides OCSP and CRL fetching, and builds Document Security Store (DSS)
 * for PAdES-LTV compliance. Responses and lists only count after their signature
 * has been checked; anything else leaves the status of a certificate unknown.
 *
 * @example
 * ```php
 * $ltv = new LtvValidator();
 * $ltv->addCertificate($signingCert);
 * $ltv->addCertificate($issuerCert);
 * $ltv->fetchValidationData();
 *
 * $dss = $ltv->buildDss();
 * ```
 */
final class LtvValidator
{
    // OCSP response status
    public const OCSP_SUCCESSFUL = 0;
    public const OCSP_MALFORMED_REQUEST = 1;
    public const OCSP_INTERNAL_ERROR = 2;
    public const OCSP_TRY_LATER = 3;
    public const OCSP_SIG_REQUIRED = 5;
    public const OCSP_UNAUTHORIZED = 6;

    // Certificate status
    public const CERT_GOOD = 0;
    public const CERT_REVOKED = 1;
    public const CERT_UNKNOWN = 2;

    /** Difference between clocks that is tolerated, in seconds */
    private const CLOCK_SKEW = 300;

    /** How long data without an expiry date counts as current, in seconds */
    private const DEFAULT_LIFETIME = 86400;

    private const MAX_OCSP_SIZE = 1048576;
    private const MAX_CERTIFICATES = 50;

    /** @var array<int, Certificate> */
    private array $certificates = [];

    /** @var array<int, Certificate> */
    private array $trustedCertificates = [];

    /** @var array<string, string> Hash => OCSP response (DER) */
    private array $ocspResponses = [];

    /** @var array<string, string> URL => CRL (DER) */
    private array $crls = [];

    private int $timeout = 30;
    private int $maxCrlSize = 10 * 1024 * 1024; // 10 MB
    private bool $checkOcsp = true;
    private bool $checkCrl = true;
    private ?HttpClient $httpClient = null;

    /** @var array<string, RevocationList> */
    private array $parsedLists = [];

    public function __construct() {}

    /**
     * Use another HTTP client.
     */
    public function setHttpClient(HttpClient $client): self
    {
        $this->httpClient = $client;
        return $this;
    }

    /**
     * Treat a certificate as the end of the chain, even if it is not self-signed.
     *
     * No revocation data is collected for it and for the CAs above it.
     */
    public function addTrustedCertificate(Certificate $certificate): self
    {
        $this->trustedCertificates[] = $certificate;
        return $this->addCertificate($certificate);
    }

    /**
     * Add an OCSP response that was obtained in another way.
     *
     * @param string $der DER-encoded OCSPResponse
     */
    public function addOcspResponse(string $der): self
    {
        $this->ocspResponses[hash('sha256', $der)] = $der;
        return $this;
    }

    /**
     * Add a certificate revocation list that was obtained in another way.
     *
     * @param string $der DER-encoded CertificateList
     */
    public function addCrl(string $der): self
    {
        $this->crls[hash('sha256', $der)] = $der;
        return $this;
    }

    /**
     * Set request timeout.
     */
    public function setTimeout(int $seconds): self
    {
        $this->timeout = max(1, $seconds);
        return $this;
    }

    /**
     * Set maximum CRL size.
     */
    public function setMaxCrlSize(int $bytes): self
    {
        $this->maxCrlSize = max(1024, $bytes);
        return $this;
    }

    /**
     * Enable/disable OCSP checking.
     */
    public function setCheckOcsp(bool $check): self
    {
        $this->checkOcsp = $check;
        return $this;
    }

    /**
     * Enable/disable CRL checking.
     */
    public function setCheckCrl(bool $check): self
    {
        $this->checkCrl = $check;
        return $this;
    }

    /**
     * Add certificate for validation.
     */
    public function addCertificate(Certificate $cert): self
    {
        foreach ($this->certificates as $known) {
            if ($known->equals($cert)) {
                return $this;
            }
        }

        $this->certificates[] = $cert;
        return $this;
    }

    /**
     * Add certificate from PEM string.
     */
    public function addCertificatePem(string $pem): self
    {
        return $this->addCertificate(Certificate::fromPem($pem));
    }

    /**
     * Add certificate from file.
     */
    public function addCertificateFile(string $path): self
    {
        return $this->addCertificate(Certificate::fromFile($path));
    }

    /**
     * Get all certificates.
     *
     * @return array<int, Certificate>
     */
    public function getCertificates(): array
    {
        return $this->certificates;
    }

    /**
     * Fetch all validation data (OCSP responses and CRLs).
     *
     * Failures are listed in the result. Use collect() to get an exception unless
     * everything is complete.
     *
     * @param bool $preferOcsp Prefer OCSP over CRL when both are available
     * @return array{ocsp: int, crl: int, errors: array<int, string>}
     */
    public function fetchValidationData(bool $preferOcsp = true): array
    {
        $result = ['ocsp' => 0, 'crl' => 0, 'errors' => []];

        // The list grows when a responder certificate has to be checked itself.
        for ($i = 0; $i < count($this->certificates); $i++) {
            $certificate = $this->certificates[$i];
            if (!$certificate->isSelfSigned()) {
                $this->fetchFor($certificate, $preferOcsp, $result);
            }
        }

        return $result;
    }

    /**
     * Make sure that the revocation status of whole certificate chains is known.
     *
     * Follows each chain up to a self-signed or explicitly trusted certificate
     * and fetches what is missing. This only collects data: it does not say that
     * the end of the chain deserves trust.
     *
     * @param array<int, Certificate> $certificates Certificates to start from
     *
     * @throws SignatureException if a chain is incomplete, a status cannot be
     *                            determined or a certificate is revoked
     */
    public function collect(array $certificates): void
    {
        $now = new \DateTimeImmutable();
        $done = [];
        foreach ($certificates as $certificate) {
            $this->addCertificate($certificate);
        }

        while (($certificate = array_shift($certificates)) !== null) {
            $path = CertificatePath::find($certificate, $this->getChainEnds(), $this->certificates, $now);
            foreach (array_slice($path, 0, -1) as $member) {
                if (isset($done[$member->getFingerprint()])) {
                    continue;
                }
                $done[$member->getFingerprint()] = true;
                if (count($done) > self::MAX_CERTIFICATES) {
                    throw new SignatureException('Too many certificates to check');
                }

                $status = $this->findStatus($member, $now);
                $result = ['ocsp' => 0, 'crl' => 0, 'errors' => []];
                if ($status->status === self::CERT_UNKNOWN) {
                    $this->fetchFor($member, true, $result);
                    $status = $this->findStatus($member, $now);
                }
                if ($status->status === self::CERT_REVOKED) {
                    throw new CertificateRevokedException(
                        "Certificate \"{$member->getSubjectName()}\": {$status->message}",
                    );
                }
                if ($status->status === self::CERT_UNKNOWN) {
                    throw new SignatureException(
                        "No revocation status for certificate \"{$member->getSubjectName()}\": "
                        . implode('; ', [...$result['errors'], $status->message]),
                    );
                }
                if ($status->responder !== null && !$status->responder->hasOcspNoCheck()) {
                    $certificates[] = $status->responder;
                }
            }
        }
    }

    /**
     * Get OCSP response for a certificate.
     */
    public function getOcspResponse(Certificate $cert): ?string
    {
        $issuer = $this->findIssuer($cert);
        if ($issuer === null) {
            return null;
        }
        foreach ($this->ocspResponses as $response) {
            try {
                if (OcspResponse::fromDer($response)->getStatus($cert, $issuer) !== null) {
                    return $response;
                }
            } catch (SignatureException) {
                continue;
            }
        }

        return null;
    }

    /**
     * Get all OCSP responses.
     *
     * @return array<string, string>
     */
    public function getOcspResponses(): array
    {
        return $this->ocspResponses;
    }

    /**
     * Get all CRLs.
     *
     * @return array<string, string>
     */
    public function getCrls(): array
    {
        return $this->crls;
    }

    /**
     * Build Document Security Store (DSS) data.
     *
     * @param string|null $signatureHash Binary SHA-1 hash of the signature's /Contents value (for VRI)
     * @return array{
     *     Certs: array<int, string>,
     *     OCSPs: array<int, string>,
     *     CRLs: array<int, string>,
     *     VRI: array<string, array{Certs: array<int, int>, OCSPs: array<int, int>, CRLs: array<int, int>}>
     * }
     */
    public function buildDss(?string $signatureHash = null): array
    {
        $certs = [];
        $ocsps = array_values($this->ocspResponses);
        $crls = array_values($this->crls);

        // Get DER-encoded certificates
        foreach ($this->certificates as $cert) {
            $certs[] = $cert->getDer();
        }

        $dss = [
            'Certs' => $certs,
            'OCSPs' => $ocsps,
            'CRLs' => $crls,
            'VRI' => [],
        ];

        // Build VRI entry if signature hash provided
        if ($signatureHash !== null) {
            $vriKey = strtoupper(bin2hex($signatureHash));
            $dss['VRI'][$vriKey] = [
                'Certs' => array_keys($certs),
                'OCSPs' => array_keys($ocsps),
                'CRLs' => array_keys($crls),
            ];
        }

        return $dss;
    }

    /**
     * Check certificate revocation status with the data that is available.
     *
     * Nothing is fetched. The status is CERT_GOOD only if a response or list that
     * was signed by the CA, or a responder it authorized, says so and is current.
     *
     * @param \DateTimeInterface|null $at Time for which the status is wanted, now by default
     *
     * @return array{status: int, message: string, revokedAt: \DateTimeImmutable|null}
     */
    public function checkRevocation(Certificate $cert, ?\DateTimeInterface $at = null): array
    {
        $status = $this->findStatus($cert, $at ?? new \DateTimeImmutable());

        return ['status' => $status->status, 'message' => $status->message, 'revokedAt' => $status->revokedAt];
    }

    /**
     * Find the status of a certificate. A revocation outweighs everything else.
     */
    private function findStatus(Certificate $certificate, \DateTimeInterface $at, bool $checkResponder = true): RevocationStatus
    {
        $now = new \DateTimeImmutable();
        $issuer = $this->findIssuer($certificate);
        if ($issuer === null) {
            return new RevocationStatus(self::CERT_UNKNOWN, 'The certificate of the issuer is missing', $now);
        }

        $messages = [];
        $good = null;
        foreach ($this->readSources($certificate, $issuer, $messages) as $status) {
            if ($status->thisUpdate->getTimestamp() > $now->getTimestamp() + self::CLOCK_SKEW) {
                $messages[] = 'Revocation data is dated in the future';
                continue;
            }
            if ($checkResponder && $status->responder !== null && !$status->responder->hasOcspNoCheck()
                && $this->findStatus($status->responder, $at, false)->status === self::CERT_REVOKED) {
                $messages[] = 'The certificate of the OCSP responder is revoked';
                continue;
            }
            if ($status->status === self::CERT_REVOKED && $status->revokedAt !== null && $status->revokedAt <= $at) {
                return $status;
            }

            // Newer data is as good as data from the requested time.
            $validUntil = $status->nextUpdate?->getTimestamp()
                ?? $status->thisUpdate->getTimestamp() + self::DEFAULT_LIFETIME;
            if ($validUntil + self::CLOCK_SKEW < $at->getTimestamp()) {
                $messages[] = 'Revocation data is out of date';
                continue;
            }
            if ($status->status === self::CERT_UNKNOWN) {
                $messages[] = $status->message;
                continue;
            }
            $good ??= $status->status === self::CERT_GOOD ? $status : new RevocationStatus(
                self::CERT_GOOD,
                'Certificate was only revoked later, on ' . $status->revokedAt?->format(DATE_ATOM),
                $status->thisUpdate,
                $status->nextUpdate,
                $status->revokedAt,
                $status->responder,
            );
        }

        return $good ?? new RevocationStatus(
            self::CERT_UNKNOWN,
            $messages === [] ? 'No validation data available' : implode('; ', array_unique($messages)),
            $now,
        );
    }

    /**
     * Read everything that is known about a certificate.
     *
     * @param list<string> $messages Receives the reasons why data was not usable
     *
     * @return \Generator<int, RevocationStatus>
     */
    private function readSources(Certificate $certificate, Certificate $issuer, array &$messages): \Generator
    {
        foreach ($this->ocspResponses as $response) {
            try {
                $status = OcspResponse::fromDer($response)->getStatus($certificate, $issuer);
            } catch (SignatureException $e) {
                $messages[] = $e->getMessage();
                continue;
            }
            if ($status !== null) {
                yield $status;
            }
        }

        foreach ($this->crls as $key => $list) {
            try {
                $this->parsedLists[$key] ??= RevocationList::fromDer($list);
                $status = $this->parsedLists[$key]->getStatus($certificate, $issuer);
            } catch (SignatureException $e) {
                $messages[] = $e->getMessage();
                continue;
            }
            if ($status !== null) {
                yield $status;
            }
        }
    }

    /**
     * Fetch data for one certificate until its status is known.
     *
     * @param array{ocsp: int, crl: int, errors: array<int, string>} $result
     */
    private function fetchFor(Certificate $certificate, bool $preferOcsp, array &$result): void
    {
        $name = $certificate->getSubjectName();
        $issuer = $this->findIssuer($certificate);
        if ($issuer === null) {
            $result['errors'][] = "The certificate of the issuer of $name is missing";
            return;
        }

        $sources = [];
        $ocspUrl = $certificate->getOcspUrl();
        if ($this->checkOcsp && $ocspUrl !== null) {
            $sources[] = ['ocsp', $ocspUrl];
        }
        foreach ($this->checkCrl ? $certificate->getCrlUrls() : [] as $url) {
            $sources[] = ['crl', $url];
        }
        if (!$preferOcsp && ($sources[0][0] ?? '') === 'ocsp') {
            $sources[] = array_shift($sources);
        }
        if ($sources === []) {
            $result['errors'][] = "Certificate $name names no source of revocation data";
        }

        foreach ($sources as [$type, $url]) {
            try {
                if ($type === 'ocsp') {
                    $status = $this->fetchOcspResponse($certificate, $issuer, $url);
                    $responder = $status->responder;
                    if ($responder !== null && count($this->certificates) < self::MAX_CERTIFICATES) {
                        $this->addCertificate($responder);
                    }
                } else {
                    if (isset($this->crls[$url])
                        && $this->findStatus($certificate, new \DateTimeImmutable())->status !== self::CERT_UNKNOWN) {
                        return;
                    }
                    $status = $this->fetchCrl($certificate, $issuer, $url);
                }
                $result[$type]++;
                if ($status->status !== self::CERT_UNKNOWN) {
                    return;
                }
                $result['errors'][] = strtoupper($type) . " for $name: {$status->message}";
            } catch (SignatureException|\InvalidArgumentException $e) {
                $result['errors'][] = strtoupper($type) . " error for $name: {$e->getMessage()}";
            }
        }
    }

    /**
     * Fetch OCSP response from responder and check it.
     */
    private function fetchOcspResponse(Certificate $cert, Certificate $issuer, string $ocspUrl): RevocationStatus
    {
        $nonce = random_bytes(16);
        $der = $this->getHttpClient()->request(
            'POST',
            $ocspUrl,
            ['Content-Type' => 'application/ocsp-request', 'Accept' => 'application/ocsp-response'],
            OcspResponse::buildRequest($cert, $issuer, $nonce),
            $this->timeout,
            self::MAX_OCSP_SIZE,
        );

        $response = OcspResponse::fromDer($der);
        if (!$response->matchesNonce($nonce)) {
            throw new SignatureException('The response does not answer this request: wrong nonce');
        }
        $status = $response->getStatus($cert, $issuer)
            ?? throw new SignatureException('The response is about another certificate');
        $this->ocspResponses[$cert->getFingerprint('sha1')] = $der;

        return $status;
    }

    /**
     * Fetch CRL from distribution point and check it.
     */
    private function fetchCrl(Certificate $cert, Certificate $issuer, string $url): RevocationStatus
    {
        $crl = $this->getHttpClient()->request('GET', $url, [], '', $this->timeout, $this->maxCrlSize);

        $status = RevocationList::fromDer($crl)->getStatus($cert, $issuer)
            ?? throw new SignatureException('The list does not cover the certificate');
        $this->crls[$url] = $crl;
        unset($this->parsedLists[$url]);

        return $status;
    }

    private function getHttpClient(): HttpClient
    {
        return $this->httpClient ??= new CurlHttpClient();
    }

    /**
     * Find issuer certificate by name and signature.
     */
    private function findIssuer(Certificate $cert): ?Certificate
    {
        foreach ($this->certificates as $candidate) {
            if ($cert->isIssuedBy($candidate) && ($candidate->isCertificateAuthority() || $candidate->equals($cert))) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Get the certificates at which a chain may end.
     *
     * @return array<int, Certificate>
     */
    private function getChainEnds(): array
    {
        return [
            ...$this->trustedCertificates,
            ...array_filter($this->certificates, static fn(Certificate $cert): bool => $cert->isSelfSigned()),
        ];
    }

    /**
     * Clear all validation data.
     */
    public function clear(): self
    {
        $this->certificates = [];
        $this->trustedCertificates = [];
        $this->ocspResponses = [];
        $this->crls = [];
        $this->parsedLists = [];
        return $this;
    }

    /**
     * Check if any validation data is available.
     */
    public function hasValidationData(): bool
    {
        return !empty($this->ocspResponses) || !empty($this->crls);
    }
}
