<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

/**
 * Thrown when validation data shows that a certificate has been revoked.
 */
final class CertificateRevokedException extends SignatureException {}
