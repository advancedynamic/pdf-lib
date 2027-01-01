<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Security\Signature\Http\HttpClient;
use PdfLib\Security\Signature\SignatureException;

/**
 * Answers requests from functions instead of the network.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<string> Requested URLs */
    public array $requests = [];

    /** @var array<string, string> Headers of the last request */
    public array $headers = [];

    /**
     * @param array<string, \Closure(string): string> $responses Functions by URL that get the request body
     */
    public function __construct(private array $responses) {}

    /**
     * @param (\Closure(string): string)|null $response Null makes the request fail
     */
    public function with(string $url, ?\Closure $response): self
    {
        $client = clone $this;
        $client->responses[$url] = $response ?? static fn(): string => throw new SignatureException('Connection refused');

        return $client;
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeout = 30,
        int $maxResponseSize = 1048576,
    ): string {
        $this->requests[] = $url;
        $this->headers = $headers;

        return isset($this->responses[$url])
            ? ($this->responses[$url])($body)
            : throw new SignatureException("Unexpected request to $url");
    }
}
