<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

/**
 * Thrown when a document cannot be signed, timestamped or verified.
 */
class SignatureException extends \RuntimeException {}
