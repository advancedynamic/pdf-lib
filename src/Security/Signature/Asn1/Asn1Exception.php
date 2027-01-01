<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Asn1;

use PdfLib\Security\Signature\SignatureException;

/**
 * Thrown for malformed or unsupported ASN.1 data.
 */
final class Asn1Exception extends SignatureException {}
