<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Thrown when a document cannot be converted, or exceeds a limit that protects
 * the converters against hostile input.
 */
class ConversionException extends \RuntimeException {}
