<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Cms;

use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\SignatureException;

/**
 * Adds a second signature over the signature value of the first one.
 *
 * It is stored as a countersignature in the unsigned attributes (RFC 5652, 11.4),
 * so software that does not know it can still validate the first signature.
 *
 * EXPERIMENTAL: the PDF standard does not define countersignatures with ML-DSA yet,
 * common PDF viewers cannot validate them, and the format may change.
 *
 * @experimental
 */
interface CounterSigner
{
    /**
     * Get the certificates to embed: that of the countersigner first, then its issuers.
     *
     * @return non-empty-list<Certificate>
     */
    public function getCertificates(): array;

    /**
     * Sign a signature value.
     *
     * @param string $signature Signature value of the first signature
     * @param Certificate $certificate Certificate of the first signature
     *
     * @return string DER-encoded SignerInfo
     *
     * @throws SignatureException on failure
     */
    public function counterSign(string $signature, Certificate $certificate): string;
}
