<?php

declare(strict_types=1);

namespace PdfLib\Html;

/**
 * HTTP over PHP streams, with one deadline for the whole request.
 *
 * @internal
 */
final class SocketTransport implements HttpTransport
{
    private const MAX_HEADER_BYTES = 65536;

    public function get(
        string $address,
        int $port,
        bool $tls,
        string $host,
        string $target,
        float $deadline,
        int $maxBytes,
    ): array {
        if ($tls && !extension_loaded('openssl')) {
            throw new ConversionException('The openssl extension is required for https');
        }

        $context = stream_context_create(['ssl' => [
            'peer_name' => trim($host, '[]'),
            'SNI_enabled' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
        ]]);
        $remote = sprintf('%s://%s:%d', $tls ? 'ssl' : 'tcp', str_contains($address, ':') ? "[$address]" : $address, $port);
        $socket = @stream_socket_client($remote, $code, $message, self::remaining($deadline), STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new ConversionException("Could not connect to $host" . ($message !== '' ? ": $message" : ''));
        }

        try {
            stream_set_blocking($socket, false);
            $hostHeader = $host . ($port === ($tls ? 443 : 80) ? '' : ":$port");
            self::write($socket, "GET $target HTTP/1.1\r\nHost: $hostHeader\r\nUser-Agent: PdfLib/1.0\r\n"
                . "Accept: */*\r\nAccept-Encoding: identity\r\nConnection: close\r\n\r\n", $deadline);

            return self::readResponse($socket, $deadline, $maxBytes);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     */
    private static function write($socket, string $data, float $deadline): void
    {
        while ($data !== '') {
            $written = @fwrite($socket, $data);
            if ($written === false) {
                throw new ConversionException('The connection was closed');
            }
            $data = substr($data, $written);
            if ($data !== '') {
                self::wait($socket, $deadline, true);
            }
        }
    }

    /**
     * @param resource $socket
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function readResponse($socket, float $deadline, int $maxBytes): array
    {
        $data = '';
        $headers = [];
        $status = $bodyStart = 0;
        // Room for the sizes in a chunked body
        $limit = self::MAX_HEADER_BYTES + (int) ($maxBytes * 1.25) + 1024;

        while (true) {
            $part = @fread($socket, 65536);
            if ($part === false || $part === '') {
                if (feof($socket)) {
                    break;
                }
                self::wait($socket, $deadline, false);
                continue;
            }
            self::remaining($deadline);
            $data .= $part;

            if ($status === 0) {
                $bodyStart = strpos($data, "\r\n\r\n");
                if ($bodyStart === false) {
                    if (strlen($data) > self::MAX_HEADER_BYTES) {
                        throw new ConversionException('The response headers are too large');
                    }
                    continue;
                }
                [$status, $headers] = self::parseHeaders(substr($data, 0, $bodyStart));
                $bodyStart += 4;
                if (preg_match('/^\d+$/D', $headers['content-length'] ?? '') === 1 && (float) $headers['content-length'] > $maxBytes) {
                    throw new ConversionException("The response is larger than $maxBytes bytes");
                }
            }
            if (strlen($data) > $limit) {
                throw new ConversionException("The response is larger than $maxBytes bytes");
            }
            if (isset($headers['content-length']) && strlen($data) - $bodyStart >= (int) $headers['content-length']) {
                break;
            }
        }

        if ($status === 0) {
            throw new ConversionException('The server sent no valid response');
        }

        $body = substr($data, (int) $bodyStart);
        if (stripos($headers['transfer-encoding'] ?? '', 'chunked') !== false) {
            $body = self::decodeChunks($body);
        } elseif (isset($headers['content-length'])) {
            if (strlen($body) < (int) $headers['content-length']) {
                throw new ConversionException('The response is incomplete');
            }
            $body = substr($body, 0, (int) $headers['content-length']);
        }
        if (strlen($body) > $maxBytes) {
            throw new ConversionException("The response is larger than $maxBytes bytes");
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    /**
     * @return array{int, array<string, string>}
     */
    private static function parseHeaders(string $data): array
    {
        $lines = explode("\r\n", $data);
        if (preg_match('~^HTTP/1\.[01] (\d{3})~', $lines[0], $match) !== 1) {
            throw new ConversionException('The server sent no valid response');
        }

        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] ??= trim($parts[1]);
            }
        }

        return [(int) $match[1], $headers];
    }

    private static function decodeChunks(string $data): string
    {
        $result = '';
        $position = 0;

        while (preg_match('/\G([0-9a-f]{1,8})[^\r\n]{0,256}\r\n/i', $data, $match, 0, $position) === 1) {
            $length = (int) hexdec($match[1]);
            $position += strlen($match[0]);
            if ($length === 0) {
                return $result;
            }
            if ($position + $length + 2 > strlen($data)) {
                break;
            }
            $result .= substr($data, $position, $length);
            $position += $length + 2;
        }

        throw new ConversionException('The response is incomplete');
    }

    /**
     * @param resource $socket
     */
    private static function wait($socket, float $deadline, bool $forWriting): void
    {
        $read = $forWriting ? [] : [$socket];
        $write = $forWriting ? [$socket] : [];
        $except = null;
        // Short waits, because TLS can hold back data that select does not see
        $seconds = min(self::remaining($deadline), 0.2);
        @stream_select($read, $write, $except, 0, (int) ($seconds * 1_000_000));
    }

    private static function remaining(float $deadline): float
    {
        $seconds = $deadline - microtime(true);
        if ($seconds <= 0) {
            throw new ConversionException('The request took too long');
        }

        return $seconds;
    }
}
