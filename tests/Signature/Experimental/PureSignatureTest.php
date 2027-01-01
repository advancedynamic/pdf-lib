<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature\Experimental;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\Signer;
use PHPUnit\Framework\Attributes\DataProvider;

final class PureSignatureTest extends MlDsaTestCase
{
    /**
     * @param array{string, string} $pair
     */
    private static function sign(array $pair): string
    {
        return (new Signer())->loadContent(self::onePage())->setCertificateFromPem(...$pair)->sign();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideParameterSets(): array
    {
        return ['ML-DSA-44' => ['ML-DSA-44'], 'ML-DSA-65' => ['ML-DSA-65'], 'ML-DSA-87' => ['ML-DSA-87']];
    }

    #[DataProvider('provideParameterSets')]
    public function testOpenSslAcceptsTheSignature(string $name): void
    {
        $pair = self::pair($name);
        $pdf = self::sign($pair);

        self::assertQpdfAccepts($pdf);
        self::assertTrue(self::opensslVerifiesCms($pdf, $pair[0]));
        [$signature, $layer, $isProtected] = self::check($pdf, $pair);
        self::assertSame([], $signature['errors']);
        self::assertTrue($signature['intact']);
        self::assertSame('pure', $layer['mode']);
        self::assertSame('valid', $layer['status']);
        self::assertSame($name, $layer['algorithm']);
        self::assertSame('Alice', $layer['signer']);
        self::assertSame([], $layer['errors']);
        self::assertTrue($layer['protected']);
        self::assertTrue($isProtected);
    }

    public function testFormatFollowsRfc9882(): void
    {
        $fields = self::signerFields(self::sign(self::pair('ML-DSA-65')));

        self::assertSame('2.16.840.1.101.3.4.2.3', $fields[2]->getSequence()[0]->toOid(), 'SHA-512');
        $attributes = array_map(
            static fn(Asn1Node $node): string => $node->getSequence()[0]->toOid(),
            $fields[3]->getChildren(),
        );
        self::assertEqualsCanonicalizing(
            ['1.2.840.113549.1.9.3', '1.2.840.113549.1.9.4', '1.2.840.113549.1.9.16.2.47'],
            $attributes,
        );
        self::assertCount(1, $fields[4]->getSequence(), 'Parameters have to be absent');
        self::assertSame('2.16.840.1.101.3.4.3.18', $fields[4]->getSequence()[0]->toOid());
    }

    public function testTamperingIsDetected(): void
    {
        $pair = self::pair('ML-DSA-65');
        $pdf = self::sign($pair);
        $changed = [
            'document' => str_replace('/MediaBox [0 0 ', '/MediaBox [0 1 ', $pdf),
            'signature' => self::damage($pdf, self::signerFields($pdf)[5]->getContent()),
        ];

        foreach ($changed as $part => $damaged) {
            self::assertNotSame($pdf, $damaged);
            self::assertFalse(self::opensslVerifiesCms($damaged, $pair[0]), $part);
            [$signature, $layer, $isProtected] = self::check($damaged, $pair);
            self::assertFalse($signature['intact'], $part);
            self::assertSame('pure', $layer['mode']);
            self::assertSame('invalid', $layer['status'], $part);
            self::assertFalse($layer['protected'], $part);
            self::assertFalse($isProtected, $part);
        }
    }

    public function testUntrustedSignerIsNotProtected(): void
    {
        $pdf = self::sign(self::pair('ML-DSA-65'));

        foreach ([[], [self::pair('ML-DSA-65', 'Mallory')]] as $trusted) {
            [, $layer, $isProtected] = self::check($pdf, ...$trusted);
            self::assertSame('valid', $layer['status']);
            self::assertFalse($layer['protected']);
            self::assertNotSame([], $layer['errors']);
            self::assertFalse($isProtected);
        }
    }

    public function testWholeChainHasToBePostQuantum(): void
    {
        foreach (['ML-DSA-87' => true, 'EC' => false] as $algorithm => $expected) {
            $root = self::pair($algorithm, 'Root', null, 'ca');
            $pdf = self::sign(self::pair('ML-DSA-65', 'Alice', $root));
            [$signature, $layer, $isProtected] = self::check($pdf, $root);

            self::assertSame('trusted', $signature['trust']['status'], implode("\n", $signature['trust']['errors']));
            self::assertSame('valid', $layer['status']);
            self::assertSame($expected, $layer['protected'], $algorithm);
            self::assertSame($expected, $isProtected);
        }
    }

    public function testOtherDigestsAreRefused(): void
    {
        $signer = (new Signer())->loadContent(self::onePage())
            ->setCertificateFromPem(...self::pair('ML-DSA-65'))
            ->setDigestAlgorithm(Signer::DIGEST_SHA256);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('sha512');
        $signer->sign();
    }

    public function testChangesAfterSigningAreNotProtected(): void
    {
        $pair = self::pair('ML-DSA-65');
        [$signature, , $isProtected] = self::check(self::sign($pair) . "\n% appended\n", $pair);

        self::assertSame('other', $signature['laterChanges']);
        self::assertFalse($isProtected);
    }
}
