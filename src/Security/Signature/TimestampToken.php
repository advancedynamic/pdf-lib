<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

use PdfLib\Security\Signature\Algorithm\Digest;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Cms\SignedData;

/**
 * An RFC 3161 timestamp token.
 */
final class TimestampToken
{
    private const TST_INFO = '1.2.840.113549.1.9.16.1.4';

    private SignedData $signedData;
    private string $content;
    private string $imprintAlgorithm;
    private string $imprint;
    private string $serialNumber;
    private ?string $nonce = null;
    private \DateTimeImmutable $time;

    private function __construct(private readonly string $der)
    {
        $this->signedData = SignedData::parse($der);
        if ($this->signedData->contentType !== self::TST_INFO || $this->signedData->content === null) {
            throw new SignatureException('The data is not a timestamp token');
        }

        $this->content = $this->signedData->content;
        $fields = Asn1Node::parse($this->content)->getSequence(5);
        if ($fields[0]->toInteger() !== 1) {
            throw new SignatureException('Unsupported timestamp version');
        }
        $imprint = $fields[2]->getSequence(2);
        $this->imprintAlgorithm = Digest::getName($imprint[0]->getSequence()[0]->toOid());
        $this->imprint = $imprint[1]->expect(Der::OCTET_STRING)->getContent();
        $this->serialNumber = $fields[3]->expect(Der::INTEGER)->getContent();
        $this->time = $fields[4]->expect(Der::GENERALIZED_TIME)->toTime();

        foreach (array_slice($fields, 5) as $field) {
            if ($field->getTag() === Der::INTEGER) {
                $this->nonce = $field->getDer();
            } elseif ($field->isContext(1)) {
                foreach (Certificate::parseExtensions(Asn1Node::parse(
                    Der::sequence($field->getContent()),
                )) as $oid => $extension) {
                    if ($extension['critical']) {
                        throw new SignatureException("The timestamp has an unsupported critical extension: $oid");
                    }
                }
            }
        }
    }

    /**
     * Parse a token. Nothing is verified yet, see verify().
     */
    public static function fromDer(string $der): self
    {
        return new self($der);
    }

    public function getDer(): string
    {
        return $this->der;
    }

    /**
     * Get the time the server states, in UTC.
     */
    public function getTime(): \DateTimeImmutable
    {
        return $this->time;
    }

    /**
     * Get the serial number as hexadecimal digits.
     */
    public function getSerialNumber(): string
    {
        return bin2hex($this->serialNumber);
    }

    public function getHashAlgorithm(): string
    {
        return $this->imprintAlgorithm;
    }

    /**
     * Get the DER-encoded INTEGER with the nonce of the request.
     *
     * @internal
     */
    public function getNonceDer(): ?string
    {
        return $this->nonce;
    }

    /**
     * Get the certificates in the token.
     *
     * @return array<int, Certificate>
     */
    public function getCertificates(): array
    {
        return $this->signedData->certificates;
    }

    /**
     * Verify that the token belongs to the data and was signed by a timestamp server.
     *
     * This does not say that the server can be trusted: check the returned
     * certificate with CertificatePath::find().
     *
     * @param string $data The timestamped data, not its hash
     * @param array<int, Certificate> $certificates Where to look for the certificate besides the token
     *
     * @return Certificate The certificate of the server
     *
     * @throws SignatureException if the token is not acceptable
     */
    public function verify(string $data, array $certificates = []): Certificate
    {
        return $this->verifyHash(hash($this->imprintAlgorithm, $data, true), $certificates);
    }

    /**
     * Like verify(), for a hash made with getHashAlgorithm().
     *
     * @param array<int, Certificate> $certificates
     */
    public function verifyHash(string $hash, array $certificates = []): Certificate
    {
        if (!hash_equals($hash, $this->imprint)) {
            throw new SignatureException('The timestamp belongs to other data');
        }

        $certificate = $this->signedData->getSignerCertificate($certificates);
        if (!$certificate->canTimestamp()) {
            throw new SignatureException('The certificate of the timestamp server is not meant for timestamps');
        }
        if (!$certificate->isValid($this->time)) {
            throw new SignatureException('The certificate of the timestamp server was not valid at that time');
        }

        $signer = $this->signedData->signer;
        $signer->verify(
            $certificate,
            self::TST_INFO,
            hash($signer->getDigestAlgorithm(), $this->content, true),
            true,
        );

        return $certificate;
    }
}
