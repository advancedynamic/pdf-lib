<?php

declare(strict_types=1);

namespace PdfLib\Content\Image;

/**
 * Downloads a file over HTTP or HTTPS with limits.
 *
 * The host name is resolved once, the address is checked and then used for the
 * connection. A name that changes its address in between has no effect.
 *
 * @internal
 */
final class ImageDownloader
{
    /**
     * Address ranges that are not on the public Internet.
     */
    private const PRIVATE_RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3',
    ];

    public function __construct(
        private readonly int $maxSize,
        private readonly int $maxRedirects,
        private readonly int $timeout,
        private readonly bool $allowPrivateHosts,
    ) {}

    /**
     * @throws \InvalidArgumentException if the URL is not allowed
     * @throws \RuntimeException if the download fails
     */
    public function download(string $url): string
    {
        $current = $url;
        for ($i = 0; $i <= $this->maxRedirects; $i++) {
            $result = $this->request($current);
            if (is_string($result['location'])) {
                $current = $this->resolveLocation($current, $result['location']);
                continue;
            }

            return $result['body'];
        }

        throw new \RuntimeException("Too many redirects for image URL: $url");
    }

    /**
     * Check an address, including IPv4 addresses inside IPv6 addresses.
     */
    public static function isPublicAddress(string $address): bool
    {
        $binary = @inet_pton($address);
        if ($binary === false) {
            return false;
        }

        if (strlen($binary) === 16) {
            // Global unicast is 2000::/3. Tunnels (2002::/16, 2001::/32) and
            // documentation (2001:db8::/32) are parts of it.
            return (ord($binary[0]) & 0xE0) === 0x20
                && !str_starts_with($binary, "\x20\x02")
                && !str_starts_with($binary, "\x20\x01\x00\x00")
                && !str_starts_with($binary, "\x20\x01\x0D\xB8");
        }

        $value = ip2long($address);
        foreach (self::PRIVATE_RANGES as $range) {
            [$network, $bits] = explode('/', $range);
            $mask = -1 << (32 - (int) $bits);
            if (($value & $mask) === (ip2long($network) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{location: string|null, body: string}
     */
    private function request(string $url): array
    {
        ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'target' => $target] = $this->parseUrl($url);
        $address = $this->findAddress($host);
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $hostName = str_contains($host, ':') ? "[$host]" : $host;

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => 'Host: ' . $hostName . ($port === $defaultPort ? '' : ":$port"),
                'user_agent' => 'PdfLib/1.0',
                'timeout' => $this->timeout,
                'follow_location' => 0,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);

        $addressUrl = $scheme . '://' . (str_contains($address, ':') ? "[$address]" : $address) . ":$port$target";
        $stream = @fopen($addressUrl, 'rb', false, $context);
        if ($stream === false) {
            throw new \RuntimeException("Could not fetch image from URL: $url");
        }

        try {
            [$status, $location] = $this->readHeaders(stream_get_meta_data($stream)['wrapper_data'] ?? []);
            if ($status >= 300 && $status < 400 && $location !== null) {
                return ['location' => $location, 'body' => ''];
            }
            if ($status !== 200) {
                throw new \RuntimeException("Could not fetch image from URL: $url (status $status)");
            }

            return ['location' => null, 'body' => $this->readBody($stream, $url)];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     */
    private function readBody($stream, string $url): string
    {
        $deadline = microtime(true) + $this->timeout;
        $body = '';
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false || stream_get_meta_data($stream)['timed_out'] || microtime(true) > $deadline) {
                throw new \RuntimeException("Could not fetch image from URL: $url");
            }
            $body .= $chunk;
            if (strlen($body) > $this->maxSize) {
                throw new \RuntimeException("Image is too large: $url");
            }
        }

        return $body;
    }

    /**
     * @return array{int, string|null} Status code and redirect target
     */
    private function readHeaders(mixed $headers): array
    {
        $status = 0;
        $location = null;
        foreach (is_array($headers) ? $headers : [] as $header) {
            if (!is_string($header)) {
                continue;
            }
            if (preg_match('~^HTTP/\S+ (\d{3})~', $header, $match) === 1) {
                $status = (int) $match[1];
            } elseif (preg_match('/^Location:\s*(\S+)/i', $header, $match) === 1) {
                $location = $match[1];
            }
        }

        return [$status, $location];
    }

    /**
     * @return array{scheme: string, host: string, port: int, target: string}
     */
    private function parseUrl(string $url): array
    {
        $parts = preg_match('/[^!-~]/', $url) === 1 ? false : parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = trim($parts['host'] ?? '', '[]');
        if ($parts === false || ($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new \InvalidArgumentException("Image URL must be an HTTP or HTTPS address: $url");
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('Image URL must not contain credentials');
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
            'target' => ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''),
        ];
    }

    private function findAddress(string $host): string
    {
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: []);
        if ($addresses === []) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (is_string($record['ipv6'] ?? null)) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }
        if ($addresses === []) {
            throw new \RuntimeException("Could not resolve image host: $host");
        }

        foreach ($addresses as $address) {
            if (!$this->allowPrivateHosts && !self::isPublicAddress($address)) {
                throw new \InvalidArgumentException("Image host is not a public address: $host");
            }
        }

        return $addresses[0];
    }

    private function resolveLocation(string $base, string $location): string
    {
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $location) === 1) {
            return $location;
        }

        ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'target' => $target] = $this->parseUrl($base);
        if (str_starts_with($location, '//')) {
            return "$scheme:$location";
        }

        if (!str_starts_with($location, '/')) {
            $directory = (string) preg_replace('~[^/]*(\?.*)?$~D', '', $target, 1);
            while (preg_match('~^\.\.?/~', $location, $match) === 1) {
                $location = substr($location, strlen($match[0]));
                $directory = $match[0] === './' ? $directory : (string) preg_replace('~[^/]+/$~D', '', $directory);
            }
            $location = $directory . $location;
        }

        return $scheme . '://' . (str_contains($host, ':') ? "[$host]" : $host) . ":$port$location";
    }
}
