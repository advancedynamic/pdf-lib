<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Security\Signature\Http\CurlHttpClient;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Tests\Support\TestOutput;
use PHPUnit\Framework\TestCase;

/**
 * Runs against the web server of PHP on the local host.
 */
final class CurlHttpClientTest extends TestCase
{
    /** @var array<int, resource> */
    private static array $processes = [];

    /** @var array<int, string> */
    private static array $urls = [];

    public static function setUpBeforeClass(): void
    {
        $router = TestOutput::directory('http') . '/router.php';
        file_put_contents($router, <<<'PHP'
            <?php
            $query = parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ?? '';
            parse_str($query, $arguments);
            switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
                case '/echo':
                    header('Content-Type: application/json');
                    echo json_encode([
                        'method' => $_SERVER['REQUEST_METHOD'],
                        'body' => file_get_contents('php://input'),
                        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
                        'secret' => $_SERVER['HTTP_X_SECRET'] ?? null,
                        'accept' => $_SERVER['HTTP_ACCEPT'] ?? null,
                    ]);
                    break;
                case '/redirect':
                    header('Location: ' . $arguments['to'], true, (int) $arguments['status']);
                    break;
                case '/loop':
                    header('Location: /loop', true, 302);
                    break;
                case '/large':
                    for ($i = 0; $i < 100; $i++) {
                        echo str_repeat('x', 10000);
                        flush();
                    }
                    break;
                case '/slow':
                    sleep(3);
                    break;
                default:
                    http_response_code(404);
            }
            PHP);

        // The third one is for the slow request, which would keep the next test waiting.
        for ($i = 0; $i < 3; $i++) {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            if ($socket === false) {
                self::markTestSkipped('No local port is available');
            }
            $address = (string) stream_socket_get_name($socket, false);
            fclose($socket);

            $process = proc_open([PHP_BINARY, '-S', $address, $router], [
                ['file', '/dev/null', 'r'],
                ['file', '/dev/null', 'w'],
                ['file', '/dev/null', 'w'],
            ], $pipes);
            if (!is_resource($process)) {
                self::markTestSkipped('The web server does not start');
            }
            self::$processes[] = $process;
            self::$urls[] = "http://$address";

            for ($try = 0; @stream_socket_client("tcp://$address", $code, $message, 1) === false; $try++) {
                if ($try > 100) {
                    self::markTestSkipped('The web server does not answer');
                }
                usleep(20000);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        self::$processes = self::$urls = [];
    }

    public function testPost(): void
    {
        $answer = $this->request('POST', '/echo', ['X-Secret' => 'a', 'Accept' => 'b/c'], "binary\x00body");

        self::assertSame('POST', $answer['method']);
        self::assertSame('a', $answer['secret']);
        self::assertSame('b/c', $answer['accept']);
        self::assertSame("binary\x00body", $answer['body']);
    }

    public function testRedirectKeepsTheRequestOnTheSameServer(): void
    {
        $answer = $this->request('POST', '/redirect?status=302&to=/echo', ['X-Secret' => 'a'], 'body');

        self::assertSame(['POST', 'body', 'a'], [$answer['method'], $answer['body'], $answer['secret']]);
    }

    public function testRedirectToAnotherServerDropsCredentials(): void
    {
        $answer = $this->request(
            'POST',
            '/redirect?status=307&to=' . urlencode(self::$urls[1] . '/echo'),
            ['X-Secret' => 'a', 'Authorization' => 'Basic b', 'Accept' => 'c/d'],
            'body',
        );

        self::assertSame('body', $answer['body']);
        self::assertSame('c/d', $answer['accept']);
        self::assertNull($answer['secret']);
        self::assertNull($answer['authorization']);
    }

    /**
     * @dataProvider provideFailures
     */
    public function testFailures(string $path, string $message): void
    {
        $started = microtime(true);
        try {
            $server = self::$urls[$path === '/slow' ? 2 : 0];
            (new CurlHttpClient())->request('GET', $server . $path, [], '', 1, 100000);
            self::fail('The request should fail');
        } catch (SignatureException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertLessThan(2.5, microtime(true) - $started);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideFailures(): array
    {
        return [
            'status' => ['/missing', 'HTTP status 404'],
            'endless redirects' => ['/loop', 'Too many redirects'],
            'redirect to a file' => ['/redirect?status=302&to=file:///etc/passwd', 'Only http and https'],
            'redirect to another protocol' => ['/redirect?status=302&to=gopher://127.0.0.1/x', 'Only http and https'],
            'too large without announced size' => ['/large', 'larger than 100000 bytes'],
            'too slow' => ['/slow', 'failed'],
        ];
    }

    /**
     * @dataProvider provideUrls
     */
    public function testOnlyWebAddressesAreAllowed(string $url): void
    {
        $this->expectException(SignatureException::class);
        (new CurlHttpClient())->request('GET', $url);
    }

    /**
     * @return list<array{string}>
     */
    public static function provideUrls(): array
    {
        return [
            ['file:///etc/passwd'],
            ['ldap://127.0.0.1/cn=x'],
            ['php://stdin'],
            ['/etc/passwd'],
            ['http://'],
            [''],
            ['http://user:secret@127.0.0.1/'],
            ["http://127.0.0.1/\r\nX: y"],
        ];
    }

    public function testHeadersCannotBeInjected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new CurlHttpClient())->request('GET', self::$urls[0] . '/echo', ['X-Test' => "a\r\nX-Secret: b"]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $answer = json_decode(
            (new CurlHttpClient())->request($method, self::$urls[0] . $path, $headers, $body, 5),
            true,
        );
        self::assertIsArray($answer);

        return $answer;
    }
}
