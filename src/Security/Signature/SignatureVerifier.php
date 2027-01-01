<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

use PdfLib\Parser\Lexer;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\ObjectParser;
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\XrefParser;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Cms\SignedData;
use PdfLib\Security\Signature\Experimental\MlDsa;
use PdfLib\Security\Signature\Experimental\PostQuantumLayer;
use PdfLib\Security\Signature\Pdf\RevisionComparer;
use PdfLib\Security\Signature\Pdf\SignatureFieldNode;
use PdfLib\Security\Signature\Pdf\SignedDocument;

/**
 * Verifies the signatures of a PDF document.
 *
 * Three questions are answered separately for each signature: whether the signed
 * bytes are intact, whether the signature covers the document as it is now, and
 * whether the signer is trusted. Nothing is fetched from the network; revocation
 * is checked with the data in the document.
 *
 * @example
 * ```php
 * $verifier = new SignatureVerifier([Certificate::fromFile('root.pem')]);
 * $result = $verifier->verify($pdf);
 * if ($result['valid'] && $result['trusted']) {
 *     echo "Signed by {$result['signer']}";
 * }
 * ```
 *
 * @phpstan-type TrustResult array{
 *     status: 'trusted'|'untrusted'|'not_checked',
 *     chain: list<string>,
 *     revocation: 'good'|'revoked'|'unknown'|'not_checked',
 *     errors: list<string>
 * }
 * @phpstan-type TimestampResult array{
 *     valid: bool,
 *     time: \DateTimeImmutable|null,
 *     server: string|null,
 *     trusted: bool|null,
 *     errors: list<string>
 * }
 * @phpstan-type PostQuantumResult array{
 *     mode: 'none'|'pure'|'hybrid',
 *     status: 'missing'|'invalid'|'valid',
 *     protected: bool,
 *     algorithm: string|null,
 *     signer: string|null,
 *     certificate: Certificate|null,
 *     trust: TrustResult,
 *     errors: list<string>
 * }
 * @phpstan-type SignatureResult array{
 *     field: string,
 *     type: 'signature'|'timestamp',
 *     subFilter: string|null,
 *     intact: bool,
 *     coversWholeDocument: bool,
 *     laterChanges: 'none'|'validation-data'|'signatures'|'form-fields'|'other',
 *     changesPermitted: bool|null,
 *     certificationLevel: int,
 *     signer: string|null,
 *     claimedName: string|null,
 *     signTime: string|null,
 *     reason: string|null,
 *     location: string|null,
 *     contactInfo: string|null,
 *     certificate: Certificate|null,
 *     timestamp: TimestampResult|null,
 *     trust: TrustResult,
 *     postQuantum: PostQuantumResult|null,
 *     errors: list<string>
 * }
 * @phpstan-type VerificationResult array{
 *     valid: bool,
 *     signer: string|null,
 *     signTime: string|null,
 *     reason: string|null,
 *     errors: list<string>,
 *     coversWholeDocument: bool,
 *     trusted: bool,
 *     postQuantumProtected: bool,
 *     signatures: list<SignatureResult>
 * }
 */
final class SignatureVerifier
{
    private const MAX_SIGNATURES = 200;

    private const TRUST_NOT_CHECKED = [
        'status' => 'not_checked',
        'chain' => [],
        'revocation' => 'not_checked',
        'errors' => [],
    ];

    /** Bytes to read after /Contents to find the end of the signature dictionary */
    private const DICTIONARY_TAIL = 1048576;

    /** @var array<int, Certificate> */
    private array $certificates = [];

    /** @var array<int, string> */
    private array $documentSigningPurposes = Certificate::DOCUMENT_SIGNING_PURPOSES;

    /**
     * @param array<int, Certificate> $trustedRoots Certificates that end a chain of trust
     */
    public function __construct(private readonly array $trustedRoots = []) {}

    /**
     * Add an untrusted certificate that may be needed to build a chain.
     */
    public function addCertificate(Certificate $certificate): self
    {
        $this->certificates[] = $certificate;

        return $this;
    }

