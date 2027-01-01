<?php

declare(strict_types=1);

namespace PdfLib\Tests\Encryption;

use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\Aes256Handler;
use PdfLib\Security\Encryption\Rc4Handler;
use PdfLib\Security\Encryption\StandardKeyDerivation;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StandardKeyDerivationTest extends TestCase
{
    use QpdfAssertions;

    /**
     * Salts for which the hash needs more than 96 rounds, where it used to stop.
     *
     * @return array<string, array{int, string}>
     */
    public static function provideLongHashes(): array
    {
        return [
            '97 rounds' => [748, '475b81a1a12d55dc5f80c6803ee245331e09d2e876133105eb73c245e6ed2f67'],
            '98 rounds' => [6433, '4ac84f70c17b9380dbac56f65b711bf6f4596c88f5d156be30fd8d5c12e5b237'],
            '102 rounds' => [6418, 'ef2f451fbd47e02e705c35e77f4449faa1c962456aa2a116001212a924e5cd59'],
        ];
    }

    #[DataProvider('provideLongHashes')]
    public function testHashHasNoRoundLimit(int $salt, string $expected): void
    {
        $salt = pack('J', $salt);
        $hash = StandardKeyDerivation::computeHash('pw', $salt, '', 6);
        self::assertSame($expected, bin2hex($hash));

        // The writing side has to use the same hash.
        $method = new \ReflectionMethod(Aes256Handler::class, 'computeHashR6');
        $written = $method->invoke(new Aes256Handler(), 'pw', $salt, '');
        self::assertIsString($written);
        self::assertSame($expected, bin2hex($written));

        // Let an independent implementation check the same value.
        $keySalt = str_repeat('k', 8);
        $fileKey = str_repeat('f', 32);
        $encrypt = static fn(string $data, string $key, string $cipher, string $iv): string => bin2hex((string) openssl_encrypt(
            $data,
            $cipher,
            $key,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            $iv,
        ));
        $zero = str_repeat("\0", 16);
        $user = $hash . $salt . $keySalt;
        $pdf = PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 9 9] /Resources << >> >>',
            4 => sprintf(
                '<< /Filter /Standard /V 5 /R 6 /Length 256 /P -4 /U <%s> /UE <%s> /O <%s> /OE <%s> /Perms <%s>'
                . ' /CF << /StdCF << /CFM /AESV3 /Length 32 >> >> /StmF /StdCF /StrF /StdCF >>',
                bin2hex($user),
                $encrypt($fileKey, StandardKeyDerivation::computeHash('pw', $keySalt, '', 6), 'AES-256-CBC', $zero),
                str_repeat('11', 48),
                str_repeat('22', 32),
                $encrypt(pack('V', -4) . "\xFF\xFF\xFF\xFFTadb1234", $fileKey, 'AES-256-ECB', ''),
            ),
        ], '/Encrypt 4 0 R /ID [<00> <00>]');

        self::assertSame(1, PdfParser::parseString($pdf, 'pw')->getPageCount());
        self::assertQpdfAccepts($pdf, 'pw');
    }

    public function testRc4TestVectors(): void
    {
        // From RFC 6229 and the original description.
        self::assertSame('bbf316e8d940af0ad3', bin2hex(StandardKeyDerivation::rc4('Plaintext', 'Key')));
        self::assertSame('b2396305f03dc027', bin2hex(StandardKeyDerivation::rc4(str_repeat("\0", 8), "\1\2\3\4\5")));
    }

    public function testRc4KeyLengths(): void
    {
        $handler = new Rc4Handler(64);
        self::assertSame([2, 3, 64], [$handler->getV(), $handler->getR(), $handler->getKeyLength()]);
        self::assertSame(8, strlen($handler->computeEncryptionKey('a', str_repeat('o', 32), -4, 'id')));

        foreach ([0, 39, 44, 136] as $length) {
            try {
                new Rc4Handler($length);
                self::fail("Accepted $length bits");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAes256DoesNotPretendToDeriveKeys(): void
    {
        $handler = new Aes256Handler();
        $calls = [
            fn(): string => $handler->computeEncryptionKey('a', 'b', -4, 'c'),
            fn(): string => $handler->computeOwnerKey('a', 'b'),
            fn(): string => $handler->computeUserKey('a'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('No exception');
            } catch (\LogicException $e) {
                self::assertStringContainsString('generateEncryptionData', $e->getMessage());
            }
        }
    }

    public function testPasswordEncoding(): void
    {
        self::assertSame(['abc'], StandardKeyDerivation::encodePassword('abc', 3));
        self::assertSame(["p\xE4\xA0", 'pä€'], StandardKeyDerivation::encodePassword('pä€', 4));
        self::assertSame(['密'], StandardKeyDerivation::encodePassword('密', 4));
        // No-break space becomes a space, and the soft hyphen disappears.
        self::assertSame('a bc', StandardKeyDerivation::encodePassword("a\u{A0}b\u{AD}c", 6)[0]);
        self::assertSame(["\xFF"], StandardKeyDerivation::encodePassword("\xFF", 6));
    }
}
