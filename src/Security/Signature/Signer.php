<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithm;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Cms\CounterSigner;
use PdfLib\Security\Signature\Cms\SignedDataBuilder;
use PdfLib\Security\Signature\Http\HttpClient;
use PdfLib\Security\Signature\Pdf\PdfText;
use PdfLib\Security\Signature\Pdf\SignatureAppearance;
use PdfLib\Security\Signature\Pdf\SignatureFieldNode;
use PdfLib\Security\Signature\Pdf\SignedDocument;
use PdfLib\Security\Signature\Pdf\ValidationDataWriter;
use PdfLib\Writer\IncrementalWriter;
use PdfLib\Writer\PdfPlaceholder;

/**
 * PDF Digital Signature Generator - PAdES compliant.
 *
 * Supports:
 * - PAdES-B (Basic) - CMS signature with signing certificate
 * - PAdES-T (Timestamp) - Adds RFC 3161 timestamp
 * - PAdES-LTV (Long-Term Validation) - Adds OCSP/CRL responses, needs a timestamp
 *
 * The document is signed with an incremental update, so its bytes and existing
 * signatures stay as they are. sign() throws if a requested timestamp or
 * validation data cannot be obtained, see allowLowerLevel().
 *
 * @example
 * ```php
 * $signer = new Signer('document.pdf');
 * $signer->setCertificate('cert.pem', 'key.pem', 'password')
 *        ->addCertificateToChain(Certificate::fromFile('ca.pem'))
 *        ->setSignatureField(
 *            SignatureField::create('sig1')
 *                ->setPosition(100, 100)
 *                ->setSize(200, 50)
 *                ->setReason('Approval')
 *        )
 *        ->enableTimestamp('http://timestamp.digicert.com')
 *        ->enableLtv()
 *        ->signToFile('signed.pdf');
 * ```
 *
 * @phpstan-import-type VerificationResult from SignatureVerifier
 */
final class Signer
{
    // Signature levels
    public const LEVEL_B = 'PAdES-B';      // Basic
    public const LEVEL_T = 'PAdES-T';      // With timestamp
    public const LEVEL_LTV = 'PAdES-LTV';  // Long-term validation

    // Digest algorithms
    public const DIGEST_SHA256 = 'sha256';
    public const DIGEST_SHA384 = 'sha384';
    public const DIGEST_SHA512 = 'sha512';

    // Signature placeholder size (bytes)
    private const SIGNATURE_SIZE = 32768;

    private ?PdfParser $parser = null;
    private string $content = '';

    // Certificate and key
    private ?Certificate $certificate = null;
    private ?SignatureAlgorithm $algorithm = null;
    private ?object $privateKey = null;

    /** @var array<int, Certificate> Certificate chain */
    private array $certificateChain = [];

    // Signature field
    private ?SignatureField $signatureField = null;

    /** Whether the signer made up the field itself, so that it may choose the name */
    private bool $isDefaultField = true;

    // Options
    private ?string $digestAlgorithm = null;
    private ?TimestampClient $timestampClient = null;
    private ?LtvValidator $ltvValidator = null;
    private ?HttpClient $httpClient = null;
    private ?CounterSigner $counterSigner = null;
    private bool $allowLowerLevel = false;
    private int $reservedSize = self::SIGNATURE_SIZE;

    /** @var array<int, string> */
    private array $documentSigningPurposes = Certificate::DOCUMENT_SIGNING_PURPOSES;