    /**
     * Set which purposes make a certificate suitable for signing documents.
     *
     * Only matters for certificates with an extended key usage extension: one of its
     * purposes has to be in the list, or the signer is not trusted. By default these are
     * document signing, e-mail protection and "any", see Certificate::DOCUMENT_SIGNING_PURPOSES.
     *
     * @param array<int, string> $purposes Object identifiers
     */
    public function setDocumentSigningPurposes(array $purposes): self
    {
        $this->documentSigningPurposes = $purposes;

        return $this;
    }

    /**
     * Verify all signatures of a document.
     *
     * The entries at the top describe the document and its newest signature:
     *
     * - valid: all signatures are intact, and after each of them nothing was added but
     *   further signatures and validation data. Filled form fields are accepted only after a
     *   certification that allows them, not after an ordinary signature. Signing a changed
     *   document again does not make it valid. Says nothing about who signed. Files with wrong cross-reference
     *   entries are never valid, since readers may show different things.
     * - trusted: all signer certificates lead to a trusted root and none is revoked.
     * - coversWholeDocument: the newest signature covers the file to the last byte.
     * - signer: name in the certificate of the newest signature, null if it is not intact.
     * - signTime, reason: as stated by the signer. A proven time is in "timestamp".
     * - errors: everything that is wrong, with the name of the field.
     * - postQuantumProtected: EXPERIMENTAL, always false unless MlDsa::enable() was called.
     *   True if the document is valid and every signature is "protected", see below.
     *
     * "signatures" has one entry per signature in document order, in which:
     *
     * - type: "timestamp" for a document timestamp, otherwise "signature".
     * - intact: the signed bytes and the signature value match.
     * - laterChanges: what was appended afterwards: "none", "validation-data", "signatures"
     *   (also together with validation data), "form-fields" (also together with the ones
     *   before) or "other", which is all that is not known to be harmless. New signatures
     *   can have a visible appearance anywhere on a page, so look at who made them. What a
     *   filled field shows need not be the same as its value.
     * - changesPermitted: whether a certification allows the later changes; null if
     *   that depends on details this class does not analyse.
     * - certificationLevel: 0, or the DocMDP level 1 to 3.
     * - claimedName: the name in the signature dictionary, which the signer chose freely.
     * - timestamp: result for the signature timestamp, null if there is none.
     * - trust: "not_checked" without trusted roots. Revocation is "unknown" if the
     *   document has no usable data.
     * - postQuantum: EXPERIMENTAL, null (not checked) unless MlDsa::enable() was called, and
     *   for timestamps. The PDF standard does not define this layer yet, common PDF viewers
     *   cannot validate it, and it may change. All other entries describe the ordinary
     *   signature, whatever the state of this layer.
     *   - mode: "hybrid" for an ML-DSA countersignature, "pure" if the signature itself
     *     uses ML-DSA, "none" if there is neither or the signature is unreadable.
     *   - status: "missing" also if the layer was removed, which nobody can tell apart.
     *     "valid" says nothing about who signed.
     *   - protected: the layer is valid, the ML-DSA certificate leads to a trusted root
     *     through ML-DSA certificates only, and it has the same subject as the signer.
     *
     * @return array<string, mixed>
     *
     * @phpstan-return VerificationResult
     */
    public function verify(string $content): array
    {
        try {
            $document = new SignedDocument(PdfParser::parseString($content));
            if ($document->parser->isEncrypted()) {
                return self::failure('Signatures of encrypted documents cannot be verified');
            }
            $fields = array_filter(
                $document->getFields(),
                static fn(SignatureFieldNode $field): bool => $field->isSignature() && $field->dictionary->has('V'),
            );
        } catch (\Throwable $e) {
            return self::failure('Could not read the document: ' . $e->getMessage());
        }

        if ($fields === []) {
            return self::failure('No signature found in document');
        }
        if (count($fields) > self::MAX_SIGNATURES) {
            return self::failure('The document has too many signatures');
        }

        $comparer = new RevisionComparer($content, $document->parser);
        $used = [];
        $signatures = [];
        $newest = null;
        $newestEnd = -1;
        $errors = [];
        $isValid = $isTrusted = $isProtected = true;
        foreach ($fields as $field) {
            $value = $field->dictionary->get('V');
            $number = $value instanceof PdfReference ? $value->getObjectNumber() : 0;
            [$result, $end] = $this->verifyField($content, $document, $field, $comparer, isset($used[$number]));
            $used[$number] = true;
            $signatures[] = $result;
            if ($result['type'] === 'signature' && $end > $newestEnd) {
                $newest = $result;
                $newestEnd = $end;
            }
            foreach ($result['errors'] as $error) {
                $errors[] = "{$result['field']}: $error";
            }
            $isChanged = match ($result['laterChanges']) {
                RevisionComparer::OTHER => true,
                RevisionComparer::FORM_FIELDS => $result['changesPermitted'] !== true,
                default => false,
            };
            $isValid = $isValid && $result['intact'] && $result['changesPermitted'] !== false && !$isChanged;
            if ($result['intact'] && $isChanged) {
                $errors[] = "{$result['field']}: The document was changed after this signature";
            }
            $isTrusted = $isTrusted && $result['intact'] && $result['trust']['status'] === 'trusted';
            if ($result['type'] === 'signature') {
                $isProtected = $isProtected && $result['intact'] && ($result['postQuantum']['protected'] ?? false);
            }
        }

        if ($newest === null) {
            $isValid = false;
            $errors[] = 'The document has no signature, only a timestamp';
        }

        if ($comparer->isIncomplete()) {
            $errors[] = 'The document is too large to compare all its revisions, so some changes may be harmless';
        }

        $wrong = $document->parser->findWrongEntry();
        if ($wrong !== null || $document->parser->wasRepaired()) {
            $isValid = false;
            $errors[] = 'The cross-reference data of the document is damaged'
                . ($wrong === null ? '' : ", the entry of object $wrong is wrong");
        }

        return [
            'valid' => $isValid,
            'signer' => $newest['signer'] ?? null,
            'signTime' => $newest['signTime'] ?? null,
            'reason' => $newest['reason'] ?? null,
            'errors' => $errors,
            'coversWholeDocument' => $newest['coversWholeDocument'] ?? false,
            'trusted' => $isTrusted,
            'postQuantumProtected' => $isValid && $isProtected,
            'signatures' => $signatures,
        ];
    }

