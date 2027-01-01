<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Security\Signature\Algorithm\EcdsaAlgorithm;
use PdfLib\Security\Signature\Algorithm\RsaAlgorithm;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithm;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\Signer;

final class SignatureAlgorithmTest extends SigningTestCase
{
    /**
     * @dataProvider provideKeys
     *
     * @param class-string $class
     */
    public function testSignAndVerify(?string $curve, string $class, string $digest): void
    {
        [$certificate, $key] = self::identity('Key', $curve);
        $public = Certificate::fromPem($certificate)->getPublicKeyInfo();

        $algorithm = SignatureAlgorithms::forPublicKey($public);
        self::assertInstanceOf($class, $algorithm);
        self::assertSame($digest, $algorithm->getDefaultDigest($public));

        $identifier = $algorithm->getAlgorithmIdentifier($digest);
        $signature = $algorithm->sign('message', $digest, $algorithm->loadPrivateKey($key, '', $public));

        self::assertTrue(SignatureAlgorithms::verify('message', $signature, $identifier, $public, $digest));
        self::assertFalse(SignatureAlgorithms::verify('Message', $signature, $identifier, $public, $digest));
        self::assertFalse(SignatureAlgorithms::verify('message', 'x' . substr($signature, 1), $identifier, $public, $digest));
        $other = self::certificate('Bob')->getPublicKeyInfo();
        self::assertFalse(SignatureAlgorithms::verify('message', $signature, $identifier, $other, $digest));
    }

    /**
     * @return array<string, array{string|null, class-string, string}>
     */
    public static function provideKeys(): array
    {
        return [
            'RSA' => [null, RsaAlgorithm::class, 'sha256'],
            'P-256' => ['prime256v1', EcdsaAlgorithm::class, 'sha256'],
            'P-384' => ['secp384r1', EcdsaAlgorithm::class, 'sha384'],
            'P-521' => ['secp521r1', EcdsaAlgorithm::class, 'sha512'],
        ];
    }

    public function testDigestHasToMatchTheSignatureAlgorithm(): void
    {
        $algorithm = new EcdsaAlgorithm();

        $this->expectException(SignatureException::class);
        $algorithm->verify(
            'message',
            'signature',
            $algorithm->getAlgorithmIdentifier('sha256'),
            self::certificate()->getPublicKeyInfo(),
            'sha512',
        );
    }

    public function testOtherCurvesAreNotSupported(): void
    {
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('Unsupported public key type');
        (new Signer())->setCertificateFromPem(...self::identity('Key', 'secp256k1'));
    }

    public function testShortRsaKeysAreNotSupported(): void
    {
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('1024 bits');
        (new Signer())->setCertificateFromPem(...self::identity('Key', null, 768));
    }

    public function testWeakSignatureAlgorithmsAreNotSupported(): void
    {
        $public = Certificate::fromPem(self::identity('Key', null)[0])->getPublicKeyInfo();
        foreach (['1.2.840.113549.1.1.4', '1.2.840.113549.1.1.5'] as $oid) {
            try {
                SignatureAlgorithms::verify('message', 'x', Der::sequence(Der::oid($oid)), $public);
                self::fail("$oid was accepted");
            } catch (SignatureException $e) {
                self::assertStringContainsString($oid, $e->getMessage());
            }
        }
    }

    public function testRsaPss(): void
    {
        $pki = TestPki::get() ?? self::markTestSkipped('OpenSSL 3 is not installed');
        $pki->run(
            'req',
            '-new',
            '-x509',
            '-newkey',
            'rsa:2048',
            '-nodes',
            '-keyout',
            'pss.key',
            '-subj',
            '/CN=PSS',
            '-days',
            '30',
            '-config',
            'openssl.cnf',
            '-sha384',
            '-sigopt',
            'rsa_padding_mode:pss',
            '-sigopt',
            'rsa_pss_saltlen:48',
            '-out',
            'pss.crt',
        );
        $certificate = $pki->certificate('pss');

        self::assertTrue($certificate->isSelfSigned());

        $der = $certificate->getDer();
        $der[strlen($der) - 1] = $der[strlen($der) - 1] ^ "\x01";
        self::assertFalse(Certificate::fromDer($der)->isSelfSigned());
    }

    public function testOldRootsWithSha1EndAChain(): void
    {
        $pki = TestPki::get() ?? self::markTestSkipped('OpenSSL 3 is not installed');
        $pki->run(
            'req',
            '-new',
            '-x509',
            '-newkey',
            'rsa:2048',
            '-nodes',
            '-keyout',
            'sha1.key',
            '-subj',
            '/CN=Old',
            '-days',
            '30',
            '-config',
            'openssl.cnf',
            '-sha1',
            '-out',
            'sha1.crt',
        );
        $certificate = $pki->certificate('sha1');

        self::assertTrue($certificate->isSelfSigned());
        self::assertFalse($certificate->isIssuedBy($certificate));
    }

    /**
     * Other algorithms only need an implementation of the interface.
     */
    public function testRegisteredAlgorithmIsUsed(): void
    {
        $algorithm = new class implements SignatureAlgorithm {
            private const OID = '1.3.6.1.4.1.99999.1';

            public function getName(): string
            {
                return 'Test';
            }

            public function supportsPublicKey(string $publicKeyInfo): bool
            {
                return Asn1Node::parse($publicKeyInfo)->getSequence()[0]->getSequence()[0]->toOid() === self::OID;
            }

            public function supportsSignature(string $oid): bool
            {
                return $oid === self::OID;
            }

            public function getDefaultDigest(string $publicKeyInfo): string
            {
                return 'sha512';
            }

            public function loadPrivateKey(string $privateKey, string $password, string $publicKeyInfo): object
            {
                return new \stdClass();
            }

            public function getAlgorithmIdentifier(string $digest): string
            {
                return Der::sequence(Der::oid(self::OID));
            }

            public function sign(string $message, string $digest, object $privateKey): string
            {
                return strrev($message);
            }

            public function verify(
                string $message,
                string $signature,
                string $algorithmIdentifier,
                string $publicKeyInfo,
                ?string $digest = null,
            ): bool {
                return $signature === strrev($message);
            }
        };
        $public = Der::sequence($algorithm->getAlgorithmIdentifier(''), Der::encode(Der::BIT_STRING, "\x00"));
        SignatureAlgorithms::register($algorithm);

        self::assertSame($algorithm, SignatureAlgorithms::forPublicKey($public));
        self::assertTrue(SignatureAlgorithms::verify('abc', 'cba', $algorithm->getAlgorithmIdentifier(''), $public));
        self::assertInstanceOf(
            EcdsaAlgorithm::class,
            SignatureAlgorithms::forPublicKey(self::certificate()->getPublicKeyInfo()),
        );
    }
}
