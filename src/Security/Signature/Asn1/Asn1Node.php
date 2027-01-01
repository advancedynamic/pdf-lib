<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Asn1;

/**
 * Read access to one DER element of untrusted data.
 *
 * Children are parsed on demand and share the underlying string, so even long
 * revocation lists can be read with iterate() in little memory. Every length is
 * checked against the enclosing element. The indefinite length form is rejected.
 *
 * @internal
 */
final class Asn1Node
{
    private const MAX_CHILDREN = 10000;

    private function __construct(
        private readonly string $data,
        private readonly int $start,
        private readonly int $contentStart,
        private readonly int $end,
        private readonly int $tag,
    ) {}

    /**
     * Parse a string that holds exactly one element.
     */
    public static function parse(string $der): self
    {
        $node = self::parsePrefix($der);
        if ($node->end !== strlen($der)) {
            throw new Asn1Exception('Unexpected data after an ASN.1 element');
        }

        return $node;
    }

    /**
     * Parse the element at the start of a string that may be longer.
     */
    public static function parsePrefix(string $der): self
    {
        return self::at($der, 0, strlen($der));
    }

    private static function at(string $data, int $start, int $limit): self
    {
        if ($start + 2 > $limit) {
            throw new Asn1Exception('Unexpected end of ASN.1 data');
        }

        $tag = ord($data[$start]);
        if (($tag & 0x1F) === 0x1F) {
            throw new Asn1Exception('Multi-byte ASN.1 tags are not supported');
        }

        $length = ord($data[$start + 1]);
        $contentStart = $start + 2;
        if ($length === 0x80) {
            throw new Asn1Exception('ASN.1 data with indefinite length is not supported');
        }
        if ($length > 0x80) {
            $count = $length & 0x7F;
            if ($count > 4 || $contentStart + $count > $limit) {
                throw new Asn1Exception('Invalid ASN.1 length');
            }
            $length = 0;
            for ($i = 0; $i < $count; $i++) {
                $length = ($length << 8) | ord($data[$contentStart++]);
            }
        }

        if ($length > $limit - $contentStart) {
            throw new Asn1Exception('ASN.1 element is longer than the data');
        }

        return new self($data, $start, $contentStart, $contentStart + $length, $tag);
    }

    public function getTag(): int
    {
        return $this->tag;
    }

    /**
     * Get the complete encoding, byte for byte as in the source.
     */
    public function getDer(): string
    {
        return substr($this->data, $this->start, $this->end - $this->start);
    }

    public function getContent(): string
    {
        return substr($this->data, $this->contentStart, $this->end - $this->contentStart);
    }

    public function getLength(): int
    {
        return $this->end - $this->start;
    }

    /**
     * Check for context-specific tag [n], primitive or constructed.
     */
    public function isContext(int $number): bool
    {
        return ($this->tag & 0xDF) === (0x80 | $number);
    }

    public function expect(int $tag): self
    {
        if ($this->tag !== $tag) {
            throw new Asn1Exception(sprintf('Expected ASN.1 tag 0x%02X, found 0x%02X', $tag, $this->tag));
        }

        return $this;
    }

    /**
     * Visit the children one at a time.
     *
     * @return \Generator<int, self>
     */
    public function iterate(): \Generator
    {
        if (($this->tag & 0x20) === 0) {
            throw new Asn1Exception('ASN.1 element has no children');
        }

        $position = $this->contentStart;
        while ($position < $this->end) {
            $child = self::at($this->data, $position, $this->end);
            $position = $child->end;
            yield $child;
        }
    }

    /**
     * @return list<self>
     */
    public function getChildren(): array
    {
        $children = [];
        foreach ($this->iterate() as $child) {
            if (count($children) === self::MAX_CHILDREN) {
                throw new Asn1Exception('ASN.1 element has too many children');
            }
            $children[] = $child;
        }

        return $children;
    }