    /**
     * Get the result for a document that could not be checked at all.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @phpstan-return VerificationResult
     */
    public static function failure(string $error): array
    {
        return [
            'valid' => false,
            'signer' => null,
            'signTime' => null,
            'reason' => null,
            'errors' => [$error],
            'coversWholeDocument' => false,
            'trusted' => false,
            'postQuantumProtected' => false,
            'signatures' => [],
        ];
    }

    /**
     * @return array{SignatureResult, int} Result and end of the signed revision
     */
    private function verifyField(
        string $content,
        SignedDocument $document,
        SignatureFieldNode $field,
        RevisionComparer $comparer,
        bool $isReused,
    ): array {
        $result = [
            'field' => $field->name,
            'type' => 'signature',
            'subFilter' => null,
            'intact' => false,
            'coversWholeDocument' => false,
            'laterChanges' => RevisionComparer::OTHER,
            'changesPermitted' => null,
            'certificationLevel' => 0,
            'signer' => null,
            'claimedName' => null,
            'signTime' => null,
            'reason' => null,
            'location' => null,
            'contactInfo' => null,
            'certificate' => null,
            'timestamp' => null,
            'trust' => self::TRUST_NOT_CHECKED,
            'postQuantum' => MlDsa::isEnabled() ? self::createPostQuantumResult('none', 'invalid') : null,
            'errors' => [],
        ];
        $end = -1;

        try {
            if ($isReused) {
                throw new SignatureException('The signature belongs to another field');
            }
            $value = $field->dictionary->get('V');
            $signature = $document->getDictionary($value)
                ?? throw new SignatureException('The signature dictionary is missing');
            $result['subFilter'] = $document->getName($signature->get('SubFilter'));
            $result['type'] = $result['subFilter'] === 'ETSI.RFC3161' ? 'timestamp' : 'signature';
            $result['claimedName'] = $document->getText($signature->get('Name'));
            $time = $document->getText($signature->get('M'));
            $result['signTime'] = $time === null ? null : (string) preg_replace('/^D:/', '', $time);
            $result['reason'] = $document->getText($signature->get('Reason'));
            $result['location'] = $document->getText($signature->get('Location'));
            $result['contactInfo'] = $document->getText($signature->get('ContactInfo'));
            $result['certificationLevel'] = $document->getDocMdpLevel($signature) ?? 0;

            if (!$value instanceof PdfReference) {
                throw new SignatureException('The signature dictionary is not an indirect object');
            }
            [$start, $resume, $end] = $this->readByteRange($content, $document, $signature, $value);
            $cms = $this->readContents($document, $signature);

            if ($result['type'] === 'timestamp') {
                $result['postQuantum'] = null;
                $result = $this->verifyDocumentTimestamp($result, $content, $start, $resume, $end, $cms, $document);
            } else {
                $result = $this->verifySignature($result, $content, $start, $resume, $end, $cms, $document);
            }

            $result['intact'] = true;
            $result['signer'] = $result['certificate']?->getSubjectName();
            $result['coversWholeDocument'] = $end === strlen($content);
            $result['laterChanges'] = $comparer->compare($end);
            if ($result['certificationLevel'] > 0) {
                $allowsNothing = $result['certificationLevel'] === SignatureField::TYPE_CERTIFY_NO_CHANGES;
                $result['changesPermitted'] = match ($result['laterChanges']) {
                    RevisionComparer::SIGNATURES => !$allowsNothing,
                    RevisionComparer::FORM_FIELDS => match (true) {
                        $allowsNothing => false,
                        $document->locksFields($signature) => null,
                        default => true,
                    },
                    RevisionComparer::OTHER => $allowsNothing ? false : null,
                    default => true,
                };
                if ($result['changesPermitted'] === false) {
                    $result['errors'][] = 'The certification does not allow the later changes';
                }
            }
        } catch (\Throwable $e) {
            // Parsers may fail in many ways on damaged files. All of them mean: not intact.
            $result['errors'][] = $e->getMessage();
            if (($result['postQuantum']['status'] ?? null) === 'invalid') {
                $result['postQuantum']['errors'][] = 'The signature is not intact';
            }
        }

        return [$result, $end];
    }

