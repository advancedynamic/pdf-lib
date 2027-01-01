<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Algorithm;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\SignatureException;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;

/**
 * RSA signatures: signs with PKCS#1 v1.5, verifies PKCS#1 v1.5 and PSS.
 */
final class RsaAlgorithm implements SignatureAlgorithm
{
    private const RSA_ENCRYPTION = '1.2.840.113549.1.1.1';
    private const RSA_PSS = '1.2.840.113549.1.1.10';
    private const MGF1 = '1.2.840.113549.1.1.8';

    private const SIGNATURE_OIDS = [
        'sha256' => '1.2.840.113549.1.1.11',
        'sha384' => '1.2.840.113549.1.1.12',
        'sha512' => '1.2.840.113549.1.1.13',
    ];

    /**
     * Shorter keys can be broken in practice.
     */
    private const MINIMUM_BITS = 1024;

    public function getName(): string
    {
        return 'RSA';
    }

    public function supportsPublicKey(string $publicKeyInfo): bool
    {
        $oid = Asn1Node::parse($publicKeyInfo)->getSequence(2)[0]->getSequence()[0]->toOid();

        return $oid === self::RSA_ENCRYPTION;
    }

    public function supportsSignature(string $oid): bool
    {
        return $oid === self::RSA_ENCRYPTION
            || $oid === self::RSA_PSS
            || in_array($oid, self::SIGNATURE_OIDS, true);
    }

    public function getDefaultDigest(string $publicKeyInfo): string
    {
        return 'sha256';
    }

    public function loadPrivateKey(
        string $privateKey,
        #[\SensitiveParameter]
        string $password,
        string $publicKeyInfo,
    ): object {
        $this->checkKeySize($publicKeyInfo);

        return OpenSslKey::loadPrivate($privateKey, $password, $publicKeyInfo);
    }

    public function getAlgorithmIdentifier(string $digest): string
    {
        $oid = self::SIGNATURE_OIDS[$digest]
            ?? throw new SignatureException("RSA signatures with $digest are not supported");

        return Der::sequence(Der::oid($oid), Der::null());
    }

    public function sign(string $message, string $digest, object $privateKey): string
    {
        return OpenSslKey::sign($message, $digest, $privateKey);
    }

    public function verify(
        string $message,
        string $signature,
        string $algorithmIdentifier,
        string $publicKeyInfo,
        ?string $digest = null,
    ): bool {
        $this->checkKeySize($publicKeyInfo);

        $algorithm = Asn1Node::parse($algorithmIdentifier)->getSequence();
        $oid = $algorithm[0]->toOid();
        if ($oid === self::RSA_PSS) {
            return $this->verifyPss($message, $signature, $algorithm[1] ?? null, $publicKeyInfo, $digest);
        }

        $named = array_search($oid, self::SIGNATURE_OIDS, true);
        if ($named === false) {
            // Plain rsaEncryption: only CMS says which digest was used.
            $named = $digest ?? throw new SignatureException('The signature does not name a digest algorithm');
        }
        $this->checkDigest($named, $digest);

        return OpenSslKey::verify($message, $signature, $named, $publicKeyInfo);
    }

    private function verifyPss(
        string $message,
        string $signature,
        ?Asn1Node $parameters,
        string $publicKeyInfo,
        ?string $digest,
    ): bool {
        $hash = $maskHash = 'sha1';
        $saltLength = 20;
        foreach ($parameters?->expect(Der::SEQUENCE)->getChildren() ?? [] as $parameter) {
            $value = $parameter->getOnlyChild();
            if ($parameter->isContext(0)) {
                $hash = Digest::getName($value->getSequence()[0]->toOid());
            } elseif ($parameter->isContext(1)) {
                $mask = $value->getSequence(2);
                if ($mask[0]->toOid() !== self::MGF1) {
                    throw new SignatureException('Unsupported mask generation function');
                }
                $maskHash = Digest::getName($mask[1]->getSequence()[0]->toOid());
            } elseif ($parameter->isContext(2)) {
                $saltLength = $value->toInteger();
            } elseif (!$parameter->isContext(3) || $value->toInteger() !== 1) {
                throw new SignatureException('Invalid RSA-PSS parameters');
            }
        }

        Digest::getSecureName(Digest::getOid($hash));
        $this->checkDigest($hash, $digest);
        if ($saltLength > 512) {
            throw new SignatureException('Invalid RSA-PSS salt length');
        }

        $key = PublicKeyLoader::loadPublicKey(OpenSslKey::derToPem($publicKeyInfo));
        if (!$key instanceof RSA\PublicKey) {
            return false;
        }
        $key = $key->withPadding(RSA::SIGNATURE_PSS);
        $key = $key instanceof RSA\PublicKey ? $key->withHash($hash) : $key;
        $key = $key instanceof RSA\PublicKey ? $key->withMGFHash($maskHash) : $key;
        $key = $key instanceof RSA\PublicKey ? $key->withSaltLength($saltLength) : $key;

        return $key instanceof RSA\PublicKey && $key->verify($message, $signature) === true;
    }

    private function checkDigest(string $signatureDigest, ?string $cmsDigest): void
    {
        if ($cmsDigest !== null && $cmsDigest !== $signatureDigest) {
            throw new SignatureException('The signature and the message use different digest algorithms');
        }
        if (!isset(self::SIGNATURE_OIDS[$signatureDigest])) {
            throw new SignatureException("RSA signatures with $signatureDigest are not accepted");
        }
    }

    private function checkKeySize(string $publicKeyInfo): void
    {
        $bits = Asn1Node::parse($publicKeyInfo)->getSequence(2)[1]->toBitString();
        $modulus = ltrim(Asn1Node::parse($bits)->getSequence(2)[0]->expect(Der::INTEGER)->getContent(), "\x00");
        if (strlen($modulus) * 8 < self::MINIMUM_BITS) {
            throw new SignatureException('RSA keys below ' . self::MINIMUM_BITS . ' bits are not accepted');
        }
    }
}