    /**
     * Get the children of a SEQUENCE with a minimum number of elements.
     *
     * @return non-empty-list<self>
     */
    public function getSequence(int $minimum = 1): array
    {
        $children = $this->expect(Der::SEQUENCE)->getChildren();
        if ($children === [] || count($children) < $minimum) {
            throw new Asn1Exception('ASN.1 sequence is too short');
        }

        return $children;
    }

    /**
     * Get the only child, as used by EXPLICIT tags.
     */
    public function getOnlyChild(): self
    {
        $children = $this->getChildren();
        if (count($children) !== 1) {
            throw new Asn1Exception('Expected exactly one nested ASN.1 element');
        }

        return $children[0];
    }

    /**
     * Parse the content of an OCTET STRING that wraps another element.
     */
    public function unwrapOctetString(): self
    {
        return self::parse($this->expect(Der::OCTET_STRING)->getContent());
    }

    public function toOid(): string
    {
        $bytes = $this->expect(Der::OID)->getContent();
        $length = strlen($bytes);
        if ($length === 0 || $length > 64 || ord($bytes[$length - 1]) >= 0x80) {
            throw new Asn1Exception('Invalid object identifier');
        }

        $parts = [];
        $value = 0;
        for ($i = 0; $i < $length; $i++) {
            if ($value > PHP_INT_MAX >> 7) {
                throw new Asn1Exception('Object identifier is too large');
            }
            $byte = ord($bytes[$i]);
            $value = ($value << 7) | ($byte & 0x7F);
            if ($byte < 0x80) {
                if ($parts === []) {
                    $first = min(2, intdiv($value, 40));
                    $parts = [$first, $value - $first * 40];
                } else {
                    $parts[] = $value;
                }
                $value = 0;
            }
        }

        return implode('.', $parts);
    }

    /**
     * Get a small non-negative INTEGER or ENUMERATED.
     */
    public function toInteger(): int
    {
        if ($this->tag !== Der::INTEGER && $this->tag !== Der::ENUMERATED) {
            throw new Asn1Exception('Expected an ASN.1 integer');
        }

        $bytes = $this->getContent();
        if ($bytes === '' || strlen($bytes) > 7 || ord($bytes[0]) >= 0x80) {
            throw new Asn1Exception('ASN.1 integer out of range');
        }

        return (int) hexdec(bin2hex($bytes));
    }

    public function toBoolean(): bool
    {
        $bytes = $this->expect(Der::BOOLEAN)->getContent();
        if (strlen($bytes) !== 1) {
            throw new Asn1Exception('Invalid ASN.1 boolean');
        }

        return $bytes !== "\x00";
    }

    /**
     * Get the bytes of a BIT STRING without unused bits.
     */
    public function toBitString(): string
    {
        $bytes = $this->expect(Der::BIT_STRING)->getContent();
        if ($bytes === '' || $bytes[0] !== "\x00") {
            throw new Asn1Exception('Invalid ASN.1 bit string');
        }

        return substr($bytes, 1);
    }

    /**
     * Get UTCTime or GeneralizedTime.
     */
    public function toTime(): \DateTimeImmutable
    {
        $text = $this->getContent();
        if ($this->tag === Der::UTC_TIME && preg_match('/^(\d\d)(\d{8})(\d\d)?Z$/D', $text, $match) === 1) {
            $century = (int) $match[1] >= 50 ? '19' : '20';
            $digits = $century . $match[1] . $match[2] . ($match[3] ?? '00');
        } elseif ($this->tag === Der::GENERALIZED_TIME && preg_match('/^(\d{14})(\.\d+)?Z$/D', $text, $match) === 1) {
            $digits = $match[1];
        } else {
            throw new Asn1Exception('Invalid ASN.1 time');
        }

        $time = \DateTimeImmutable::createFromFormat('!YmdHis', $digits, new \DateTimeZone('UTC'));
        if ($time === false || $time->format('YmdHis') !== $digits) {
            throw new Asn1Exception('Invalid ASN.1 time');
        }

        return $time;
    }
}