    /**
     * Check the shape of /ByteRange: everything up to a certain position is signed,
     * except the value of /Contents in this very dictionary.
     *
     * @return array{int, int, int} Start and end of the gap, end of the signed part
     */
    private function readByteRange(
        string $content,
        SignedDocument $document,
        PdfDictionary $signature,
        PdfReference $reference,
    ): array {
        $range = [];
        foreach ($document->getItems($signature->get('ByteRange')) as $number) {
            if (!$number instanceof PdfNumber || !$number->isInteger() || $number->toInt() < 0) {
                throw new SignatureException('Invalid ByteRange');
            }
            $range[] = $number->toInt();
        }
        if (count($range) !== 4) {
            throw new SignatureException('The ByteRange does not have four numbers');
        }

        [$first, $start, $resume, $rest] = $range;
        $size = strlen($content);
        if ($first !== 0 || $start < 1 || $resume < $start + 2 || $resume > $size || $rest < 1 || $rest > $size - $resume) {
            throw new SignatureException('The ByteRange does not match the file');
        }

        // The gap has to be one hexadecimal string with its delimiters.
        $digits = $resume - $start - 2;
        if ($content[$start] !== '<' || $content[$resume - 1] !== '>'
            || strspn($content, '0123456789abcdefABCDEF', $start + 1, $digits) !== $digits) {
            throw new SignatureException('The ByteRange leaves out more than the signature value');
        }

        $entry = $document->parser->getXref()[$reference->getObjectNumber()] ?? null;
        if ($entry === null || $entry['type'] !== XrefParser::ENTRY_IN_USE || $entry['offset'] >= $start) {
            throw new SignatureException('The ByteRange belongs to another signature');
        }

        // Put a marker into the gap and read the object again: it has to come back as /Contents.
        $marker = bin2hex(random_bytes(16));
        $lexer = new Lexer(
            substr($content, $entry['offset'], $start - $entry['offset'])
            . "($marker)"
            . substr($content, $resume, self::DICTIONARY_TAIL),
        );
        $object = (new ObjectParser($lexer))->parseIndirectObject();
        $value = $object['object'] instanceof PdfDictionary ? $object['object']->get('Contents') : null;
        if ($object['objectNumber'] !== $reference->getObjectNumber()
            || !$value instanceof PdfString || $value->getValue() !== $marker) {
            throw new SignatureException('The ByteRange leaves out something else than the signature value');
        }

        return [$start, $resume, $resume + $rest];
    }

