<?php

declare(strict_types=1);

namespace PdfLib\Security\Encryption;

/**
 * Key and password algorithms of the standard security handler.
 *
 * Shared by the encryption handlers and the decryptor, so that reading and
 * writing cannot drift apart. Algorithm numbers refer to ISO 32000-2, 7.6.4.
 *
 * @internal
 */
final class StandardKeyDerivation
{
    /**
     * Padding string for passwords up to revision 4.
     */
    private const PADDING = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    /**
     * Maximum password length from revision 5 on, in bytes.
     */
    private const MAX_PASSWORD_LENGTH = 127;

    /**
     * Characters of PDFDocEncoding that differ from ISO 8859-1.
     */
    private const PDF_DOC_ENCODING = [
        "\u{02D8}" => "\x18", "\u{02C7}" => "\x19", "\u{02C6}" => "\x1A", "\u{02D9}" => "\x1B",
        "\u{02DD}" => "\x1C", "\u{02DB}" => "\x1D", "\u{02DA}" => "\x1E", "\u{02DC}" => "\x1F",
        "\u{2022}" => "\x80", "\u{2020}" => "\x81", "\u{2021}" => "\x82", "\u{2026}" => "\x83",
        "\u{2014}" => "\x84", "\u{2013}" => "\x85", "\u{0192}" => "\x86", "\u{2044}" => "\x87",
        "\u{2039}" => "\x88", "\u{203A}" => "\x89", "\u{2212}" => "\x8A", "\u{2030}" => "\x8B",
        "\u{201E}" => "\x8C", "\u{201C}" => "\x8D", "\u{201D}" => "\x8E", "\u{2018}" => "\x8F",
        "\u{2019}" => "\x90", "\u{201A}" => "\x91", "\u{2122}" => "\x92", "\u{FB01}" => "\x93",
        "\u{FB02}" => "\x94", "\u{0141}" => "\x95", "\u{0152}" => "\x96", "\u{0160}" => "\x97",
        "\u{0178}" => "\x98", "\u{017D}" => "\x99", "\u{0131}" => "\x9A", "\u{0142}" => "\x9B",
        "\u{0153}" => "\x9C", "\u{0161}" => "\x9D", "\u{017E}" => "\x9E", "\u{20AC}" => "\xA0",
    ];

    private function __construct() {}

    /**
     * Get the bytes that stand for a UTF-8 password, the standard form first.
     *
     * Up to revision 4 passwords are in PDFDocEncoding, later ones in UTF-8
     * prepared with SASLprep. Not all producers do that, so the unchanged bytes
     * follow as a second candidate for reading.
     *
     * @return non-empty-list<string>
     */
    public static function encodePassword(string $password, int $revision): array
    {
        if (preg_match('/[^ -~]/', $password) !== 1) {
            return [$password];
        }

        $encoded = $revision <= 4 ? self::toPdfDocEncoding($password) : self::saslPrep($password);

        return $encoded === null || $encoded === $password ? [$password] : [$encoded, $password];
    }

    /**
     * Get the standard form of a UTF-8 password for a new document.
     *
     * @throws \InvalidArgumentException if the password cannot be expressed
     */
    public static function encodeNewPassword(string $password, int $revision): string
    {
        $encoded = $revision <= 4 ? self::toPdfDocEncoding($password) : self::saslPrep($password);

        return $encoded ?? throw new \InvalidArgumentException(
            $revision <= 4
                ? 'The password has characters that only AES-256 encryption supports'
                : 'The password is not valid UTF-8',
        );
    }

    /**
     * @return string|null Null if a character is not available in PDFDocEncoding
     */
    private static function toPdfDocEncoding(string $password): ?string
    {
        $characters = preg_split('//u', $password, -1, PREG_SPLIT_NO_EMPTY);
        $result = '';

        foreach ($characters === false ? [] : $characters as $character) {
            if (strlen($character) === 1) {
                $result .= $character;
            } elseif (isset(self::PDF_DOC_ENCODING[$character])) {
                $result .= self::PDF_DOC_ENCODING[$character];
            } elseif (strlen($character) === 2 && ($character[0] === "\xC2" || $character[0] === "\xC3")) {
                $code = ((ord($character[0]) & 0x1F) << 6) | (ord($character[1]) & 0x3F);
                if ($code <= 0xA0 || $code === 0xAD) {
                    return null;
                }
                $result .= chr($code);
            } else {
                return null;
            }
        }

        return $characters === false ? null : $result;
    }

    /**
     * Apply the mapping and normalization steps of SASLprep (RFC 4013).
     *
     * @return string|null Null if the password is not valid UTF-8
     */
    private static function saslPrep(string $password): ?string
    {
        $mapped = preg_replace(
            [
                '/[\x{00AD}\x{034F}\x{1806}\x{180B}-\x{180D}\x{200B}-\x{200D}\x{2060}\x{FE00}-\x{FE0F}\x{FEFF}]/u',
                '/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u',
            ],
            ['', ' '],
            $password,
        );
        if ($mapped === null) {
            return null;
        }

        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($mapped, \Normalizer::FORM_KC);
            return is_string($normalized) ? $normalized : null;
        }

