<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature\Experimental;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Cms\SignedData;
use PdfLib\Security\Signature\Cms\SignedDataBuilder;
use PdfLib\Security\Signature\Cms\SignerInfo;
use PdfLib\Security\Signature\Experimental\MlDsa;
use PdfLib\Security\Signature\Experimental\MlDsaAlgorithm;
use PdfLib\Security\Signature\Experimental\MlDsaCounterSigner;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\SignatureVerifier;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Signature\TestPki;
use PHPUnit\Framework\Attributes\DataProvider;

final class HybridSignatureTest extends MlDsaTestCase
{
    /**
     * @param array{string, string} $pair
     * @param array{string, string} $counterPair
     */
    private static function hybridSigner(
        array $pair,
        array $counterPair,
        ?string $pdf = null,
    ): Signer {
        return (new Signer())->loadContent($pdf ?? self::onePage())
            ->setCertificateFromPem(...$pair)
            ->setCounterSigner(MlDsaCounterSigner::fromPem(...$counterPair));
    }

    private static function sign(string $counterSubject = 'Alice'): string
    {
        return self::hybridSigner(self::pair('EC'), self::pair('ML-DSA-65', $counterSubject))->sign();
    }

    /**
     * Get the SignerInfo of the only countersignature.
     */
    private static function counterSignature(string $pdf): Asn1Node
    {
        foreach (self::unsignedAttributes($pdf) as $der) {
            $attribute = Asn1Node::parse($der)->getSequence();
            if ($attribute[0]->toOid() === SignerInfo::COUNTER_SIGNATURE) {
                return $attribute[1]->getOnlyChild();
            }
        }
        self::fail('There is no countersignature');
    }

