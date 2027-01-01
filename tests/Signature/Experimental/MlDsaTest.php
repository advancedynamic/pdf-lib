<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature\Experimental;

use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Experimental\MlDsa;
use PdfLib\Security\Signature\Experimental\MlDsaAlgorithm;
use PdfLib\Security\Signature\Experimental\MlDsaCounterSigner;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\SignatureVerifier;
use PdfLib\Security\Signature\Signer;
use PHPUnit\Framework\Attributes\DataProvider;

final class MlDsaTest extends MlDsaTestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function provideParameterSets(): array
    {
        return [
            'ML-DSA-44' => ['ML-DSA-44', 2420],
            'ML-DSA-65' => ['ML-DSA-65', 3309],
            'ML-DSA-87' => ['ML-DSA-87', 4627],
        ];
    }

    #[DataProvider('provideParameterSets')]
    public function testSignaturesArePureMlDsa(string $name, int $size): void
    {
        [$certificatePem, $keyPem] = self::pair($name);
        $public = Certificate::fromPem($certificatePem)->getPublicKeyInfo();
        $algorithm = SignatureAlgorithms::forPublicKey($public);
        self::assertSame($name, $algorithm->getName());

        // Line ends and zero bytes must not be converted.
        $message = "first\nsecond\r\nthird\x00\xFF";
        $identifier = $algorithm->getAlgorithmIdentifier('sha512');
        $signature = $algorithm->sign($message, 'sha512', $algorithm->loadPrivateKey($keyPem, '', $public));
        self::assertSame($size, strlen($signature));
        self::assertTrue(self::opensslVerifies($message, $signature, $certificatePem));
        self::assertTrue(SignatureAlgorithms::verify($message, $signature, $identifier, $public, 'sha512'));
        self::assertFalse(SignatureAlgorithms::verify("$message.", $signature, $identifier, $public, 'sha512'));
        self::assertFalse(SignatureAlgorithms::verify($message, "$signature.", $identifier, $public, 'sha512'));

        self::write('other.msg', $message);
        self::write('other.key', $keyPem);
        $arguments = ['pkeyutl', '-sign', '-inkey', 'other.key', '-rawin', '-in', 'other.msg', '-out', 'other.sig'];
        self::assertSame(0, self::openssl($arguments)[0]);
        self::assertTrue(SignatureAlgorithms::verify($message, self::read('other.sig'), $identifier, $public));

        self::assertSame(0, self::openssl([...$arguments, '-pkeyopt', 'context-string:other'])[0]);
        self::assertFalse(SignatureAlgorithms::verify($message, self::read('other.sig'), $identifier, $public));
    }

    public function testUnsuitableAlgorithmsAreRejected(): void
    {
        $public = Certificate::fromPem(self::pair('ML-DSA-44')[0])->getPublicKeyInfo();
        $signature = str_repeat('x', 2420);
        $oid = Der::oid('2.16.840.1.101.3.4.3.17');
        $attempts = [
            'digest' => [Der::sequence($oid), 'sha256'],
            'parameters' => [Der::sequence($oid, Der::null()), 'sha512'],
        ];
        foreach ($attempts as $name => [$identifier, $digest]) {
            try {
                SignatureAlgorithms::verify('message', $signature, $identifier, $public, $digest);
                self::fail("Accepted: $name");
            } catch (SignatureException $e) {
                self::assertStringContainsString('ML-DSA', $e->getMessage());
            }
        }

        // The signature names another parameter set than the key.
        $other = Der::sequence(Der::oid('2.16.840.1.101.3.4.3.18'));
        self::assertFalse(SignatureAlgorithms::verify('message', $signature, $other, $public, 'sha512'));
    }

    public function testSupportIsOffByDefault(): void
    {
        $pair = self::pair('ML-DSA-65');
        $signed = (new Signer())->loadContent(self::onePage())->setCertificateFromPem(...$pair)->sign();
        self::assertTrue(Signer::verifyContent($signed)['valid']);

        MlDsa::disable();
        self::assertFalse(MlDsa::isEnabled());
        $result = Signer::verifyContent($signed, [Certificate::fromPem($pair[0])]);
        self::assertFalse($result['valid']);
        self::assertFalse($result['postQuantumProtected']);
        self::assertNull($result['signatures'][0]['postQuantum']);

        $attempts = [
            static fn(): object => (new Signer())->setCertificateFromPem(...$pair),
            static fn(): object => MlDsaCounterSigner::fromPem(...$pair),
        ];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
                self::fail('ML-DSA was used without enabling it');
            } catch (SignatureException $e) {
                self::assertMatchesRegularExpression('/Unsupported public key|MlDsa::enable/', $e->getMessage());
            }
        }
    }

    public function testDisableLeavesOtherAlgorithmsAlone(): void
    {
        MlDsa::enable();
        MlDsa::disable();

        self::assertSame(
            'ECDSA',
            SignatureAlgorithms::forPublicKey(self::certificate()->getPublicKeyInfo())->getName(),
        );
        self::assertNull((new SignatureVerifier())->verify(
            self::signer(self::onePage())->sign(),
        )['signatures'][0]['postQuantum']);
    }

    public function testGeneratedKeysUseMlDsa65ByDefault(): void
    {
        foreach (['ML-DSA-65' => MlDsa::generatePrivateKey(), 'ML-DSA-87' => MlDsa::generatePrivateKey('ML-DSA-87')] as $name => $pem) {
            self::write('generated.key', $pem);
            [$status, $output] = self::openssl(['pkey', '-in', 'generated.key', '-noout', '-text']);
            self::assertSame(0, $status, $output);
            self::assertStringContainsString("$name Private-Key", $output);
        }
        self::assertNotSame(MlDsa::generatePrivateKey(), MlDsa::generatePrivateKey());

        $this->expectException(\InvalidArgumentException::class);
        MlDsa::generatePrivateKey('ML-DSA-66');
    }

    public function testKeyHasToMatchTheParameterSet(): void
    {
        $key = openssl_pkey_get_private(self::pair('ML-DSA-44')[1]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);

        $this->expectException(SignatureException::class);
        (new MlDsaAlgorithm('ML-DSA-65'))->sign('message', 'sha512', $key);
    }
}