    /**
     * Get the signature value without the padding.
     */
    private function readContents(SignedDocument $document, PdfDictionary $signature): string
    {
        $contents = $document->resolve($signature->get('Contents'));
        if (!$contents instanceof PdfString) {
            throw new SignatureException('The signature value is missing');
        }

        $bytes = $contents->getValue();
        $length = Asn1Node::parsePrefix($bytes)->getLength();
        if (strspn($bytes, "\x00", $length) !== strlen($bytes) - $length) {
            throw new SignatureException('There is unexpected data after the signature value');
        }

        return substr($bytes, 0, $length);
    }

    /**
     * @param SignatureResult $result Shows the state of the post-quantum layer also after an exception
     *
     * @param-out SignatureResult $result
     *
     * @return SignatureResult
     */
    private function verifySignature(
        array &$result,
        string $content,
        int $start,
        int $resume,
        int $end,
        string $cms,
        SignedDocument $document,
    ): array {
        if (!in_array($result['subFilter'], ['ETSI.CAdES.detached', 'adbe.pkcs7.detached'], true)) {
            throw new SignatureException("Unsupported signature format: {$result['subFilter']}");
        }

        $signedData = SignedData::parse($cms);
        if ($signedData->content !== null) {
            throw new SignatureException('The signature is for embedded data, not for the document');
        }

        $certificate = $signedData->getSignerCertificate($this->certificates);
        $signer = $signedData->signer;
        $counterSignatures = [];
        if ($result['postQuantum'] !== null) {
            // Invalid until everything has been checked.
            $counterSignatures = PostQuantumLayer::findCounterSignatures($signedData);
            $result['postQuantum'] = match (true) {
                MlDsa::getParameterSet($certificate->getPublicKeyInfo()) !== null
                    => self::createPostQuantumResult('pure', 'invalid'),
                $counterSignatures !== [] => self::createPostQuantumResult('hybrid', 'invalid'),
                default => self::createPostQuantumResult('none', 'missing'),
            };
        }
        $signer->verify(
            $certificate,
            SignedData::DATA,
            self::hash($signer->getDigestAlgorithm(), $content, $start, $resume, $end),
            $result['subFilter'] === 'ETSI.CAdES.detached',
        );
        $result['certificate'] = $certificate;

        $time = null;
        $token = $signer->getTimestampToken();
        if ($token !== null) {
            $result['timestamp'] = $this->verifyTimestamp($token, $signer->getSignature(), $document);
            $time = $result['timestamp']['trusted'] === true ? $result['timestamp']['time'] : null;
        }

        $path = null;
        $result['trust'] = $this->checkSignerTrust($certificate, $signedData->certificates, $document, $time, $path);

        if (($result['postQuantum']['mode'] ?? null) === 'pure') {
            // A timestamp made with RSA or ECDSA proves no time here, so the certificate has to be valid now.
            $trust = $time === null
                ? $result['trust']
                : $this->checkSignerTrust($certificate, $signedData->certificates, $document, null, $path);
            $result['postQuantum'] = self::completePostQuantumResult('pure', $certificate, $trust, $path);
        } elseif ($counterSignatures !== []) {
            $result['postQuantum'] = $this->verifyCounterSignatures(
                $counterSignatures,
                $signedData,
                $certificate,
                $document,
            );
        }

        return $result;
    }

