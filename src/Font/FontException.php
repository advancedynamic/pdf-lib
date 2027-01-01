<?php

declare(strict_types=1);

namespace PdfLib\Font;

/**
 * Thrown for font files that are damaged, not supported or not embeddable.
 */
class FontException extends \InvalidArgumentException {}
