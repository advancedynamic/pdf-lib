<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Sends one HTTP request to an address that HttpFetcher has checked.
 */
interface HttpTransport
{
    /**
     * Send a GET request and read the response. Redirects must not be followed.
     *
     * @param string $address IP address to connect to, without brackets. The host must not be resolved again.
     * @param string $host Name for the Host header and the TLS certificate
     * @param string $target Path and query
     * @param float $deadline Value of microtime(true) at which the request has to end
     * @return array{status: int, headers: array<string, string>, body: string} Header names in lower case
     * @throws ConversionException If the request fails or exceeds a limit
     */
    public function get(
        string $address,
        int $port,
        bool $tls,
        string $host,
        string $target,
        float $deadline,
        int $maxBytes,
    ): array;
}
