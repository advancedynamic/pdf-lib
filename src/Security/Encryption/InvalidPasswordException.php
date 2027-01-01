<?php

declare(strict_types=1);

namespace PdfLib\Security\Encryption;

use PdfLib\Exception\ParseException;

/**
 * Exception thrown when an encrypted document cannot be opened with the given password.
 */
final class InvalidPasswordException extends ParseException
{
    public static function passwordRequired(): self
    {
        return new self('The PDF is encrypted and needs a password to open');
    }

    public static function alreadyEncrypted(): self
    {
        return new self('The PDF is encrypted already. Supply its password to replace the encryption.');
    }

    public static function wrongPassword(): self
    {
        return new self('The password is neither the user password nor the owner password of the PDF');
    }
}
