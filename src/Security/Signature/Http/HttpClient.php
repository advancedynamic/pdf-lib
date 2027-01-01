<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Http;

use PdfLib\Security\Signature\SignatureException;

/**
 * Sends the requests to timestamp servers, OCSP responders and CRL servers.
 *
 * Implement it to add a proxy, an allow list or a cache, or to test without
 * a network.
 */
interface HttpClient
{
    /**
     * Send a request and return the body of a successful response.
     *
     * Implementations have to enforce the limits while reading, and must accept
     * http and https URLs only: some URLs come from certificates.
     *
     * @param string $method "GET" or "POST"
     * @param array<string, string> $headers
     * @param int $timeout Seconds for the whole exchange, redirects included
     * @param int $maxResponseSize Bytes
     *
     * @throws SignatureException on any failure, including a status other than 200
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeout = 30,
        int $maxResponseSize = 1048576,
    ): string;
}