    // Result of the last sign() call
    private ?string $signatureLevel = null;
    /** @var array<int, string> */
    private array $warnings = [];

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null) {
            $this->loadFile($filePath);
        }
    }

    /**
     * Create a new signer instance.
     */
    public static function create(?string $filePath = null): self
    {
        return new self($filePath);
    }

    /**
     * Load PDF from file.
     */
    public function loadFile(string $filePath): self
    {
        if (!file_exists($filePath)) {
            throw new \InvalidArgumentException("PDF file not found: $filePath");
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $filePath");
        }

        return $this->loadContent($content);
    }

    /**
     * Load PDF from string content.
     */
    public function loadContent(string $content): self
    {
        if (!str_starts_with($content, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF content');
        }

        $this->parser = PdfParser::parseString($content);
        $this->content = $content;
        $this->signatureLevel = null;
        $this->warnings = [];

        return $this;
    }

    /**
     * Set signing certificate from files.
     *
     * Further certificates in the certificate file are added to the chain.
     *
     * @param string $certPath Path to certificate PEM or DER file
     * @param string $keyPath Path to private key PEM file
     * @param string $password Private key password
     */
    public function setCertificate(
        string $certPath,
        string $keyPath,
        #[\SensitiveParameter]
        string $password = '',
    ): self {
        $certificate = is_file($certPath) ? file_get_contents($certPath) : false;
        if ($certificate === false) {
            throw new \InvalidArgumentException("Certificate file not found: $certPath");
        }
        $key = is_file($keyPath) ? file_get_contents($keyPath) : false;
        if ($key === false) {
            throw new \RuntimeException("Could not read private key: $keyPath");
        }

        if (!str_contains($certificate, '-----BEGIN CERTIFICATE-----')) {
            $certificate = Certificate::fromDer($certificate)->getPem();
        }

        return $this->setCertificateFromPem($certificate, $key, $password);
    }

    /**
     * Set signing certificate from PEM strings.
     *
     * Further certificates in the string are added to the chain.
     */
    public function setCertificateFromPem(
        string $certPem,
        #[\SensitiveParameter]
        string $keyPem,
        #[\SensitiveParameter]
        string $password = '',
    ): self {
        $certificates = Certificate::listFromPem($certPem);
        $certificate = array_shift($certificates);

        $this->useCertificate($certificate, $keyPem, $password);
        array_push($this->certificateChain, ...$certificates);

        return $this;
    }

    /**
     * Load the private key that belongs to a certificate.
     */
    private function useCertificate(
        Certificate $certificate,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        string $password,
    ): void {
        $publicKey = $certificate->getPublicKeyInfo();
        $algorithm = SignatureAlgorithms::forPublicKey($publicKey);

        $this->privateKey = $algorithm->loadPrivateKey($key, $password, $publicKey);
        $this->algorithm = $algorithm;
        $this->certificate = $certificate;
    }

    /**
     * Set signing certificate from PKCS#12 file.
     */
    public function setCertificateFromP12(
        string $p12Path,
        #[\SensitiveParameter]
        string $password,
    ): self {
        $p12Content = is_file($p12Path) ? file_get_contents($p12Path) : false;
        if ($p12Content === false) {
            throw new \RuntimeException("Could not read P12 file: $p12Path");
        }

        $certs = [];
        if (!openssl_pkcs12_read($p12Content, $certs, $password)) {
            throw new \RuntimeException('Invalid P12 file or password: ' . openssl_error_string());
        }

        if (!is_string($certs['cert'] ?? null) || !is_string($certs['pkey'] ?? null)) {
            throw new \RuntimeException('The P12 file has no certificate with a private key');
        }
        $this->useCertificate(Certificate::fromPem($certs['cert']), $certs['pkey'], '');

        // Add extra certificates to chain
        foreach (is_array($certs['extracerts'] ?? null) ? $certs['extracerts'] : [] as $extraCert) {
            if (is_string($extraCert)) {
                $this->certificateChain[] = Certificate::fromPem($extraCert);
            }
        }

        return $this;
    }

    /**
     * Add certificate to chain (for intermediate CAs).
     */
    public function addCertificateToChain(Certificate $certificate): self
    {
        $this->certificateChain[] = $certificate;
        return $this;
    }

    /**
     * Set signature field configuration.
     *
     * If the document already has an empty signature field with this name, that
     * field is signed and keeps its page and position. Any other field with the
     * same name makes sign() fail.
     */
    public function setSignatureField(SignatureField $field): self
    {
        $this->signatureField = $field;
        $this->isDefaultField = false;
        return $this;
    }

    /**
     * Create invisible signature (no visible field).
     */
    public function setInvisibleSignature(): self
    {
        $this->signatureField = SignatureField::create('Signature')
            ->setVisible(false)
            ->setSize(0, 0);
        $this->isDefaultField = true;
        return $this;
    }

    /**
     * Set digest algorithm.
     *
     * By default it follows the key: SHA-256, or SHA-384 and SHA-512 for the
     * larger elliptic curves.
     */
    public function setDigestAlgorithm(string $algorithm): self
    {
        $algorithm = strtolower($algorithm);
        if (!in_array($algorithm, [self::DIGEST_SHA256, self::DIGEST_SHA384, self::DIGEST_SHA512], true)) {
            throw new \InvalidArgumentException("Unsupported digest algorithm: $algorithm");
        }

        $this->digestAlgorithm = $algorithm;
        return $this;
    }

    /**
     * Enable RFC 3161 timestamp.
     */
    public function enableTimestamp(string $tsaUrl): self
    {
        return $this->setTimestampClient(
            (new TimestampClient($tsaUrl))->setHashAlgorithm($this->digestAlgorithm ?? self::DIGEST_SHA256),
        );
    }

    /**
     * Set custom timestamp client.
     */
    public function setTimestampClient(TimestampClient $client): self
    {
        $this->timestampClient = $client;
        return $this;
    }

    /**
     * Disable timestamp.
     */
    public function disableTimestamp(): self
    {
        $this->timestampClient = null;
        return $this;
    }

    /**
     * Enable LTV (Long-Term Validation).
     *
     * Needs a timestamp, and the certificates of all CAs up to the root: see
     * addCertificateToChain() and LtvValidator::addCertificate().
     */
    public function enableLtv(): self
    {
        return $this->setLtvValidator(new LtvValidator());
    }

    /**
     * Set custom LTV validator.
     */
    public function setLtvValidator(LtvValidator $validator): self
    {
        $this->ltvValidator = $validator;
        return $this;
    }

    /**
     * Disable LTV.
     */
    public function disableLtv(): self
    {
        $this->ltvValidator = null;
        return $this;
    }

    /**
     * Add a countersignature to the signature, or null for none.
     *
     * EXPERIMENTAL: this is for the post-quantum layer of Experimental\MlDsaCounterSigner.
     * The PDF standard does not define it yet, common PDF viewers cannot validate it, and
     * the format may change.
     */
    public function setCounterSigner(?CounterSigner $counterSigner): self
    {
        $this->counterSigner = $counterSigner;
        return $this;
    }

    /**
     * Use another HTTP client for timestamps, OCSP and CRLs.
     *
     * It replaces the client of a TimestampClient or LtvValidator set here.
     */
    public function setHttpClient(HttpClient $client): self
    {
        $this->httpClient = $client;
        return $this;
    }

    /**
     * Return a signature of a lower level if the requested one cannot be reached.
     *
     * Off by default: sign() throws then. If it is on, check getSignatureLevel()
     * and getWarnings() afterwards. A certificate that turns out to be revoked
     * always makes sign() fail.
     */
    public function allowLowerLevel(bool $allow = true): self
    {
        $this->allowLowerLevel = $allow;
        return $this;
    }

    /**
     * Set which purposes make a certificate suitable for signing documents.
     *
     * Only matters for certificates with an extended key usage extension. Whoever
     * verifies the signature has to accept the purpose as well, see
     * SignatureVerifier::setDocumentSigningPurposes().
     *
     * @param array<int, string> $purposes Object identifiers
     */
    public function setDocumentSigningPurposes(array $purposes): self
    {
        $this->documentSigningPurposes = $purposes;
        return $this;
    }

    /**
     * Set the space reserved for the signature, including certificates and timestamp.
     *
     * @param int $bytes At least 1024
     */
    public function reserveSignatureSize(int $bytes): self
    {
        if ($bytes < 1024 || $bytes > 16 * 1024 * 1024) {
            throw new \InvalidArgumentException('The signature size must be between 1 KB and 16 MB');
        }
        $this->reservedSize = $bytes;
        return $this;
    }

    /**
     * Get the signature level the current configuration asks for.
     */
    public function getRequestedLevel(): string
    {
        return match (true) {
            $this->ltvValidator !== null => self::LEVEL_LTV,
            $this->timestampClient !== null => self::LEVEL_T,
            default => self::LEVEL_B,
        };
    }

    /**
     * Get the signature level that the last sign() call achieved.
     *
     * @return string|null Null if the loaded document has not been signed yet
     */
    public function getSignatureLevel(): ?string
    {
        return $this->signatureLevel;
    }

    /**
     * Get the reasons why the last signature has a lower level than requested.
     *
     * @return array<int, string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Sign the document.
     *
     * @return string Signed PDF content
     *
     * @throws SignatureException if the document cannot be signed as requested
     */
    public function sign(): string
    {
        $this->signatureLevel = null;
        $this->warnings = [];

        $parser = $this->parser;
        $certificate = $this->certificate;
        $algorithm = $this->algorithm;
        $privateKey = $this->privateKey;
        if ($parser === null) {
            throw new SignatureException('No PDF loaded. Call loadFile() or loadContent() first.');
        }
        if ($certificate === null || $algorithm === null || $privateKey === null) {
            throw new SignatureException('No certificate set. Call setCertificate() first.');
        }
        if (!$certificate->canSignDocuments($this->documentSigningPurposes)) {
            throw new SignatureException('The certificate is not meant for signatures of documents');
        }
        if ($this->ltvValidator !== null && $this->timestampClient === null) {
            $this->degrade('PAdES-LTV needs a timestamp, call enableTimestamp()');
        }
        if ($parser->isEncrypted()) {
            throw new SignatureException('Encrypted documents cannot be signed');
        }

        // Readers disagree about such files, so nobody could say what was signed.
        $wrong = $parser->findWrongEntry();
        if ($wrong !== null || $parser->wasRepaired()) {
            throw new SignatureException(
                'The cross-reference data of the document is damaged'
                . ($wrong === null ? '' : ", the entry of object $wrong is wrong")
                . '. Save it with PdfDocument::load() first.',
            );
        }

        $digestAlgorithm = $this->digestAlgorithm
            ?? $algorithm->getDefaultDigest($certificate->getPublicKeyInfo());
        $field = $this->signatureField ?? SignatureField::create('Signature')->invisible();
        if ($this->isDefaultField) {
            $field = clone $field; // The name may change to one that is free.
        }
        $contents = PdfPlaceholder::hexString($this->reservedSize);
        $byteRange = PdfPlaceholder::integerArray();

        $writer = new IncrementalWriter($this->content, $parser);
        $this->addSignature($writer, $field, $contents, $byteRange);
        $output = $writer->write();

        // Everything is signed except the value of /Contents with its delimiters.
        $start = $writer->getPlaceholderOffset($contents);
        $end = $start + $contents->getLength();
        $writer->patch($output, $byteRange, sprintf('[0 %d %d %d]', $start, $end, strlen($output) - $end));

        $hash = hash_init($digestAlgorithm);
        hash_update($hash, substr($output, 0, $start));
        hash_update($hash, substr($output, $end));

        $token = null;
        $signatureValue = '';
        $builder = new SignedDataBuilder(
            $certificate,
            $this->certificateChain,
            $algorithm,
            $privateKey,
            $digestAlgorithm,
            $this->counterSigner,
        );
        $signature = $builder->build(
            hash_final($hash, true),
            function (string $value) use (&$token, &$signatureValue): ?string {
                $signatureValue = $value;

                return $token = $this->requestTimestamp($value);
            },
        );

        if (strlen($signature) > $this->reservedSize) {
            throw new SignatureException(
                'The signature has ' . strlen($signature) . " bytes, but only {$this->reservedSize} are reserved. "
                . 'Call reserveSignatureSize().',
            );
        }
        $signature = str_pad($signature, $this->reservedSize, "\x00");
        $writer->patch($output, $contents, '<' . strtoupper(bin2hex($signature)) . '>');

        $level = $token === null ? self::LEVEL_B : self::LEVEL_T;
        if ($this->ltvValidator !== null) {
            try {
                $output = $this->addValidationData($output, $signature, $token, $signatureValue);
                $level = $token === null ? $level : self::LEVEL_LTV;
            } catch (CertificateRevokedException $e) {
                throw $e;
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                $this->degrade('Could not add validation data: ' . $e->getMessage(), $e);
            }
        }

        $field->markSigned();
        $this->signatureLevel = $level;

        return $output;
    }

    /**
     * Sign and save to file.
     */
    public function signToFile(string $outputPath): bool
    {
        $signedPdf = $this->sign();
        return file_put_contents($outputPath, $signedPdf) !== false;
    }

    /**
     * Accept that a step failed, or throw.
     */
    private function degrade(string $message, ?\Throwable $previous = null): void
    {
        if (!$this->allowLowerLevel) {
            throw new SignatureException($message, 0, $previous);
        }
        $this->warnings[] = $message;
    }

    /**
     * Get a timestamp token for the signature value.
     */
    private function requestTimestamp(string $signatureValue): ?string
    {
        if ($this->timestampClient === null) {
            return null;
        }
        if ($this->httpClient !== null) {
            $this->timestampClient->setHttpClient($this->httpClient);
        }

        try {
            return $this->timestampClient->getTimestamp($signatureValue);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $this->degrade('Could not get a timestamp: ' . $e->getMessage(), $e);

            return null;
        }
    }

    /**
     * Collect revocation data for the signer and the timestamp server and append it.
     */
    private function addValidationData(string $pdf, string $contents, ?string $token, string $signatureValue): string
    {
        $validator = $this->ltvValidator;
        if ($validator === null || $this->certificate === null) {
            return $pdf;
        }
        if ($this->httpClient !== null) {
            $validator->setHttpClient($this->httpClient);
        }

        $targets = [$this->certificate];
        $known = $this->certificateChain;
        if ($token !== null) {
            $timestamp = TimestampToken::fromDer($token);
            $additional = $this->timestampClient?->getCertificates() ?? [];
            $targets[] = $timestamp->verify($signatureValue, $additional);
            array_push($known, ...$timestamp->getCertificates(), ...$additional);
        }
        foreach ($known as $certificate) {
            $validator->addCertificate($certificate);
        }
        $validator->collect($targets);

        return ValidationDataWriter::append($pdf, $validator->buildDss(sha1($contents, true)));
    }

    /**
     * Add the signature dictionary and its form field to the document.
     */
    private function addSignature(
        IncrementalWriter $writer,
        SignatureField $field,
        PdfPlaceholder $contents,
        PdfPlaceholder $byteRange,
    ): void {
        $document = new SignedDocument($writer->getParser());
        $fields = $document->getFields();
        $this->checkPermissions($document, $field, $fields);

        $now = new \DateTimeImmutable();
        $name = $field->getSignerName() ?? $this->certificate?->getSubjectName() ?? '';
        $signature = $this->buildSignatureDictionary($field, $name, $now, $contents, $byteRange);

        $target = $this->findTarget($document, $field, $fields);
        if ($target !== null) {
            $this->addFieldLock($document, $target->dictionary, $signature);
        }
        $signatureReference = $writer->addObject($signature);

        if ($target !== null) {
            $this->fillField($writer, $document, $target, $field, $signatureReference, $name, $now);
            $fieldReference = null;
        } else {
            $fieldReference = $this->createField($writer, $document, $field, $signatureReference, $name, $now);
        }

        $this->updateCatalog($writer, $document, $fieldReference, $field->isCertifying() ? $signatureReference : null);
    }

    /**
     * Check what earlier signatures allow (ISO 32000-1, 12.8.2.2).
     *
     * @param list<SignatureFieldNode> $fields
     */
    private function checkPermissions(SignedDocument $document, SignatureField $field, array $fields): void
    {
        if ($document->getCertificationLevel() === SignatureField::TYPE_CERTIFY_NO_CHANGES) {
            throw new SignatureException('The document is certified and does not allow changes, not even signatures');
        }
        if (!$field->isCertifying()) {
            return;
        }

        foreach ($fields as $existing) {
            if ($existing->isSignature() && $document->getDictionary($existing->dictionary->get('V')) !== null) {
                throw new SignatureException('A certification has to be the first signature of a document');
            }
        }
    }

    /**
     * Find the existing field to sign, or make sure that the name is free.
     *
     * @param list<SignatureFieldNode> $fields
     */
    private function findTarget(SignedDocument $document, SignatureField $field, array $fields): ?SignatureFieldNode
    {
        $names = $document->getTopLevelNames();
        if ($this->isDefaultField) {
            $base = $field->getName();
            for ($i = 2; isset($names[$field->getName()]); $i++) {
                $field->setName($base . $i);
            }

            return null;
        }

        foreach ($fields as $existing) {
            if ($existing->name !== $field->getName()) {
                continue;
            }
            if (!$existing->isSignature() || $document->resolve($existing->dictionary->get('V')) !== null) {
                break;
            }
            if ($existing->reference === null || $existing->widgetReference === null) {
                throw new SignatureException("Field \"{$existing->name}\" is not an indirect object");
            }

            return $existing;
        }

        if (isset($names[$field->getName()])) {
            throw new SignatureException(
                "The document already has a field \"{$field->getName()}\" that cannot be signed. Use another name.",
            );
        }

        return null;
    }

    /**
     * Build signature dictionary object.
     */
    private function buildSignatureDictionary(
        SignatureField $field,
        string $name,
        \DateTimeImmutable $now,
        PdfPlaceholder $contents,
        PdfPlaceholder $byteRange,
    ): PdfDictionary {
        $dictionary = new PdfDictionary();
        $dictionary->set('Type', PdfName::create('Sig'));
        $dictionary->set('Filter', PdfName::create('Adobe.PPKLite'));
        $dictionary->set('SubFilter', PdfName::create('ETSI.CAdES.detached'));
        $dictionary->set('ByteRange', $byteRange);
        $dictionary->set('Contents', $contents);

        $texts = [
            'Name' => $name,
            'Reason' => $field->getReason(),
            'Location' => $field->getLocation(),
            'ContactInfo' => $field->getContactInfo(),
        ];
        foreach ($texts as $key => $text) {
            if ($text !== null && $text !== '') {
                $dictionary->set($key, PdfText::encode($text));
            }
        }
        $dictionary->set('M', PdfString::literal(
            'D:' . $now->format('YmdHis') . str_replace(':', "'", $now->format('P')) . "'",
        ));

        if ($field->isCertifying()) {
            $parameters = new PdfDictionary();
            $parameters->set('P', PdfNumber::int($field->getSignatureType()));
            $dictionary->set('Reference', new PdfArray([self::buildTransform('DocMDP', $parameters)]));
        }

        return $dictionary;
    }

    private static function buildTransform(string $method, PdfDictionary $parameters): PdfDictionary
    {
        $parameters->set('Type', PdfName::create('TransformParams'));
        $parameters->set('V', PdfName::create('1.2'));

        $reference = new PdfDictionary();
        $reference->set('Type', PdfName::create('SigRef'));
        $reference->set('TransformMethod', PdfName::create($method));
        $reference->set('TransformParams', $parameters);

        return $reference;
    }

    /**
     * Apply the rules the author of an existing field attached to it.
     */
    private function addFieldLock(SignedDocument $document, PdfDictionary $field, PdfDictionary $signature): void
    {
        $seed = $document->getDictionary($field->get('SV'));
        $required = $document->resolve($seed?->get('Ff'));
        if ($required instanceof PdfNumber && $required->toInt() !== 0) {
            throw new SignatureException('The signature field has mandatory seed values, which are not supported');
        }

        $lock = $document->getDictionary($field->get('Lock'));
        if ($lock === null) {
            return;
        }
        $parameters = new PdfDictionary();
        $parameters->set('Action', PdfName::create($document->getName($lock->get('Action')) ?? 'All'));
        $names = $document->getItems($lock->get('Fields'));
        if ($names !== []) {
            $parameters->set('Fields', new PdfArray(array_values($names)));
        }

        $references = $signature->get('Reference');
        $signature->set('Reference', new PdfArray([
            ...($references instanceof PdfArray ? $references->getValue() : []),
            self::buildTransform('FieldMDP', $parameters),
        ]));
    }

    /**
     * Sign an empty signature field of the document.
     */
    private function fillField(
        IncrementalWriter $writer,
        SignedDocument $document,
        SignatureFieldNode $target,
        SignatureField $field,
        PdfReference $signature,
        string $name,
        \DateTimeImmutable $now,
    ): void {
        if ($target->reference === null || $target->widgetReference === null) {
            throw new SignatureException('The field is not an indirect object');
        }

        $rectangle = [];
        foreach ($document->getItems($target->widget->get('Rect')) as $number) {
            $number = $document->resolve($number);
            $rectangle[] = $number instanceof PdfNumber ? $number->toFloat() : 0.0;
        }
        $width = count($rectangle) === 4 ? abs($rectangle[2] - $rectangle[0]) : 0.0;
        $height = count($rectangle) === 4 ? abs($rectangle[3] - $rectangle[1]) : 0.0;

        $dictionary = clone $target->dictionary;
        $dictionary->set('V', $signature);
        $isMerged = $target->reference->equals($target->widgetReference);
        $widget = $isMerged ? $dictionary : clone $target->widget;

        $appearance = new PdfDictionary();
        $appearance->set('N', $writer->addObject(
            SignatureAppearance::build($writer, $field, $width, $height, $name, $now, $document->declaresPdfA()),
        ));
        $widget->set('AP', $appearance);

        $writer->updateObject($target->reference, $dictionary);
        if (!$isMerged) {
            $writer->updateObject($target->widgetReference, $widget);
        }
    }

    /**
     * Create a signature field and put its widget on the page.
     */
    private function createField(
        IncrementalWriter $writer,
        SignedDocument $document,
        SignatureField $field,
        PdfReference $signature,
        string $name,
        \DateTimeImmutable $now,
    ): PdfReference {
        $pageReference = $document->findPage($field->getPage());
        $page = clone $writer->getDictionary($pageReference);

        $isVisible = $field->isVisible() && $field->getWidth() > 0 && $field->getHeight() > 0;
        $rectangle = $isVisible ? $field->getRect() : [0.0, 0.0, 0.0, 0.0];
        $appearance = new PdfDictionary();
        $appearance->set('N', $writer->addObject(SignatureAppearance::build(
            $writer,
            $field,
            $rectangle[2] - $rectangle[0],
            $rectangle[3] - $rectangle[1],
            $name,
            $now,
            $document->declaresPdfA(),
        )));

        $widget = new PdfDictionary();
        $widget->set('Type', PdfName::create('Annot'));
        $widget->set('Subtype', PdfName::create('Widget'));
        $widget->set('FT', PdfName::create('Sig'));
        $widget->set('T', PdfText::encode($field->getName()));
        // An empty rectangle hides the field. The Hidden flag would break PDF/A.
        $widget->set('F', PdfNumber::int(132));
        $widget->set('Rect', new PdfArray(array_map(PdfNumber::real(...), $rectangle)));
        $widget->set('P', $pageReference);
        $widget->set('V', $signature);
        $widget->set('AP', $appearance);
        $reference = $writer->addObject($widget);

        $page->set('Annots', new PdfArray([...array_values($document->getItems($page->get('Annots'))), $reference]));
        $writer->updateObject($pageReference, $page);

        return $reference;
    }

    /**
     * Enter the field and the certification in the catalog.
     */
    private function updateCatalog(
        IncrementalWriter $writer,
        SignedDocument $document,
        ?PdfReference $newField,
        ?PdfReference $certification,
    ): void {
        $catalog = clone $document->getCatalog();
        $hasChanged = false;

        $current = $catalog->get('AcroForm');
        $existing = $document->getDictionary($current);
        $acroForm = $existing === null ? new PdfDictionary() : clone $existing;
        if ($newField !== null) {
            $acroForm->set('Fields', new PdfArray([
                ...array_values($document->getItems($acroForm->get('Fields'))),
                $newField,
            ]));
        }
        $flags = $document->resolve($acroForm->get('SigFlags'));
        $acroForm->set('SigFlags', PdfNumber::int(($flags instanceof PdfNumber ? $flags->toInt() : 0) | 3));

        if ($existing !== null && $current instanceof PdfReference) {
            $writer->updateObject($current, $acroForm);
        } else {
            $catalog->set('AcroForm', $existing === null ? $writer->addObject($acroForm) : $acroForm);
            $hasChanged = true;
        }

        if ($certification !== null) {
            $permissions = clone ($document->getDictionary($catalog->get('Perms')) ?? new PdfDictionary());
            $catalog->set('Perms', $permissions->set('DocMDP', $certification));
            $hasChanged = true;
        }

        if ($hasChanged) {
            $writer->updateObject($writer->getRootReference(), $catalog);
        }
    }

    /**
     * Get the number of bytes reserved for a signature by default.
     */
    public static function getSignatureSize(): int
    {
        return self::SIGNATURE_SIZE;
    }

    /**
     * Load certificate from file (auto-detect format).
     *
     * Supports:
     * - PKCS#12 (.p12, .pfx) - single file with cert + key
     * - PEM (.pem, .crt + .key) - separate cert and key files
     *
     * @param string $certPath Path to certificate file
     * @param string $password Certificate/key password
     * @param string|null $keyPath Path to private key (for PEM format, optional if cert contains key)
     */
    public function loadCertificate(string $certPath, string $password = '', ?string $keyPath = null): self
    {
        $ext = strtolower(pathinfo($certPath, PATHINFO_EXTENSION));

        if (in_array($ext, ['p12', 'pfx'], true)) {
            return $this->setCertificateFromP12($certPath, $password);
        }

        // PEM format - need key path
        if ($keyPath === null) {
            // Try same filename with .key extension
            $keyPath = (string) preg_replace('/\.(pem|crt|cer)$/i', '.key', $certPath);
            if (!file_exists($keyPath)) {
                throw new \InvalidArgumentException(
                    "Key file not found. For PEM certificates, provide key path or use .p12 format.",
                );
            }
        }

        return $this->setCertificate($certPath, $keyPath, $password);
    }

    /**
     * Set reason for signing.
     */
    public function setReason(string $reason): self
    {
        $this->signatureField ??= SignatureField::create('Signature');
        $this->signatureField->setReason($reason);
        return $this;
    }

    /**
     * Set location for signing.
     */
    public function setLocation(string $location): self
    {
        $this->signatureField ??= SignatureField::create('Signature');
        $this->signatureField->setLocation($location);
        return $this;
    }

    /**
     * Set contact info for signing.
     */
    public function setContactInfo(string $contactInfo): self
    {
        $this->signatureField ??= SignatureField::create('Signature');
        $this->signatureField->setContactInfo($contactInfo);
        return $this;
    }

    /**
     * Apply multiple signatures from different signers.
     *
     * Each signer uses their own certificate to sign the document.
     * Signatures are applied sequentially using PDF incremental updates.
     *
     * @param array<array{cert: string, password: string, key?: string, reason?: string, location?: string, contact?: string}> $signers
     * @return string Signed PDF content
     *
     * @example
     * ```php
     * $signed = Signer::multiSign('document.pdf', [
     *     ['cert' => 'signer1.p12', 'password' => 'pass1', 'reason' => 'Approval'],
     *     ['cert' => 'signer2.p12', 'password' => 'pass2', 'reason' => 'Review'],
     *     ['cert' => 'manager.p12', 'password' => 'pass3', 'reason' => 'Final approval'],
     * ]);
     * ```
     */
    public static function multiSign(string $pdfPath, array $signers): string
    {
        if (empty($signers)) {
            throw new \InvalidArgumentException('At least one signer is required');
        }

        $content = file_get_contents($pdfPath);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $pdfPath");
        }

        return self::multiSignContent($content, $signers);
    }

    /**
     * Apply multiple signatures to PDF content.
     *
     * @param string $content PDF content
     * @param array<array{cert: string, password: string, key?: string, reason?: string, location?: string, contact?: string}> $signers
     * @return string Signed PDF content
     */
    public static function multiSignContent(string $content, array $signers): string
    {
        foreach ($signers as $i => $signerConfig) {
            if (array_diff(['cert', 'password'], array_keys($signerConfig)) !== []) {
                throw new \InvalidArgumentException("Signer {$i}: 'cert' and 'password' are required");
            }

            $signer = new self();
            $signer->loadContent($content);
            $signer->loadCertificate(
                $signerConfig['cert'],
                $signerConfig['password'],
                $signerConfig['key'] ?? null,
            );

            if (isset($signerConfig['reason'])) {
                $signer->setReason($signerConfig['reason']);
            }

            if (isset($signerConfig['location'])) {
                $signer->setLocation($signerConfig['location']);
            }

            if (isset($signerConfig['contact'])) {
                $signer->setContactInfo($signerConfig['contact']);
            }

            // Sign and use output for next iteration
            $content = $signer->sign();
        }

        return $content;
    }

    /**
     * Verify the signatures of a PDF file.
     *
     * "valid" is true if all signatures are intact and the newest one covers the
     * document as it is now; adding validation data afterwards is allowed. It does
     * not say who signed: anybody can create a certificate with any name. For that,
     * pass the root certificates you trust and check "trusted".
     *
     * @param array<int, Certificate> $trustedRoots
     *
     * @return array<string, mixed> See SignatureVerifier::verify() for the entries
     *
     * @phpstan-return VerificationResult
     */
    public static function verify(string $pdfPath, array $trustedRoots = []): array
    {
        if (!file_exists($pdfPath)) {
            return SignatureVerifier::failure('File not found');
        }
        $content = is_file($pdfPath) ? file_get_contents($pdfPath) : false;

        return $content === false
            ? SignatureVerifier::failure('Could not read file')
            : self::verifyContent($content, $trustedRoots);
    }

    /**
     * Verify the signatures of PDF content. See verify().
     *
     * @param array<int, Certificate> $trustedRoots
     *
     * @return array<string, mixed>
     *
     * @phpstan-return VerificationResult
     */
    public static function verifyContent(string $content, array $trustedRoots = []): array
    {
        return (new SignatureVerifier($trustedRoots))->verify($content);
    }
}
