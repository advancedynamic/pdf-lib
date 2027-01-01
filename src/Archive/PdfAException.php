<?php

declare(strict_types=1);

namespace PdfLib\Archive;

use PdfLib\Exception\WriteException;

/**
 * Thrown when a document contains something that PDF/A does not allow.
 */
final class PdfAException extends WriteException {}
