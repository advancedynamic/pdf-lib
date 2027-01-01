<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Asn1;

/**
 * Encodes ASN.1 values in DER.
 *
 * @internal
 */
final class Der
{
    public const BOOLEAN = 0x01;
    public const INTEGER = 0x02;
    public const BIT_STRING = 0x03;
    public const OCTET_STRING = 0x04;
    public const NULL = 0x05;
    public const OID = 0x06;
    public const ENUMERATED = 0x0A;
    public const UTC_TIME = 0x17;
    public const GENERALIZED_TIME = 0x18;
    public const SEQUENCE = 0x30;
    public const SET = 0x31;

    /**
     * Encode tag, length and content.
     */
    public static function encode(int $tag, string $content): string
    {
        return chr($tag) . self::length(strlen($content)) . $content;
    }

    public static function sequence(string ...$items): string
    {
        return self::encode(self::SEQUENCE, implode('', $items));
    }

    /**
     * Encode a SET OF: DER wants the encoded elements in ascending order.
     *
     * @param list<string> $items
     */
    public static function setOf(array $items, int $tag = self::SET): string
    {
        sort($items, SORT_STRING);

        return self::encode($tag, implode('', $items));
    }

    /**
     * Encode a constructed context-specific element, [n].
     */
    public static function context(int $number, string $content): string
    {
        return self::encode(0xA0 | $number, $content);
    }

    public static function octetString(string $bytes): string
    {
        return self::encode(self::OCTET_STRING, $bytes);
    }

    public static function null(): string
    {
        return "\x05\x00";
    }

    public static function boolean(bool $value): string
    {
        return self::encode(self::BOOLEAN, $value ? "\xFF" : "\x00");
    }

    /**
     * Encode a non-negative integer given as big-endian bytes.
     */
    public static function unsignedInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) >= 0x80) {
            $bytes = "\x00" . $bytes;
        }

        return self::encode(self::INTEGER, $bytes);
    }

    public static function integer(int $value): string
    {
        if ($value < 0) {
            throw new \InvalidArgumentException('Negative integers are not supported');
        }

        return self::unsignedInteger(pack('J', $value));
    }

    /**
     * Encode an object identifier in dotted notation.
     */
    public static function oid(string $oid): string
    {
        if (preg_match('/^[0-2](\.(0|[1-9]\d{0,17}))+$/D', $oid) !== 1) {
            throw new \InvalidArgumentException("Invalid object identifier: $oid");
        }

        $parts = array_map(intval(...), explode('.', $oid));
        $first = array_shift($parts) * 40 + array_shift($parts);
        $bytes = '';
        foreach ([$first, ...$parts] as $part) {
            $encoded = chr($part & 0x7F);
            while (($part >>= 7) > 0) {
                $encoded = chr(0x80 | ($part & 0x7F)) . $encoded;
            }
            $bytes .= $encoded;
        }

        return self::encode(self::OID, $bytes);
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