    /**
     * Check the ML-DSA countersignatures of a signature that is intact.
     *
     * One good countersignature is enough, whatever somebody may have added to it.
     *
     * @param non-empty-list<Asn1Node> $counterSignatures
     *
     * @return PostQuantumResult
     */
    private function verifyCounterSignatures(
        array $counterSignatures,
        SignedData $data,
        Certificate $certificate,
        SignedDocument $document,
    ): array {
        $best = null;
        $errors = [];
        foreach ($counterSignatures as $node) {
            try {
                $counterSigner = PostQuantumLayer::verifyCounterSignature(
                    $node,
                    $data,
                    $certificate,
                    $this->certificates,
                );
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
                continue;
            }

            // The time of a countersignature is not proven, so the certificate has to be valid now.
            $path = null;
            $trust = $this->checkSignerTrust($counterSigner, $data->certificates, $document, null, $path);
            $result = self::completePostQuantumResult('hybrid', $counterSigner, $trust, $path);
            if (!PostQuantumLayer::hasSameSubject($counterSigner, $certificate)) {
                $result['protected'] = false;
                $result['errors'][] = 'The ML-DSA certificate has another subject than the signer certificate';
            }
            if ($result['protected']) {
                return $result;
            }
            $best ??= $result;
        }

        if ($best !== null) {
            return $best;
        }
        $result = self::createPostQuantumResult('hybrid', 'invalid');
        $result['errors'] = $errors;

        return $result;
    }

    /**
     * @param 'none'|'pure'|'hybrid' $mode
     * @param 'missing'|'invalid' $status
     *
     * @return PostQuantumResult
     */
    private static function createPostQuantumResult(string $mode, string $status): array
    {
        return [
            'mode' => $mode,
            'status' => $status,
            'protected' => false,
            'algorithm' => null,
            'signer' => null,
            'certificate' => null,
            'trust' => self::TRUST_NOT_CHECKED,
            'errors' => [],
        ];
    }

    /**
     * Describe an ML-DSA layer whose signature is valid.
     *
     * @param 'pure'|'hybrid' $mode
     * @param TrustResult $trust
     * @param non-empty-list<Certificate>|null $path Chain to the trusted root, if there is one
     *
     * @return PostQuantumResult
     */
    private static function completePostQuantumResult(
        string $mode,
        Certificate $certificate,
        array $trust,
        ?array $path,
    ): array {
        $isTrusted = $trust['status'] === 'trusted' && $path !== null;
        $isPostQuantumPath = $path !== null && PostQuantumLayer::isPostQuantumPath($path);
        $errors = [];
        if (!$isTrusted) {
            $errors[] = 'The ML-DSA certificate is not known to be trusted';
        } elseif (!$isPostQuantumPath) {
            $errors[] = 'The ML-DSA certificate was issued with another algorithm, which a quantum computer may break';
        }

        return [
            'mode' => $mode,
            'status' => 'valid',
            'protected' => $isTrusted && $isPostQuantumPath,
            'algorithm' => MlDsa::getParameterSet($certificate->getPublicKeyInfo()),
            'signer' => $certificate->getSubjectName(),
            'certificate' => $certificate,
            'trust' => $trust,
            'errors' => $errors,
        ];
    }

    /**
     * Like checkTrust(), and the certificate has to be meant for signatures.
     *
     * @param array<int, Certificate> $embedded
     * @param non-empty-list<Certificate>|null $path
     *
     * @param-out non-empty-list<Certificate>|null $path
     *
     * @return TrustResult
     */
    private function checkSignerTrust(
        Certificate $certificate,
        array $embedded,
        SignedDocument $document,
        ?\DateTimeImmutable $time,
        ?array &$path,
    ): array {
        $trust = $this->checkTrust($certificate, $embedded, $document, $time, $path);
        if (!$certificate->canSignDocuments($this->documentSigningPurposes)) {
            $trust['errors'][] = 'The certificate is not meant for signatures of documents';
            if ($trust['status'] === 'trusted') {
                $trust['status'] = 'untrusted';
            }
        }

        return $trust;
    }

