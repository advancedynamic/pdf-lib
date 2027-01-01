<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Http;

use PdfLib\Security\Signature\SignatureException;

/**
 * HTTP client based on the curl extension.
 *
 * Follows redirects itself, so that each target is checked and credentials are
 * never sent to another host. Private and local addresses are not blocked,
 * because company CAs often run there; use your own HttpClient if the server
 * handles certificates of strangers.
 */
final class CurlHttpClient implements HttpClient
{
    private const MAX_URL_LENGTH = 2048;

    /**
     * Headers that describe the request itself and are safe for every host.
     */
    private const NEUTRAL_HEADERS = ['content-type', 'accept'];

    public function __construct(private readonly int $maxRedirects = 3)
    {
        if ($maxRedirects < 0) {
            throw new \InvalidArgumentException('The number of redirects must not be negative');
        }
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeout = 30,
        int $maxResponseSize = 1048576,
    ): string {
        if (!extension_loaded('curl')) {
            throw new SignatureException('The curl extension is required for network access');
        }
        if ($method !== 'GET' && $method !== 'POST') {
            throw new \InvalidArgumentException("Unsupported HTTP method: $method");
        }

        $deadline = microtime(true) + max(1, $timeout);
        $target = self::parseUrl($url);
        for ($redirects = 0; ; $redirects++) {
            $remaining = (int) (($deadline - microtime(true)) * 1000);
            if ($remaining <= 0) {
                throw new SignatureException("Request to {$target['host']} timed out");
            }

            $response = $this->send($method, $target, $headers, $body, $remaining, max(1, $maxResponseSize));
            if ($response['status'] === 200) {
                return $response['body'];
            }
            if ($response['location'] === null || !in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                throw new SignatureException("{$target['host']} answered with HTTP status {$response['status']}");
            }
            if ($redirects >= $this->maxRedirects) {
                throw new SignatureException('Too many redirects');
            }

            $next = self::parseUrl($response['location']);
            if ($target['scheme'] === 'https' && $next['scheme'] !== 'https') {
                throw new SignatureException('Refused a redirect from https to http');
            }
            if ($next['origin'] !== $target['origin']) {
                $headers = array_filter(
                    $headers,
                    static fn(string $name): bool => in_array(strtolower($name), self::NEUTRAL_HEADERS, true),
                    ARRAY_FILTER_USE_KEY,
                );
            }
            if ($response['status'] === 303) {
                $method = 'GET';
                $body = '';
            }
            $target = $next;
        }
    }

    /**
     * Check a URL.
     *
     * @return array{url: non-empty-string, scheme: string, host: string, origin: string}
     */
    private static function parseUrl(string $url): array
    {
        $parts = strlen($url) <= self::MAX_URL_LENGTH && preg_match('/^[!-~]+$/D', $url) === 1
            ? parse_url($url)
            : false;
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if ($parts === false || $url === '' || $host === '' || !in_array($scheme, ['http', 'https'], true)) {
            throw new SignatureException('Only http and https URLs are allowed');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new SignatureException('URLs with credentials are not allowed');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return ['url' => $url, 'scheme' => $scheme, 'host' => $host, 'origin' => "$scheme://$host:$port"];
    }

    /**
     * @param array{url: non-empty-string, scheme: string, host: string, origin: string} $target
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: string, location: string|null}
     */
    private function send(
        string $method,
        array $target,
        array $headers,
        string $body,
        int $milliseconds,
        int $maxResponseSize,
    ): array {
        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) !== 1 || preg_match('/[\r\n\0]/', $value) === 1) {
                throw new \InvalidArgumentException('Invalid HTTP header');
            }
            $lines[] = "$name: $value";
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new SignatureException('Could not initialize curl');
        }

        $received = '';
        $tooLarge = false;
        $options = [
            CURLOPT_URL => $target['url'],
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => $milliseconds,
            CURLOPT_CONNECTTIMEOUT_MS => min($milliseconds, 10000),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function (
                \CurlHandle $handle,
                string $data,
            ) use (&$received, &$tooLarge, $maxResponseSize): int {
                // Checked while reading: servers need not announce the size.
                if (strlen($received) + strlen($data) > $maxResponseSize) {
                    $tooLarge = true;

                    return 0;
                }
                $received .= $data;

                return strlen($data);
            },
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);

        $success = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $location = curl_getinfo($handle, CURLINFO_REDIRECT_URL);
        $error = curl_error($handle);

        if ($tooLarge) {
            throw new SignatureException("The response of {$target['host']} is larger than $maxResponseSize bytes");
        }
        if ($success === false) {
            throw new SignatureException("Request to {$target['host']} failed: $error");
        }

        return [
            'status' => $status,
            'body' => $received,
            'location' => is_string($location) && $location !== '' ? $location : null,
        ];
    }
}
