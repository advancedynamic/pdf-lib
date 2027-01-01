<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Revocation;

use PdfLib\Security\Signature\Certificate;

/**
 * What a verified OCSP response or revocation list says about a certificate.
 *
 * @internal
 */
final class RevocationStatus
{
    /**
     * @param int $status One of the LtvValidator::CERT_* constants
     * @param Certificate|null $responder Separate certificate that signed the information
     */
    public function __construct(
        public readonly int $status,
        public readonly string $message,
        public readonly \DateTimeImmutable $thisUpdate,
        public readonly ?\DateTimeImmutable $nextUpdate = null,
        public readonly ?\DateTimeImmutable $revokedAt = null,
        public readonly ?Certificate $responder = null,
    ) {}
}
