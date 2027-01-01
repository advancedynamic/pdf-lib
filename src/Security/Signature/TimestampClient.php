<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature;

use PdfLib\Security\Signature\Algorithm\Digest;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Http\CurlHttpClient;
use PdfLib\Security\Signature\Http\HttpClient;

/**
 * RFC 3161 Time-Stamp Protocol client.
 *
 * Requests timestamp tokens from Time Stamping Authorities (TSA). A token is only
 * returned after its imprint, nonce and signature have been checked. Whether the
 * server itself is trustworthy is checked if you call setTrustedRoots().
 *
 * @example
 * ```php
 * $tsa = new TimestampClient('http://timestamp.digicert.com');
 * $token = $tsa->getTimestamp($signatureData);
 * ```
 */
final class TimestampClient
{
    // TSA status codes
    public const STATUS_GRANTED = 0;
    public const STATUS_GRANTED_WITH_MODS = 1;
    public const STATUS_REJECTION = 2;
    public const STATUS_WAITING = 3;
    public const STATUS_REVOCATION_WARNING = 4;
    public const STATUS_REVOCATION_NOTIFICATION = 5;

    private string $tsaUrl;
    private string $hashAlgorithm = 'sha256';
    private ?string $username = null;
    private ?string $password = null;
    private int $timeout = 30;
    private bool $requestCertificate = true;

    /** @var array<string, string> Custom HTTP headers */
    private array $headers = [];

    private ?HttpClient $httpClient = null;

    /** @var array<int, Certificate> */
    private array $certificates = [];

    /** @var array<int, Certificate> */
    private array $trustedRoots = [];

    private const MAX_RESPONSE_SIZE = 1048576;

    public function __construct(string $tsaUrl)
    {
        $this->tsaUrl = $tsaUrl;
    }

    /**
     * Create a new TSA client.
     */
    public static function create(string $tsaUrl): self
    {
        return new self($tsaUrl);
    }

    /**
     * Set hash algorithm.
     */
    public function setHashAlgorithm(string $algorithm): self
    {
        $algorithm = strtolower($algorithm);
        if (!in_array($algorithm, ['sha256', 'sha384', 'sha512', 'sha1'], true)) {
            throw new \InvalidArgumentException("Unsupported hash algorithm: $algorithm");
        }
        $this->hashAlgorithm = $algorithm;
        return $this;
    }

    /**
     * Set authentication credentials.
     */
    public function setCredentials(string $username, string $password): self
    {
        $this->username = $username;
        $this->password = $password;
        return $this;
    }

    /**
     * Set request timeout.
     */
    public function setTimeout(int $seconds): self
    {
        $this->timeout = max(1, $seconds);
        return $this;
    }

    /**
     * Set whether to request TSA certificate in response.
     *
     * Without it the certificate has to be known, see addCertificate().
     */
    public function setRequestCertificate(bool $request): self
    {
        $this->requestCertificate = $request;
        return $this;
    }

    /**
     * Add custom HTTP header.
     */
    public function addHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * Use another HTTP client.
     */
    public function setHttpClient(HttpClient $client): self
    {
        $this->httpClient = $client;
        return $this;
    }

    /**
     * Add a certificate of the server or one of its CAs.
     */
    public function addCertificate(Certificate $certificate): self
    {
        $this->certificates[] = $certificate;
        return $this;
    }

    /**
     * Get the certificates added with addCertificate().
     *
     * @return array<int, Certificate>
     */
    public function getCertificates(): array
    {
        return $this->certificates;
    }

    /**
     * Only accept servers whose certificate leads to one of these certificates.
     *
     * @param array<int, Certificate> $roots
     */
    public function setTrustedRoots(array $roots): self
    {
        $this->trustedRoots = $roots;
        return $this;
    }

    /**
     * Get timestamp token for data.
     *
     * @param string $data The data to timestamp (usually signature value)
     * @return string DER-encoded timestamp token
     * @throws \RuntimeException on failure
     */
    public function getTimestamp(string $data): string
    {
        return $this->getTimestampForHash(hash($this->hashAlgorithm, $data, true));
    }

    /**
     * Get timestamp token for pre-computed hash.
     *
     * @param string $hash Binary hash value, made with the hash algorithm of this client
     * @return string DER-encoded timestamp token
     */
    public function getTimestampForHash(string $hash): string
    {
        if (strlen($hash) !== strlen(hash($this->hashAlgorithm, '', true))) {
            throw new \InvalidArgumentException("The value is not a {$this->hashAlgorithm} hash");
        }

        $nonce = Der::unsignedInteger(random_bytes(16));
        $response = $this->sendRequest(Der::sequence(
            Der::integer(1),
            Der::sequence(
                Der::sequence(Der::oid(Digest::getOid($this->hashAlgorithm)), Der::null()),
                Der::octetString($hash),
            ),
            $nonce,
            // DER leaves out values that equal the default, which is false here.
            $this->requestCertificate ? Der::boolean(true) : '',
        ));

        $token = $this->parseResponse($response);
        if ($token->getNonceDer() !== $nonce) {
            throw new SignatureException('The timestamp does not answer this request: wrong nonce');
        }
        if ($token->getHashAlgorithm() !== $this->hashAlgorithm) {
            throw new SignatureException('The timestamp uses another hash algorithm');
        }

        $certificate = $token->verifyHash($hash, $this->certificates);
        if ($this->trustedRoots !== []) {
            CertificatePath::find(
                $certificate,
                $this->trustedRoots,
                [...$token->getCertificates(), ...$this->certificates],
                $token->getTime(),
            );
        }

        return $token->getDer();
    }

    /**
     * Send request to TSA server.
     */
    private function sendRequest(string $request): string
    {
        $headers = $this->headers;
        $headers['Content-Type'] = 'application/timestamp-query';
        $headers['Accept'] = 'application/timestamp-reply';
        if ($this->username !== null && $this->password !== null) {
            $headers['Authorization'] = 'Basic ' . base64_encode("{$this->username}:{$this->password}");
        }

        return ($this->httpClient ?? new CurlHttpClient())->request(
            'POST',
            $this->tsaUrl,
            $headers,
            $request,
            $this->timeout,
            self::MAX_RESPONSE_SIZE,
        );
    }

    /**
     * Read the TimeStampResp (RFC 3161, 2.4.2).
     */
    private function parseResponse(string $response): TimestampToken
    {
        $fields = Asn1Node::parse($response)->getSequence();
        $info = $fields[0]->getSequence();
        $status = $info[0]->toInteger();

        if ($status !== self::STATUS_GRANTED && $status !== self::STATUS_GRANTED_WITH_MODS) {
            $message = "TSA request rejected with status $status";
            if (isset($info[1]) && $info[1]->getTag() === Der::SEQUENCE) {
                foreach ($info[1]->getChildren() as $text) {
                    $message .= ': ' . preg_replace('/[^ -~]/', '?', substr($text->getContent(), 0, 200));
                }
            }
            throw new SignatureException($message);
        }

        return isset($fields[1])
            ? TimestampToken::fromDer($fields[1]->getDer())
            : throw new SignatureException('No timestamp token in response');
    }

    /**
     * Get well-known TSA URLs.
     *
     * @return array<string, string>
     */
    public static function getWellKnownTsaUrls(): array
    {
        return [
            'DigiCert' => 'http://timestamp.digicert.com',
            'Sectigo' => 'http://timestamp.sectigo.com',
            'GlobalSign' => 'http://timestamp.globalsign.com/tsa/r6advanced1',
            'FreeTSA' => 'https://freetsa.org/tsr',
            'Comodo' => 'http://timestamp.comodoca.com',
        ];
    }
}
