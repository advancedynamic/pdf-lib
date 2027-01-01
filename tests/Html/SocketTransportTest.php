<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Html\ConversionException;
use PdfLib\Html\SocketTransport;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a server on the loopback interface.
 */
final class SocketTransportTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function testReadsBodyWithLength(): void
    {
        $response = $this->get("HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: 5\r\n\r\nhelloEXTRA");

        self::assertSame(200, $response['status']);
        self::assertSame('text/plain', $response['headers']['content-type']);
        self::assertSame('hello', $response['body']);
    }

    public function testReadsChunkedBody(): void
    {
        $response = $this->get("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\nA;x=1\r\n0123456789\r\n0\r\n\r\n");

        self::assertSame('abc0123456789', $response['body']);
    }

    public function testRefusesLargeIncompleteAndInvalidResponses(): void
    {
        $responses = [
            "HTTP/1.1 200 OK\r\nContent-Length: 999999999\r\n\r\n",
            "HTTP/1.1 200 OK\r\n\r\n" . str_repeat('x', 200_000),
            "HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\nabc",
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nab",
            "SSH-2.0-x\r\n\r\n",
            'HTTP/1.1 200 OK' . str_repeat("\r\nX: " . str_repeat('y', 1000), 100),
        ];
        foreach ($responses as $response) {
            try {
                $this->get($response);
                self::fail('Accepted: ' . substr($response, 0, 60));
            } catch (ConversionException) {
                self::addToAssertionCount(1);
            }
            $this->tearDown();
        }
    }

    public function testSlowServerHitsTheDeadline(): void
    {
        $start = microtime(true);
        try {
            $this->get("HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n" . str_repeat('x', 50), true, 0.6);
            self::fail('The deadline has no effect');
        } catch (ConversionException $e) {
            self::assertStringContainsString('too long', $e->getMessage());
        }
        self::assertLessThan(3, microtime(true) - $start);
    }

    /**
     * @param bool $slow Send one byte every 50 ms
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function get(string $response, bool $slow = false, float $timeout = 5.0): array
    {
        // The response goes through stdin, because Linux limits one argument to 128 KB
        $code = '$r = stream_get_contents(STDIN); $s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
            . '$c = stream_socket_accept($s, 10); fread($c, 4096);'
            . '$argv[1] === "1" || fwrite($c, $r); if ($argv[1] === "1") foreach (str_split($r) as $b) { @fwrite($c, $b); usleep(50000); }';
        $process = proc_open(
            [PHP_BINARY, '-r', $code, $slow ? '1' : '0'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->process = $process;
        fwrite($pipes[0], $response);
        fclose($pipes[0]);
        $port = (int) substr((string) strrchr((string) fgets($pipes[1]), ':'), 1);
        self::assertGreaterThan(0, $port);

        return (new SocketTransport())->get('127.0.0.1', $port, false, 'example.test', '/', microtime(true) + $timeout, 50_000);
    }
}
