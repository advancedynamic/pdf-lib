<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Cms;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\SignatureException;

/**
 * Reads a CMS SignedData message (RFC 5652, 5.1).
 *
 * @internal
 */
final class SignedData
{
    public const OID = '1.2.840.113549.1.7.2';
    public const DATA = '1.2.840.113549.1.7.1';

    private const MAX_CERTIFICATES = 50;

    /**
     * @param string|null $content Embedded content; null for detached signatures
     * @param list<Certificate> $certificates
     */
    private function __construct(
        public readonly string $contentType,
        public readonly ?string $content,
        public readonly array $certificates,
        public readonly SignerInfo $signer,
    ) {}

    /**
     * Parse a message with exactly one signer, which is all that PDF and RFC 3161 allow.
     */
    public static function parse(string $der): self
    {
        return self::fromNode(Asn1Node::parse($der));
    }

    public static function fromNode(Asn1Node $node): self
    {
        $info = $node->getSequence(2);
        if ($info[0]->toOid() !== self::OID) {
            throw new SignatureException('The CMS message is not signed data');
        }

        $fields = $info[1]->getOnlyChild()->getSequence(4);
        $encapsulated = $fields[2]->getSequence();
        $content = isset($encapsulated[1])
            ? $encapsulated[1]->getOnlyChild()->expect(Der::OCTET_STRING)->getContent()
            : null;

        $certificates = [];
        foreach (array_slice($fields, 3, -1) as $field) {
            if ($field->isContext(0)) {
                $certificates = self::readCertificates($field);
            }
        }

        $signers = $fields[count($fields) - 1]->expect(Der::SET)->getChildren();
        if (count($signers) !== 1) {
            throw new SignatureException('The CMS message must have exactly one signer');
        }

        return new self($encapsulated[0]->toOid(), $content, $certificates, new SignerInfo($signers[0]));
    }

    /**
     * Get the certificate of the signer.
     *
     * @param array<int, Certificate> $additional Certificates to search besides the embedded ones
     */
    public function getSignerCertificate(array $additional = []): Certificate
    {
        return $this->signer->findCertificate([...$this->certificates, ...$additional])
            ?? throw new SignatureException('The signer certificate is missing');
    }

    /**
     * @return list<Certificate>
     */
    private static function readCertificates(Asn1Node $node): array
    {
        $certificates = [];
        foreach ($node->getChildren() as $child) {
            if ($child->getTag() !== Der::SEQUENCE) {
                continue; // Attribute certificates and other formats.
            }
            if (count($certificates) === self::MAX_CERTIFICATES) {
                throw new SignatureException('The CMS message has too many certificates');
            }
            try {
                $certificates[] = Certificate::fromDer($child->getDer());
            } catch (\InvalidArgumentException $e) {
                throw new SignatureException('The CMS message has a damaged certificate', 0, $e);
            }
        }

        return $certificates;
    }
}