        return $mapped;
    }

    /**
     * Compute the file encryption key from the user password (algorithm 2).
     *
     * @param int $keyBytes Length of the key in bytes
     */
    public static function computeFileKey(
        string $userPassword,
        string $ownerKey,
        int $permissions,
        string $documentId,
        int $revision,
        int $keyBytes,
        bool $encryptMetadata = true,
    ): string {
        $data = self::pad($userPassword) . $ownerKey . pack('V', $permissions) . $documentId;
        if ($revision >= 4 && !$encryptMetadata) {
            $data .= "\xFF\xFF\xFF\xFF";
        }

        $hash = md5($data, true);
        if ($revision >= 3) {
            for ($i = 0; $i < 50; $i++) {
                $hash = md5(substr($hash, 0, $keyBytes), true);
            }
        }

        return substr($hash, 0, $keyBytes);
    }

    /**
     * Compute the /O value up to revision 4 (algorithm 3).
     */
    public static function computeOwnerKey(
        string $ownerPassword,
        string $userPassword,
        int $revision,
        int $keyBytes,
    ): string {
        $key = self::computeOwnerRc4Key(
            $ownerPassword === '' ? $userPassword : $ownerPassword,
            $revision,
            $keyBytes,
        );

        return self::rc4Rounds(self::pad($userPassword), $key, $revision >= 3 ? range(0, 19) : [0]);
    }

    /**
     * Recover the padded user password from /O with the owner password
     * (algorithm 7).
     */
    public static function recoverUserPassword(
        string $ownerPassword,
        string $ownerKey,
        int $revision,
        int $keyBytes,
    ): string {
        $key = self::computeOwnerRc4Key($ownerPassword, $revision, $keyBytes);

        return self::rc4Rounds($ownerKey, $key, $revision >= 3 ? range(19, 0) : [0]);
    }

    /**
     * Compute the /U value up to revision 4 (algorithms 4 and 5).
     *
     * From revision 3 on only the first 16 bytes are significant.
     */
    public static function computeUserKey(string $fileKey, string $documentId, int $revision): string
    {
        if ($revision === 2) {
            return self::rc4(self::PADDING, $fileKey);
        }

        return self::rc4Rounds(md5(self::PADDING . $documentId, true), $fileKey, range(0, 19))
            . str_repeat("\x00", 16);
    }

    /**
     * Compute the key for the strings and streams of one object (algorithm 1).
     */
    public static function computeObjectKey(string $fileKey, int $objectNumber, int $generationNumber, bool $aes): string
    {
        $hash = md5(
            $fileKey
            . substr(pack('V', $objectNumber), 0, 3)
            . substr(pack('V', $generationNumber), 0, 2)
            . ($aes ? 'sAlT' : ''),
            true,
        );

        return substr($hash, 0, min(strlen($fileKey) + 5, 16));
    }

    /**
     * Compute the password hash for revisions 5 and 6 (algorithm 2.B).
     *
     * @param string $password Password as UTF-8
     * @param string $salt Validation or key salt of 8 bytes
     * @param string $userKey The 48 bytes of /U for the owner password, else empty
     */
    public static function computeHash(string $password, string $salt, string $userKey, int $revision): string
    {
        $password = substr($password, 0, self::MAX_PASSWORD_LENGTH);
        $k = hash('sha256', $password . $salt . $userKey, true);
        if ($revision === 5) {
            return $k;
        }

        $round = 0;
        do {
            $e = openssl_encrypt(
                str_repeat($password . $k . $userKey, 64),
                'AES-128-CBC',
                substr($k, 0, 16),
                OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
                substr($k, 16, 16),
            );
            if ($e === false) {
                throw new \RuntimeException('AES-128-CBC encryption failed in hash computation');
            }

            // 256 is 1 modulo 3, so the digit sum has the same remainder as
            // the 128-bit number made of the first 16 bytes.
            $sum = 0;
            for ($i = 0; $i < 16; $i++) {
                $sum += ord($e[$i]);
            }
            $k = hash(['sha256', 'sha384', 'sha512'][$sum % 3], $e, true);
            $round++;

            // At least 64 rounds. There is no upper limit other than the one
            // that follows from the condition itself (287 rounds).
        } while ($round < 64 || ord($e[strlen($e) - 1]) > $round - 32);

        return substr($k, 0, 32);
    }

    /**
     * RC4 encryption, which is the same as decryption.
     *
     * OpenSSL 3 offers RC4 only through its legacy provider.
     */
    public static function rc4(string $data, string $key): string
    {
        $keyLength = strlen($key);
        if ($keyLength === 0) {
            throw new \InvalidArgumentException('RC4 key must not be empty');
        }

        $s = range(0, 255);
        $j = 0;
        for ($i = 0; $i < 256; $i++) {
            $value = $s[$i];
            $j = ($j + $value + ord($key[$i % $keyLength])) & 0xFF;
            $s[$i] = $s[$j];
            $s[$j] = $value;
        }

        $keystream = '';
        $i = 0;
        $j = 0;
        for ($k = strlen($data); $k > 0; $k--) {
            $i = ($i + 1) & 0xFF;
            $a = $s[$i];
            $j = ($j + $a) & 0xFF;
            $b = $s[$j];
            $s[$i] = $b;
            $s[$j] = $a;
            $keystream .= chr($s[($a + $b) & 0xFF]);
        }

        return $data ^ $keystream;
    }

    private static function pad(string $password): string
    {
        return substr($password . self::PADDING, 0, 32);
    }

    private static function computeOwnerRc4Key(string $ownerPassword, int $revision, int $keyBytes): string
    {
        $hash = md5(self::pad($ownerPassword), true);
        if ($revision >= 3) {
            for ($i = 0; $i < 50; $i++) {
                $hash = md5($hash, true);
            }
        }

        return substr($hash, 0, $keyBytes);
    }

    /**
     * Apply RC4 repeatedly, with every key byte XORed with the round number.
     *
     * @param array<int, int> $rounds
     */
    private static function rc4Rounds(string $data, string $key, array $rounds): string
    {
        foreach ($rounds as $round) {
            $data = self::rc4($data, $key ^ str_repeat(chr($round), strlen($key)));
        }

        return $data;
    }
}
