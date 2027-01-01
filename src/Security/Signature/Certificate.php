<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;

/**
 * X.509 Certificate handling for PDF digital signatures.
 *
 * @example
 * ```php
 * $cert = Certificate::fromFile('certificate.pem');
 * echo $cert->getSubjectName();
 * echo $cert->getIssuerName();
 *
 * // Check validity
 * if ($cert->isValid()) {
 *     echo "Certificate is valid";
 * }
 * ```
 */
final class Certificate
{
    public const EKU_TIMESTAMPING = '1.3.6.1.5.5.7.3.8';
    public const EKU_OCSP_SIGNING = '1.3.6.1.5.5.7.3.9';

    /** Extended key usages that suit signatures of documents */
    public const DOCUMENT_SIGNING_PURPOSES = [
        '1.3.6.1.5.5.7.3.36', // documentSigning (RFC 9336)
        '1.3.6.1.5.5.7.3.4', // emailProtection
        '2.5.29.37.0', // anyExtendedKeyUsage
        '1.2.840.113583.1.1.5', // Adobe authentic documents
        '1.3.6.1.4.1.311.10.3.12', // Microsoft document signing
    ];

    private const EXTENSION_BASIC_CONSTRAINTS = '2.5.29.19';
    private const EXTENSION_KEY_USAGE = '2.5.29.15';
    private const EXTENSION_EXTENDED_KEY_USAGE = '2.5.29.37';
    private const EXTENSION_SUBJECT_KEY_ID = '2.5.29.14';
    private const EXTENSION_NO_CHECK = '1.3.6.1.5.5.7.48.1.5';

    private const MAX_EXTENSIONS = 100;

    private string $pemContent;
    private string $derContent;

    /** @var array<string, mixed> */
    private array $parsed = [];

    private string $subjectName = '';
    private string $issuerName = '';
    private string $serialNumber = '';
    private ?\DateTimeImmutable $validFrom = null;
    private ?\DateTimeImmutable $validTo = null;

    /** @var array<int, string> */
    private array $keyUsage = [];

    private ?string $ocspUrl = null;

    private string $serialNumberDer = '';
    private string $issuerDer = '';
    private string $subjectDer = '';
    private string $publicKeyInfo = '';
    private string $signedPart = '';
    private string $signatureAlgorithm = '';
    private string $signature = '';

    /** @var array<string, array{critical: bool, value: string}> */
    private array $extensions = [];

    /** @var array<int, string> */
    private array $crlUrls = [];

    private function __construct(string $pemContent)
    {
        $this->pemContent = $pemContent;
        $this->derContent = $this->pemToDer($pemContent);
        $this->parse();
        $this->parseStructure();
    }

    /**
     * Create from PEM-encoded certificate string.
     */
    public static function fromPem(string $pem): self
    {
        if (!str_contains($pem, '-----BEGIN CERTIFICATE-----')) {
            throw new \InvalidArgumentException('Invalid PEM certificate format');
        }
        return new self($pem);
    }

