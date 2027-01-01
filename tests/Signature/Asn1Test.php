<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Security\Signature\Asn1\Asn1Exception;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PHPUnit\Framework\TestCase;

final class Asn1Test extends TestCase
{
    /**
     * @dataProvider provideOids
     */
    public function testObjectIdentifiers(string $oid, string $hex): void
    {
        self::assertSame($hex, bin2hex(Der::oid($oid)));
        self::assertSame($oid, Asn1Node::parse(Der::oid($oid))->toOid());
    }

    /**
     * @return list<array{string, string}>
     */
    public static function provideOids(): array
    {
        return [
            ['1.2.840.113549.1.1.11', '06092a864886f70d01010b'],
            ['2.5.29.15', '0603551d0f'],
            ['2.999.3', '0603883703'],
            ['0.0', '060100'],
        ];
    }

    public function testIntegersAndLengths(): void
    {
        self::assertSame('020100', bin2hex(Der::integer(0)));
        self::assertSame('02020080', bin2hex(Der::integer(128)));
        self::assertSame(PHP_INT_MAX >> 8, Asn1Node::parse(Der::integer(PHP_INT_MAX >> 8))->toInteger());
        foreach ([0, 127, 128, 255, 256, 70000] as $length) {
            $content = str_repeat('x', $length);
            self::assertSame($content, Asn1Node::parse(Der::octetString($content))->getContent());
        }
        self::assertSame("\x31\x06\x02\x01\x01\x02\x01\x02", Der::setOf([Der::integer(2), Der::integer(1)]));
    }

    public function testTimes(): void
    {
        $read = static fn(int $tag, string $text): string => Asn1Node::parse(Der::encode($tag, $text))->toTime()->format('c');

        self::assertSame('2027-01-02T03:04:05+00:00', $read(Der::UTC_TIME, '270102030405Z'));
        self::assertSame('1999-01-02T03:04:05+00:00', $read(Der::UTC_TIME, '990102030405Z'));
        self::assertSame('2050-01-02T03:04:05+00:00', $read(Der::GENERALIZED_TIME, '20500102030405.25Z'));
    }

    /**
     * @dataProvider provideMalformedData
     *
     * @param \Closure(): mixed $read
     */
    public function testMalformedDataIsRefused(\Closure $read): void
    {
        $this->expectException(Asn1Exception::class);
        $read();
    }

    /**
     * @return array<string, array{\Closure(): mixed}>
     */
    public static function provideMalformedData(): array
    {
        return [
            'empty' => [static fn() => Asn1Node::parse('')],
            'only a tag' => [static fn() => Asn1Node::parse("\x30")],
            'missing content' => [static fn() => Asn1Node::parse("\x30\x05\x00")],
            'huge length' => [static fn() => Asn1Node::parse("\x30\x84\xFF\xFF\xFF\xFF")],
            'length with too many bytes' => [static fn() => Asn1Node::parse("\x30\x88\x00\x00\x00\x00\x00\x00\x00\x00")],
            'indefinite length' => [static fn() => Asn1Node::parse("\x30\x80\x00\x00")],
            'long tag' => [static fn() => Asn1Node::parse("\x1F\x81\x00\x00")],
            'trailing data' => [static fn() => Asn1Node::parse("\x05\x00\x00")],
            'child longer than parent' => [static fn() => Asn1Node::parse("\x30\x03\x04\x05a")->getChildren()],
            'children of a string' => [static fn() => Asn1Node::parse("\x04\x00")->getChildren()],
            'too many children' => [static fn() => Asn1Node::parse(Der::sequence(str_repeat("\x05\x00", 10001)))->getChildren()],
            'unfinished identifier' => [static fn() => Asn1Node::parse("\x06\x02\x2A\x86")->toOid()],
            'huge identifier' => [static fn() => Asn1Node::parse("\x06\x0B\x2A" . str_repeat("\xFF", 9) . "\x01")->toOid()],
            'negative integer' => [static fn() => Asn1Node::parse("\x02\x01\xFF")->toInteger()],
            'impossible date' => [static fn() => Asn1Node::parse(Der::encode(Der::UTC_TIME, '271332250000Z'))->toTime()],
            'wrong type' => [static fn() => Asn1Node::parse("\x04\x00")->getSequence()],
        ];
    }
}