    /**
     * @param SignatureResult $result
     *
     * @return SignatureResult
     */
    private function verifyDocumentTimestamp(
        array $result,
        string $content,
        int $start,
        int $resume,
        int $end,
        string $cms,
        SignedDocument $document,
    ): array {
        $token = TimestampToken::fromDer($cms);
        $result['certificate'] = $token->verifyHash(
            self::hash($token->getHashAlgorithm(), $content, $start, $resume, $end),
            $this->certificates,
        );
        $result['trust'] = $this->checkTrust(
            $result['certificate'],
            $token->getCertificates(),
            $document,
            $token->getTime(),
        );
        $result['timestamp'] = [
            'valid' => true,
            'time' => $token->getTime(),
            'server' => $result['certificate']->getSubjectName(),
            'trusted' => $this->trustedRoots === [] ? null : $result['trust']['status'] === 'trusted',
            'errors' => $result['trust']['errors'],
        ];

        return $result;
    }

    /**
     * @return TimestampResult
     */
    private function verifyTimestamp(string $der, string $signature, SignedDocument $document): array
    {
        $result = ['valid' => false, 'time' => null, 'server' => null, 'trusted' => null, 'errors' => []];
        try {
            $token = TimestampToken::fromDer($der);
            $certificate = $token->verify($signature, $this->certificates);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $result['errors'][] = $e->getMessage();

            return $result;
        }

        $trust = $this->checkTrust($certificate, $token->getCertificates(), $document, $token->getTime());

        return [
            'valid' => true,
            'time' => $token->getTime(),
            'server' => $certificate->getSubjectName(),
            'trusted' => $this->trustedRoots === [] ? null : $trust['status'] === 'trusted',
            'errors' => $trust['errors'],
        ];
    }

    /**
     * Look for a chain to a trusted root and for revocations.
     *
     * @param array<int, Certificate> $embedded
     * @param \DateTimeImmutable|null $time Proven time of the signature, otherwise now
     * @param non-empty-list<Certificate>|null $path Receives the chain, if there is one
     *
     * @param-out non-empty-list<Certificate>|null $path
     *
     * @return TrustResult
     */
    private function checkTrust(
        Certificate $certificate,
        array $embedded,
        SignedDocument $document,
        ?\DateTimeImmutable $time,
        ?array &$path = null,
    ): array {
        $path = null;
        $result = self::TRUST_NOT_CHECKED;
        if ($this->trustedRoots === []) {
            return $result;
        }

        $time ??= new \DateTimeImmutable();
        $result['status'] = 'untrusted';
        try {
            $validator = new LtvValidator();
            $candidates = [...$embedded, ...$this->certificates];
            foreach ($document->getValidationData('Certs') as $item) {
                $candidates[] = Certificate::fromDer($item['data']);
            }
            foreach ($document->getValidationData('OCSPs') as $item) {
                $validator->addOcspResponse($item['data']);
            }
            foreach ($document->getValidationData('CRLs') as $item) {
                $validator->addCrl($item['data']);
            }

            $path = CertificatePath::find($certificate, $this->trustedRoots, $candidates, $time);
            $result['chain'] = array_map(static fn(Certificate $item): string => $item->getSubjectName(), $path);
            foreach ($path as $item) {
                $validator->addCertificate($item);
            }

            $result['revocation'] = 'good';
            foreach (array_slice($path, 0, -1) as $item) {
                $status = $validator->checkRevocation($item, $time);
                if ($status['status'] === LtvValidator::CERT_REVOKED) {
                    $result['revocation'] = 'revoked';
                    throw new SignatureException("{$item->getSubjectName()}: {$status['message']}");
                }
                if ($status['status'] !== LtvValidator::CERT_GOOD) {
                    $result['revocation'] = 'unknown';
                }
            }
            $result['status'] = 'trusted';
        } catch (\RuntimeException|\InvalidArgumentException|\PdfLib\Exception\PdfException $e) {
            $result['errors'][] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Hash the document without the signature value.
     */
    private static function hash(string $algorithm, string $content, int $start, int $resume, int $end): string
    {
        $hash = hash_init($algorithm);
        hash_update($hash, substr($content, 0, $start));
        hash_update($hash, substr($content, $resume, $end - $resume));

        return hash_final($hash, true);
    }
}