    /**
     * Read all certificates of a PEM file, in order.
     *
     * @return non-empty-list<self>
     */
    public static function listFromPem(string $pem): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $matches);
        $certificates = array_map(static fn(string $block): self => new self("$block\n"), $matches[0]);

        return $certificates !== []
            ? $certificates
            : throw new \InvalidArgumentException('Invalid PEM certificate format');
    }

    /**
     * Create from DER-encoded certificate bytes.
     */
    public static function fromDer(string $der): self
    {
        $pem = "-----BEGIN CERTIFICATE-----\n";
        $pem .= chunk_split(base64_encode($der), 64, "\n");
        $pem .= "-----END CERTIFICATE-----\n";
        return new self($pem);
    }

    /**
     * Create from file path.
     */
    public static function fromFile(string $filePath): self
    {
        $path = $filePath;
        if (str_starts_with($filePath, 'file://')) {
            $path = substr($filePath, 7);
        }

        if (!file_exists($path)) {
            throw new \InvalidArgumentException("Certificate file not found: $path");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("Could not read certificate file: $path");
        }

        // Detect format
        if (str_contains($content, '-----BEGIN CERTIFICATE-----')) {
            return self::fromPem($content);
        }

        // Assume DER format
        return self::fromDer($content);
    }

    /**
     * Get PEM-encoded certificate.
     */
    public function getPem(): string
    {
        return $this->pemContent;
    }

    /**
     * Get DER-encoded certificate.
     */
    public function getDer(): string
    {
        return $this->derContent;
    }

    /**
     * Get subject name (CN or full DN).
     */
    public function getSubjectName(): string
    {
        return $this->subjectName;
    }

    /**
     * Get issuer name (CN or full DN).
     */
    public function getIssuerName(): string
    {
        return $this->issuerName;
    }

    /**
     * Get serial number as hex string.
     */
    public function getSerialNumber(): string
    {
        return $this->serialNumber;
    }

    /**
     * Get serial number as bytes (DER integer).
     */
    public function getSerialNumberBytes(): string
    {
        $hex = $this->serialNumber;
        // Ensure even length for hex2bin
        if (strlen($hex) % 2 !== 0) {
            $hex = '0' . $hex;
        }
        return hex2bin($hex) ?: '';
    }

    /**
     * Get validity start date.
     */
    public function getValidFrom(): ?\DateTimeImmutable
    {
        return $this->validFrom;
    }

    /**
     * Get validity end date.
     */
    public function getValidTo(): ?\DateTimeImmutable
    {
        return $this->validTo;
    }

    /**
     * Check if certificate is currently valid.
     */
    public function isValid(?\DateTimeInterface $at = null): bool
    {
        $at = $at ?? new \DateTimeImmutable();

        if ($this->validFrom === null || $this->validTo === null) {
            return false;
        }

        return $at >= $this->validFrom && $at <= $this->validTo;
    }

    /**
     * Check if certificate is expired.
     */
    public function isExpired(?\DateTimeInterface $at = null): bool
    {
        $at = $at ?? new \DateTimeImmutable();

        if ($this->validTo === null) {
            return true;
        }

        return $at > $this->validTo;
    }

    /**
     * Check if certificate is self-signed.
     */
    public function isSelfSigned(): bool
    {
        if ($this->subjectDer !== $this->issuerDer) {
            return false;
        }

        try {
            return $this->hasSignatureOf($this);
        } catch (SignatureException) {
            // Old root certificates use SHA-1. Nobody relies on their own signature.
            return true;
        }
    }

    /**
     * Get key usage extensions.
     *
     * @return array<int, string>
     */
    public function getKeyUsage(): array
    {
        return $this->keyUsage;
    }

    /**
     * Check if certificate can be used for digital signatures.
     */
    public function canSign(): bool
    {
        return $this->allowsKeyUsage(0) || $this->allowsKeyUsage(1);
    }

    /**
     * Check if the certificate is meant for signing documents.
     *
     * The key usage has to allow signatures. If there is an extended key usage, one of
     * its purposes has to be in the list. Without it there is no such restriction.
     *
     * @param array<int, string> $purposes Object identifiers
     */
    public function canSignDocuments(array $purposes = self::DOCUMENT_SIGNING_PURPOSES): bool
    {
        $allowed = $this->getExtendedKeyUsage();

        return $this->canSign() && ($allowed === null || array_intersect($allowed, $purposes) !== []);
    }

    /**
     * Get OCSP responder URL.
     */
    public function getOcspUrl(): ?string
    {
        return $this->ocspUrl;
    }

    /**
     * Get CRL distribution point URLs.
     *
     * @return array<int, string>
     */
    public function getCrlUrls(): array
    {
        return $this->crlUrls;
    }

    /**
     * Get parsed certificate data.
     *
     * @return array<string, mixed>
     */
    public function getParsedData(): array
    {
        return $this->parsed;
    }

    /**
     * Get the hash of the DER-encoded issuer name, as used in OCSP requests.
     *
     * @param string $algorithm "sha1", "sha256", "sha384" or "sha512"
     */
    public function getIssuerNameHash(string $algorithm = 'sha1'): string
    {
        return hash($algorithm, $this->issuerDer, true);
    }

    /**
     * Get the DER-encoded issuer name, byte for byte as in the certificate.
     */
    public function getIssuerDer(): string
    {
        return $this->issuerDer;
    }

    /**
     * Get the DER-encoded subject name, byte for byte as in the certificate.
     */
    public function getSubjectDer(): string
    {
        return $this->subjectDer;
    }

    /**
     * Get the DER-encoded INTEGER with the serial number.
     */
    public function getSerialNumberDer(): string
    {
        return $this->serialNumberDer;
    }

    /**
     * Get the DER-encoded SubjectPublicKeyInfo.
     */
    public function getPublicKeyInfo(): string
    {
        return $this->publicKeyInfo;
    }

    /**
     * Get the public key bits, without algorithm and bit string header.
     *
     * Key identifiers and OCSP requests hash exactly these bytes.
     */
    public function getPublicKeyBits(): string
    {
        return Asn1Node::parse($this->publicKeyInfo)->getSequence(2)[1]->toBitString();
    }

    /**
     * Get the subject key identifier extension, if there is one.
     */
    public function getSubjectKeyIdentifier(): ?string
    {
        $value = $this->extensions[self::EXTENSION_SUBJECT_KEY_ID]['value'] ?? null;

        return $value === null ? null : Asn1Node::parse($value)->expect(Der::OCTET_STRING)->getContent();
    }

    /**
     * Check if this is a CA certificate that may issue other certificates.
     */
    public function isCertificateAuthority(): bool
    {
        $constraints = $this->getBasicConstraints();

        return $constraints !== null && $constraints['ca'] && $this->allowsKeyUsage(5);
    }

    /**
     * Get the number of intermediate certificates allowed below this CA.
     */
    public function getPathLengthConstraint(): ?int
    {
        return $this->getBasicConstraints()['pathLength'] ?? null;
    }

    /**
     * Check if the key may sign certificate revocation lists.
     */
    public function canSignCrl(): bool
    {
        return $this->allowsKeyUsage(6);
    }

    /**
     * Get the purposes of the extended key usage extension.
     *
     * @return array<int, string>|null Object identifiers; null if there is no restriction
     */
    public function getExtendedKeyUsage(): ?array
    {
        $value = $this->extensions[self::EXTENSION_EXTENDED_KEY_USAGE]['value'] ?? null;
        if ($value === null) {
            return null;
        }

        return array_map(
            static fn(Asn1Node $node): string => $node->toOid(),
            Asn1Node::parse($value)->getSequence(),
        );
    }

    /**
     * Check if the certificate may be used for timestamps (RFC 3161, 2.3).
     */
    public function canTimestamp(): bool
    {
        return $this->getExtendedKeyUsage() === [self::EKU_TIMESTAMPING]
            && $this->extensions[self::EXTENSION_EXTENDED_KEY_USAGE]['critical']
            && $this->canSign();
    }

    /**
     * Check if an OCSP responder certificate says that it need not be checked itself.
     */
    public function hasOcspNoCheck(): bool
    {
        return isset($this->extensions[self::EXTENSION_NO_CHECK]);
    }

    /**
     * Get the object identifiers of all critical extensions.
     *
     * @return array<int, string>
     */
    public function getCriticalExtensions(): array
    {
        return array_keys(array_filter($this->extensions, static fn(array $extension): bool => $extension['critical']));
    }

    /**
     * Check if there is an extension with this object identifier.
     */
    public function hasExtension(string $oid): bool
    {
        return isset($this->extensions[$oid]);
    }

    /**
     * Convert PEM to DER.
     */
    private function pemToDer(string $pem): string
    {
        // A file may hold a whole chain; the first certificate counts.
        $pattern = '/-----BEGIN CERTIFICATE-----(.*?)-----END CERTIFICATE-----/s';
        $pem = preg_match($pattern, $pem, $match) === 1 ? (string) preg_replace('/\s+/', '', $match[1]) : '';

        $der = base64_decode($pem, true);
        if ($der === false || $der === '') {
            throw new \InvalidArgumentException('Invalid certificate encoding');
        }

        return $der;
    }

    /**
     * Parse certificate using OpenSSL.
     */
    private function parse(): void
    {
        $cert = @openssl_x509_read($this->pemContent);
        if ($cert === false) {
            throw new \InvalidArgumentException('Could not parse certificate');
        }

        $parsed = @openssl_x509_parse($cert);
        if ($parsed === false) {
            throw new \InvalidArgumentException('Could not parse certificate data');
        }

        $this->parsed = $parsed;

        // Extract subject name
        $subject = $parsed['subject'] ?? [];
        $this->subjectName = $this->extractCommonName($subject);

        // Extract issuer name
        $issuer = $parsed['issuer'] ?? [];
        $this->issuerName = $this->extractCommonName($issuer);

        // Extract serial number
        $this->serialNumber = $parsed['serialNumberHex'] ?? '';

        // Extract validity dates
        if (isset($parsed['validFrom_time_t'])) {
            $this->validFrom = (new \DateTimeImmutable())->setTimestamp($parsed['validFrom_time_t']);
        }
        if (isset($parsed['validTo_time_t'])) {
            $this->validTo = (new \DateTimeImmutable())->setTimestamp($parsed['validTo_time_t']);
        }

        // Extract key usage
        $this->parseKeyUsage($parsed);

        // Extract OCSP URL
        $this->parseOcspUrl($parsed);

        // Extract CRL URLs
        $this->parseCrlUrls($parsed);
    }

    /**
     * Extract common name from subject/issuer array.
     *
     * @param array<mixed> $dn
     */
    private function extractCommonName(array $dn): string
    {
        if (isset($dn['CN'])) {
            $names = array_filter((array) $dn['CN'], is_string(...));
            if ($names !== []) {
                return reset($names);
            }
        }

        // Build DN string
        return $this->dnToString($dn);
    }

    /**
     * Convert DN array to string.
     *
     * @param array<mixed> $dn
     */
    private function dnToString(array $dn): string
    {
        $parts = [];
        foreach ($dn as $key => $value) {
            foreach (array_filter((array) $value, is_string(...)) as $text) {
                $parts[] = "$key=$text";
            }
        }
        return implode(', ', $parts);
    }

    /**
     * Get an extension in the text form of OpenSSL.
     *
     * @param array<mixed> $parsed
     */
    private static function getExtensionText(array $parsed, string $name): ?string
    {
        $extensions = $parsed['extensions'] ?? null;
        $text = is_array($extensions) ? $extensions[$name] ?? null : null;

        return is_string($text) ? $text : null;
    }

    /**
     * Parse key usage from certificate extensions.
     *
     * @param array<mixed> $parsed
     */
    private function parseKeyUsage(array $parsed): void
    {
        $usage = self::getExtensionText($parsed, 'keyUsage');

        if ($usage !== null) {
            $this->keyUsage = array_map('trim', explode(',', $usage));
        }
    }

    /**
     * Parse OCSP URL from Authority Information Access.
     *
     * @param array<mixed> $parsed
     */
    private function parseOcspUrl(array $parsed): void
    {
        $aia = self::getExtensionText($parsed, 'authorityInfoAccess');

        if ($aia !== null) {
            // Look for OCSP URL
            if (preg_match('/OCSP\s*-\s*URI:(\S+)/i', $aia, $matches)) {
                $this->ocspUrl = $matches[1];
            }
        }
    }

    /**
     * Parse CRL distribution points.
     *
     * @param array<mixed> $parsed
     */
    private function parseCrlUrls(array $parsed): void
    {
        $cdp = self::getExtensionText($parsed, 'crlDistributionPoints');

        if ($cdp !== null) {
            // Extract URLs
            if (preg_match_all('/URI:(\S+)/i', $cdp, $matches)) {
                $this->crlUrls = $matches[1];
            }
        }
    }

    /**
     * Verify this certificate was issued by the given issuer certificate.
     *
     * Compares the names and verifies the signature. Validity periods and the
     * rights of the issuer are not checked, see CertificatePath for that.
     */
    public function isIssuedBy(Certificate $issuer): bool
    {
        if ($this->issuerDer !== $issuer->subjectDer) {
            return false;
        }

        try {
            return $this->hasSignatureOf($issuer);
        } catch (SignatureException) {
            return false;
        }
    }

    /**
     * @throws SignatureException if the algorithm is not supported
     */
    private function hasSignatureOf(Certificate $issuer): bool
    {
        return SignatureAlgorithms::verify(
            $this->signedPart,
            $this->signature,
            $this->signatureAlgorithm,
            $issuer->publicKeyInfo,
        );
    }

    /**
     * Check if both objects hold the same certificate.
     */
    public function equals(Certificate $other): bool
    {
        return $this->derContent === $other->derContent;
    }

    /**
     * Read the parts that are needed byte for byte (RFC 5280, 4.1).
     */
    private function parseStructure(): void
    {
        $certificate = Asn1Node::parse($this->derContent)->getSequence(3);
        $fields = $certificate[0]->getSequence(6);
        if ($fields[0]->isContext(0)) {
            array_shift($fields);
        }
        if (count($fields) < 6) {
            throw new \InvalidArgumentException('Invalid certificate structure');
        }

        $this->signedPart = $certificate[0]->getDer();
        $this->signatureAlgorithm = $certificate[1]->getDer();
        $this->signature = $certificate[2]->toBitString();
        if ($fields[1]->getDer() !== $this->signatureAlgorithm) {
            throw new \InvalidArgumentException('The certificate names two different signature algorithms');
        }

        $this->serialNumberDer = $fields[0]->expect(Der::INTEGER)->getDer();
        $this->issuerDer = $fields[2]->getDer();
        $this->subjectDer = $fields[4]->getDer();
        $this->publicKeyInfo = $fields[5]->getDer();

        foreach (array_slice($fields, 6) as $field) {
            if ($field->isContext(3)) {
                $this->extensions = self::parseExtensions($field->getOnlyChild());
            }
        }
    }

    /**
     * Read an Extensions element.
     *
     * @internal
     *
     * @return array<string, array{critical: bool, value: string}> By object identifier
     */
    public static function parseExtensions(Asn1Node $node): array
    {
        $extensions = [];
        $entries = $node->getSequence();
        if (count($entries) > self::MAX_EXTENSIONS) {
            throw new SignatureException('Too many extensions');
        }
        foreach ($entries as $entry) {
            $parts = $entry->getSequence(2);
            $oid = $parts[0]->toOid();
            if (isset($extensions[$oid])) {
                throw new SignatureException("Extension $oid is present twice");
            }
            $extensions[$oid] = [
                'critical' => count($parts) > 2 && $parts[1]->toBoolean(),
                'value' => $parts[count($parts) - 1]->expect(Der::OCTET_STRING)->getContent(),
            ];
        }

        return $extensions;
    }

    /**
     * @return array{ca: bool, pathLength: int|null}|null
     */
    private function getBasicConstraints(): ?array
    {
        $value = $this->extensions[self::EXTENSION_BASIC_CONSTRAINTS]['value'] ?? null;
        if ($value === null) {
            return null;
        }

        $fields = Asn1Node::parse($value)->expect(Der::SEQUENCE)->getChildren();
        $first = $fields[0] ?? null;

        return [
            'ca' => $first?->getTag() === Der::BOOLEAN && $first->toBoolean(),
            'pathLength' => ($fields[1] ?? null)?->toInteger(),
        ];
    }

    /**
     * Check one bit of the key usage extension. Without it everything is allowed.
     */
    private function allowsKeyUsage(int $bit): bool
    {
        $value = $this->extensions[self::EXTENSION_KEY_USAGE]['value'] ?? null;
        if ($value === null) {
            return true;
        }

        $bytes = Asn1Node::parse($value)->expect(Der::BIT_STRING)->getContent();
        $byte = $bytes[1 + intdiv($bit, 8)] ?? "\x00";

        return (ord($byte) & (0x80 >> ($bit % 8))) !== 0;
    }

    /**
     * Get certificate fingerprint.
     */
    public function getFingerprint(string $algorithm = 'sha256'): string
    {
        return hash($algorithm, $this->derContent);
    }
}