    private static function attribute(string ...$counterSignatures): string
    {
        return Der::sequence(Der::oid(SignerInfo::COUNTER_SIGNATURE), Der::setOf(array_values($counterSignatures)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideAlgorithms(): array
    {
        return [
            'RSA and ML-DSA-44' => ['RSA', 'ML-DSA-44'],
            'ECDSA and ML-DSA-65' => ['EC', 'ML-DSA-65'],
            'RSA and ML-DSA-87' => ['RSA', 'ML-DSA-87'],
        ];
    }

    #[DataProvider('provideAlgorithms')]
    public function testOpenSslAcceptsBothLayers(string $first, string $second): void
    {
        $pair = self::pair($first);
        $counterPair = self::pair($second);
        $pdf = self::hybridSigner($pair, $counterPair)->sign();
        self::assertQpdfAccepts($pdf);

        self::assertTrue(self::opensslVerifiesCms($pdf, $pair[0]));

        // RFC 5652, 11.4: the digest is that of the signature value, there is no content type.
        $fields = self::counterSignature($pdf)->getSequence();
        $attributes = [];
        foreach ($fields[3]->getChildren() as $attribute) {
            $attributes[$attribute->getSequence()[0]->toOid()] = $attribute->getSequence()[1]->getOnlyChild();
        }
        self::assertEqualsCanonicalizing(
            [SignerInfo::MESSAGE_DIGEST, SignerInfo::SIGNING_CERTIFICATE_V2],
            array_keys($attributes),
        );
        self::write('value', self::signerFields($pdf)[5]->getContent());
        self::assertSame(0, self::openssl(['dgst', '-sha512', '-binary', '-out', 'value.digest', 'value'])[0]);
        self::assertSame(self::read('value.digest'), $attributes[SignerInfo::MESSAGE_DIGEST]->getContent());

        $signedAttributes = Der::encode(Der::SET, $fields[3]->getContent());
        $signature = $fields[5]->getContent();
        self::assertTrue(self::opensslVerifies($signedAttributes, $signature, $counterPair[0]));
        self::assertFalse(self::opensslVerifies("$signedAttributes.", $signature, $counterPair[0]));

        [$result, $layer, $isProtected] = self::check($pdf, $pair, $counterPair);
        self::assertTrue($result['intact']);
        self::assertSame('trusted', $result['trust']['status']);
        self::assertSame('hybrid', $layer['mode']);
        self::assertSame('valid', $layer['status']);
        self::assertSame($second, $layer['algorithm']);
        self::assertSame([], $layer['errors']);
        self::assertTrue($layer['protected']);
        self::assertTrue($isProtected);
    }

    public function testFirstLayerValidatesWithoutTheExperimentalSupport(): void
    {
        $pdf = self::sign();
        MlDsa::disable();

        $result = Signer::verifyContent($pdf, [Certificate::fromPem(self::pair('EC')[0])]);
        self::assertSame([], $result['errors']);
        self::assertTrue($result['valid']);
        self::assertTrue($result['trusted']);
        self::assertNull($result['signatures'][0]['postQuantum']);
        self::assertFalse($result['postQuantumProtected']);
    }

    public function testStrippedLayerIsMissing(): void
    {
        $pdf = self::withUnsignedAttributes(self::sign(), []);
        self::assertTrue(self::opensslVerifiesCms($pdf, self::pair('EC')[0]));

        [$signature, $layer, $isProtected] = self::check($pdf, self::pair('EC'), self::pair('ML-DSA-65'));
        self::assertTrue($signature['intact']);
        self::assertSame('none', $layer['mode']);
        self::assertSame('missing', $layer['status']);
        self::assertNull($layer['algorithm']);
        self::assertFalse($layer['protected']);
        self::assertFalse($isProtected);
    }

    public function testDamagedLayerDoesNotAffectTheFirst(): void
    {
        $pdf = self::sign();
        $fields = self::counterSignature($pdf)->getSequence();
        $damaged = self::damage($pdf, $fields[5]->getContent());
        self::assertTrue(self::opensslVerifiesCms($damaged, self::pair('EC')[0]));
        self::assertFalse(self::opensslVerifies(
            Der::encode(Der::SET, $fields[3]->getContent()),
            self::counterSignature($damaged)->getSequence()[5]->getContent(),
            self::pair('ML-DSA-65')[0],
        ));

        $broken = [
            'signature value' => $damaged,
            'no signer info' => self::withUnsignedAttributes($pdf, [self::attribute(Der::null())]),
            'empty signer info' => self::withUnsignedAttributes($pdf, [self::attribute(Der::sequence(Der::null()))]),
        ];
        foreach ($broken as $name => $changed) {
            [$signature, $layer, $isProtected] = self::check($changed, self::pair('EC'), self::pair('ML-DSA-65'));
            self::assertSame([], $signature['errors'], $name);
            self::assertTrue($signature['intact'], $name);
            self::assertSame('trusted', $signature['trust']['status'], $name);
            self::assertSame('hybrid', $layer['mode'], $name);
            self::assertSame('invalid', $layer['status'], $name);
            self::assertNotSame([], $layer['errors'], $name);
            self::assertFalse($layer['protected'], $name);
            self::assertFalse($isProtected, $name);
        }
    }

    public function testDamagedDocumentOrSignatureFailsBothLayers(): void
    {
        $pdf = self::sign();
        $changed = [
            'document' => str_replace('/MediaBox [0 0 ', '/MediaBox [0 1 ', $pdf),
            'signature' => self::damage($pdf, self::signerFields($pdf)[5]->getContent()),
        ];

        foreach ($changed as $part => $damaged) {
            self::assertNotSame($pdf, $damaged);
            self::assertFalse(self::opensslVerifiesCms($damaged, self::pair('EC')[0]), $part);
            [$signature, $layer, $isProtected] = self::check($damaged, self::pair('EC'), self::pair('ML-DSA-65'));
            self::assertFalse($signature['intact'], $part);
            self::assertSame('invalid', $layer['status'], $part);
            self::assertSame(['The signature is not intact'], $layer['errors'], $part);
            self::assertFalse($layer['protected'], $part);
            self::assertFalse($isProtected, $part);
        }
    }

    public function testLayerOfAnotherSignatureIsInvalid(): void
    {
        $pdf = self::withUnsignedAttributes(self::sign(), self::unsignedAttributes(self::sign()));

        [$signature, $layer] = self::check($pdf, self::pair('EC'), self::pair('ML-DSA-65'));
        self::assertTrue($signature['intact']);
        self::assertSame('invalid', $layer['status']);
        self::assertFalse($layer['protected']);
    }

    /**
     * A signature value can fit another document under another key. The layer must
     * not follow it there, so it is bound to the certificate as well.
     */
    public function testLayerIsBoundToTheCertificateOfTheFirst(): void
    {
        $first = Certificate::fromPem(self::pair('EC')[0]);
        $other = Certificate::fromPem(self::pair('RSA')[0]);
        $counterCertificate = Certificate::fromPem(self::pair('ML-DSA-65')[0]);
        $counterSigner = MlDsaCounterSigner::fromPem(...self::pair('ML-DSA-65'));
        $signer = new SignerInfo(Asn1Node::parse($counterSigner->counterSign('signature value', $first)));
        $signer->verifyAsCounterSignature($counterCertificate, 'signature value', $first);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('does not name the certificate');
        $signer->verifyAsCounterSignature($counterCertificate, 'signature value', $other);
    }

    public function testReplacedLayerIsNotProtected(): void
    {
        $pdf = self::sign();
        $signature = self::signerFields($pdf)[5]->getContent();
        // Same name, other key.
        $replaced = self::withUnsignedAttributes($pdf, [
            self::attribute(MlDsaCounterSigner::fromPem(...self::pair('ML-DSA-44'))->counterSign(
                $signature,
                Certificate::fromPem(self::pair('EC')[0]),
            )),
        ], [self::pair('ML-DSA-44')[0]]);

        [, $layer, $isProtected] = self::check($replaced, self::pair('EC'), self::pair('ML-DSA-65'));
        self::assertSame('valid', $layer['status']);
        self::assertSame('ML-DSA-44', $layer['algorithm']);
        self::assertSame('untrusted', $layer['trust']['status']);
        self::assertFalse($layer['protected']);
        self::assertFalse($isProtected);
    }

    public function testSubjectsHaveToMatch(): void
    {
        try {
            self::sign('Bob');
            self::fail('Accepted a countersigner with another subject');
        } catch (SignatureException $e) {
            self::assertStringContainsString('same subject', $e->getMessage());
        }

        // Bob leaves out the check and countersigns what Alice signed.
        $bob = self::pair('ML-DSA-65', 'Bob');
        $pdf = self::sign();
        $alice = Certificate::fromPem(self::pair('EC')[0]);
        (new \ReflectionProperty($alice, 'parsed'))->setValue($alice, ['subject' => ['CN' => 'Bob']]);
        $counterSignature = MlDsaCounterSigner::fromPem(...$bob)
            ->counterSign(self::signerFields($pdf)[5]->getContent(), $alice);
        $forged = self::withUnsignedAttributes($pdf, [self::attribute($counterSignature)], [$bob[0]]);

        [, $layer, $isProtected] = self::check($forged, self::pair('EC'), $bob);
        self::assertSame('valid', $layer['status']);
        self::assertSame('trusted', $layer['trust']['status']);
        self::assertSame('Bob', $layer['signer']);
        self::assertFalse($layer['protected']);
        self::assertFalse($isProtected);
    }

    public function testAddedGarbageDoesNotHideAGoodLayer(): void
    {
        $pdf = self::sign();
        $good = self::unsignedAttributes($pdf)[0];
        $changed = self::withUnsignedAttributes($pdf, [self::attribute(Der::sequence(Der::null())), $good]);

        [$signature, $layer, $isProtected] = self::check($changed, self::pair('EC'), self::pair('ML-DSA-65'));
        self::assertTrue($signature['intact']);
        self::assertSame('valid', $layer['status']);
        self::assertTrue($isProtected);
    }

    public function testUntrustedLayerDoesNotHideAGoodOne(): void
    {
        $pdf = self::sign();
        $other = MlDsaCounterSigner::fromPem(...self::pair('ML-DSA-44'))->counterSign(
            self::signerFields($pdf)[5]->getContent(),
            Certificate::fromPem(self::pair('EC')[0]),
        );
        $changed = self::withUnsignedAttributes(
            $pdf,
            [self::attribute($other), ...self::unsignedAttributes($pdf)],
            [self::pair('ML-DSA-44')[0]],
        );

        [, $layer, $isProtected] = self::check($changed, self::pair('EC'), self::pair('ML-DSA-65'));
        self::assertSame('ML-DSA-65', $layer['algorithm']);
        self::assertTrue($isProtected);
    }

    public function testSignatureOfContentIsNoCounterSignature(): void
    {
        [$certificatePem, $key] = self::pair('ML-DSA-65');
        $certificate = Certificate::fromPem($certificatePem);
        $algorithm = new MlDsaAlgorithm('ML-DSA-65');
        $privateKey = $algorithm->loadPrivateKey($key, '', $certificate->getPublicKeyInfo());
        $cms = (new SignedDataBuilder($certificate, [], $algorithm, $privateKey, 'sha512'))
            ->build(hash('sha512', 'signature value', true));

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('content type');
        SignedData::parse($cms)->signer->verifyAsCounterSignature($certificate, 'signature value', $certificate);
    }

    public function testClassicalCounterSignatureIsNoPostQuantumLayer(): void
    {
        // A signer info of an ECDSA signature, good enough to have an algorithm.
        $pdf = self::sign();
        $fields = array_map(static fn(Asn1Node $node): string => $node->getDer(), array_slice(self::signerFields($pdf), 0, 6));
        $changed = self::withUnsignedAttributes($pdf, [self::attribute(Der::sequence(...$fields))]);

        [, $layer, $isProtected] = self::check($changed, self::pair('EC'), self::pair('ML-DSA-65'));
        self::assertSame('none', $layer['mode']);
        self::assertSame('missing', $layer['status']);
        self::assertFalse($isProtected);
    }

    public function testClassicalCertificateAuthorityGivesNoProtection(): void
    {
        $root = self::pair('EC', 'Root', null, 'ca');
        $pdf = self::hybridSigner(self::pair('EC', 'Alice', $root), self::pair('ML-DSA-65', 'Alice', $root))->sign();

        [$signature, $layer, $isProtected] = self::check($pdf, $root);
        self::assertSame('trusted', $signature['trust']['status']);
        self::assertSame('valid', $layer['status']);
        self::assertSame('trusted', $layer['trust']['status']);
        self::assertFalse($layer['protected']);
        self::assertFalse($isProtected);
    }

    public function testEverySignatureNeedsTheLayer(): void
    {
        $trusted = [Certificate::fromPem(self::pair('EC')[0]), Certificate::fromPem(self::pair('ML-DSA-65')[0])];
        $pdf = self::sign();
        $second = (new Signer())->loadContent($pdf)->setCertificateFromPem(...self::pair('EC'))->sign();

        $result = (new SignatureVerifier($trusted))->verify($second);
        self::assertTrue($result['valid']);
        self::assertSame(
            ['valid', 'missing'],
            array_map(static fn(array $item): ?string => $item['postQuantum']['status'] ?? null, $result['signatures']),
        );
        self::assertFalse($result['postQuantumProtected']);

        $both = self::hybridSigner(self::pair('EC'), self::pair('ML-DSA-65'), $pdf)->sign();
        self::assertTrue((new SignatureVerifier($trusted))->verify($both)['postQuantumProtected']);
    }

    public function testLayerAndTimestampFitTogether(): void
    {
        $pki = TestPki::get();
        self::assertNotNull($pki);
        $pair = self::pair('RSA');
        $counterPair = self::pair('ML-DSA-87');
        $pdf = self::hybridSigner($pair, $counterPair)
            ->enableTimestamp(TestPki::TSA_URL)
            ->setHttpClient($pki->client())
            ->sign();

        self::assertQpdfAccepts($pdf);
        self::assertTrue(self::opensslVerifiesCms($pdf, $pair[0]));
        [$signature, , $isProtected] = self::check($pdf, $pair, $counterPair);
        self::assertTrue($signature['timestamp']['valid'] ?? null);
        self::assertTrue($isProtected);
    }

    public function testLongTermSignatureCanHaveTheLayer(): void
    {
        $pki = TestPki::get();
        self::assertNotNull($pki);
        $root = $pki->certificate('root');
        $counterPair = self::pair('ML-DSA-65', 'Alice Signer');
        $signer = self::hybridSigner([$pki->certificate('signer')->getPem(), $pki->key('signer')], $counterPair)
            ->addCertificateToChain($pki->certificate('issuing'))
            ->addCertificateToChain($root)
            ->enableTimestamp(TestPki::TSA_URL)
            ->enableLtv()
            ->setHttpClient($pki->client());
        $pdf = $signer->sign();

        self::assertSame(Signer::LEVEL_LTV, $signer->getSignatureLevel());
        $result = (new SignatureVerifier([$root, Certificate::fromPem($counterPair[0])]))->verify($pdf);
        self::assertSame([], $result['errors']);
        self::assertSame('validation-data', $result['signatures'][0]['laterChanges']);
        self::assertTrue($result['trusted']);
        self::assertTrue($result['postQuantumProtected']);
    }

    public function testUnsuitableCertificatesAreRefused(): void
    {
        $attempts = [
            'not an ML-DSA key' => static fn(): object => MlDsaCounterSigner::fromPem(...self::pair('EC')),
            'wrong key' => static fn(): object => MlDsaCounterSigner::fromPem(
                self::pair('ML-DSA-65')[0],
                self::pair('ML-DSA-65', 'Bob')[1],
            ),
            'wrong usage' => static fn(): object => MlDsaCounterSigner::fromPem(
                ...self::pair('ML-DSA-65', 'Alice', null, 'encipherment'),
            ),
            'two ML-DSA layers' => static fn(): string
                => self::hybridSigner(self::pair('ML-DSA-44'), self::pair('ML-DSA-65'))->sign(),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                self::fail("Accepted: $name");
            } catch (SignatureException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
