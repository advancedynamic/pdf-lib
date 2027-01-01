<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Experimental;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Cms\SignedData;
use PdfLib\Security\Signature\Cms\SignerInfo;
use PdfLib\Security\Signature\SignatureException;

/**
 * EXPERIMENTAL: finds and checks the ML-DSA layer of a signature.
 *
 * The PDF standard does not define such a layer yet, common PDF viewers cannot
 * validate it, and the format may change.
 *
 * @internal
 */
final class PostQuantumLayer
{
    private const MAX_COUNTER_SIGNATURES = 5;

    /**
     * Get the ML-DSA countersignatures without checking them.
     *
     * Those with other algorithms are left out. What cannot be read is included,
     * and verifyCounterSignature() will reject it.
     *
     * @return list<Asn1Node>
     */
    public static function findCounterSignatures(SignedData $data): array
    {
        $found = [];
        foreach ($data->signer->getCounterSignatures() as $node) {
            try {
                $oid = SignerInfo::readSignatureAlgorithm($node);
                $isMlDsa = in_array($oid, array_column(MlDsaAlgorithm::PARAMETER_SETS, 'oid'), true);
            } catch (SignatureException) {
                $isMlDsa = true;
            }
            if ($isMlDsa) {
                $found[] = $node;
            }
        }

        return array_slice($found, 0, self::MAX_COUNTER_SIGNATURES);
    }

    /**
     * Verify one countersignature and that it belongs to this very signature.
     *
     * The caller has to verify the first signature itself: this layer covers the
     * document only by way of it.
     *
     * @param Certificate $certificate Certificate of the first signature
     * @param array<int, Certificate> $additional Certificates to search besides the embedded ones
     *
     * @return Certificate Certificate of the countersigner, not checked for trust
     *
     * @throws SignatureException if anything does not match
     */
    public static function verifyCounterSignature(
        Asn1Node $node,
        SignedData $data,
        Certificate $certificate,
        array $additional,
    ): Certificate {
        $signer = new SignerInfo($node);
        $counterSigner = $signer->findCertificate([...$data->certificates, ...$additional])
            ?? throw new SignatureException('The ML-DSA certificate is missing');
        if (MlDsa::getParameterSet($counterSigner->getPublicKeyInfo()) === null) {
            throw new SignatureException('The countersignature was not made with an ML-DSA key');
        }
        $signer->verifyAsCounterSignature($counterSigner, $data->signer->getSignature(), $certificate);

        return $counterSigner;
    }

    /**
     * Compare the subjects, whatever string types they are encoded with.
     */
    public static function hasSameSubject(Certificate $first, Certificate $second): bool
    {
        $subject = $first->getParsedData()['subject'] ?? [];

        return $subject !== [] && $subject === ($second->getParsedData()['subject'] ?? []);
    }

    /**
     * Check that every key in a chain is an ML-DSA key.
     *
     * A certificate issued with RSA or ECDSA gives no protection: whoever can break
     * that could issue one for any ML-DSA key.
     *
     * @param non-empty-list<Certificate> $path
     */
    public static function isPostQuantumPath(array $path): bool
    {
        foreach ($path as $certificate) {
            if (MlDsa::getParameterSet($certificate->getPublicKeyInfo()) === null) {
                return false;
            }
        }

        return true;
    }
}
