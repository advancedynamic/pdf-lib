<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * Downloads files from public web servers.
 *
 * Meant for URLs from untrusted sources:
 * - Only http and https, without user name or password in the URL.
 * - Host names are resolved first. If any address is private, loopback,
 *   link-local or otherwise not public, the request is refused. The connection
 *   then uses the checked address, so a second DNS answer has no effect.
 * - Each redirect is checked in the same way.
 * - Size, time and number of redirects are limited.
 *
 * Proxy settings of the environment are not used.
 */
final class HttpFetcher
{
    /** Ranges that are not public although filter_var() accepts some of them */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3',
        '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20',
    ];

    private HttpTransport $transport;

    /** @var \Closure(string): list<string> */
    private \Closure $resolver;

    /**
     * @param int $maxBytes Largest response in bytes
     * @param float $timeout Seconds for a download, including redirects
     * @param int $maxRedirects Number of redirects to follow
     * @param (\Closure(string): list<string>)|null $resolver Returns all addresses of a host name
     */
    public function __construct(
        private readonly int $maxBytes = 10_000_000,
        private readonly float $timeout = 15.0,
        private readonly int $maxRedirects = 3,
        ?HttpTransport $transport = null,
        ?\Closure $resolver = null,
    ) {
        $this->transport = $transport ?? new SocketTransport();
        $this->resolver = $resolver ?? self::resolve(...);
    }

    /**
     * Download a file.
     *
     * @return array{url: string, contentType: string, body: string} The URL is the one after all redirects
     * @throws ConversionException If the download is refused, fails or exceeds a limit
     */
    public function fetch(string $url): array
    {
        $deadline = microtime(true) + $this->timeout;

        for ($i = 0; $i <= $this->maxRedirects; $i++) {
            [$scheme, $host, $port, $target] = self::parseUrl($url);
            $address = $this->findAddress($host);
            $response = $this->transport->get($address, $port, $scheme === 'https', $host, $target, $deadline, $this->maxBytes);

            if (in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                if (($response['headers']['location'] ?? '') === '') {
                    throw new ConversionException("The server sent a redirect without a target: $url");
                }
                $url = self::resolveUrl($url, $response['headers']['location']);
                continue;
            }
            if ($response['status'] !== 200) {
                throw new ConversionException("The server answered with status {$response['status']}: $url");
            }
            if (strlen($response['body']) > $this->maxBytes) {
                throw new ConversionException("The response is larger than {$this->maxBytes} bytes");
            }

            return ['url' => $url, 'contentType' => $response['headers']['content-type'] ?? '', 'body' => $response['body']];
        }

        throw new ConversionException("More than {$this->maxRedirects} redirects");
    }

    /**
     * Resolve a relative URL.
     */
    public static function resolveUrl(string $base, string $url): string
    {
        $url = trim($url);
        $url = explode('#', $url, 2)[0];
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) === 1) {
            return $url;
        }
        if (preg_match('~^(https?:)(//[^/?#]*)([^?#]*)(\?[^#]*)?~i', $base, $match) !== 1) {
            throw new ConversionException("Not a http or https URL: $base");
        }

        [, $scheme, $authority, $path] = $match;
        if (str_starts_with($url, '//')) {
            return $scheme . $url;
        }
        if ($url === '' || $url[0] === '?') {
            return $scheme . $authority . ($path === '' ? '/' : $path) . ($url === '' ? $match[4] ?? '' : $url);
        }

        $parts = explode('?', $url, 2);
        $path = $parts[0][0] === '/' ? $parts[0] : substr($path, 0, (int) strrpos($path, '/')) . '/' . $parts[0];
        $segments = [];
        foreach (explode('/', ltrim($path, '/')) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        if (preg_match('~(?:^|/)\.\.?$~D', $path) === 1) {
            $segments[] = '';
        }

        return $scheme . $authority . '/' . implode('/', $segments) . (isset($parts[1]) ? '?' . $parts[1] : '');
    }

    /**
     * Check if an IP address belongs to a public server.
     */
    public static function isPublicAddress(string $address): bool
    {
        $binary = @inet_pton($address);
        if ($binary === false) {
            return false;
        }
        // Of IPv6, only 2000::/3 is assigned to public addresses
        if (strlen($binary) === 16 && (ord($binary[0]) & 0xE0) !== 0x20) {
            return false;
        }

        foreach (self::BLOCKED as $range) {
            [$network, $bits] = explode('/', $range);
            $network = (string) inet_pton($network);
            if (strlen($network) !== strlen($binary)) {
                continue;
            }
            $mask = str_pad(str_repeat("\xFF", intdiv((int) $bits, 8)) . chr(0xFF << (8 - (int) $bits % 8) & 0xFF), strlen($binary), "\0");
            $mask = substr($mask, 0, strlen($binary));
            if (($binary & $mask) === ($network & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{string, string, int, string} Scheme, host, port and request target
     */
    private static function parseUrl(string $url): array
    {
        // Strict, because parsers disagree about the host of unusual URLs
        $pattern = '~^(https?)://([a-z0-9](?:[a-z0-9._-]*[a-z0-9])?\.?|\[[0-9a-f:.]+\])(?::(\d{1,5}))?(/[^#]*|\?[^#]*)?(?:#.*)?$~Dis';
        if (preg_match($pattern, $url, $match) !== 1) {
            throw new ConversionException('Only http and https URLs without user name are allowed: ' . substr($url, 0, 200));
        }

        $scheme = strtolower($match[1]);
        $port = ($match[3] ?? '') !== '' ? (int) $match[3] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new ConversionException("Invalid port in URL: $port");
        }

        $target = $match[4] ?? '';
        $target = str_starts_with($target, '/') ? $target : '/' . $target;
        $target = preg_replace_callback(
            '/[^\x21-\x7E]/',
            static fn(array $char): string => rawurlencode($char[0]),
            $target,
        ) ?? '/';

        return [$scheme, strtolower($match[2]), $port, $target];
    }

    private function findAddress(string $host): string
    {
        $literal = trim($host, '[]');
        $addresses = filter_var($literal, FILTER_VALIDATE_IP) !== false ? [$literal] : ($this->resolver)($host);
        if ($addresses === []) {
            throw new ConversionException("Could not resolve host: $host");
        }

        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                throw new ConversionException("The address of the host is not public: $host");
            }
        }

        return $addresses[0];
    }

    /**
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        // Uses the hosts file and understands addresses like 127.1
        $addresses = gethostbynamel($host);
        $addresses = $addresses === false ? [] : $addresses;
        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                // Refused anyway, so there is no need to ask a name server
                return [$address];
            }
        }

        $records = @dns_get_record($host, DNS_AAAA);
        foreach ($records === false ? [] : $records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values($addresses);
    }
}
