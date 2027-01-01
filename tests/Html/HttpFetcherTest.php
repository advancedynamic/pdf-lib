<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Html\ConversionException;
use PdfLib\Html\HtmlConverter;
use PdfLib\Html\HttpFetcher;
use PdfLib\Html\HttpTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpFetcherTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];

    #[DataProvider('provideRefusedUrls')]
    public function testRefusedUrls(string $url): void
    {
        $fetcher = $this->createFetcher([]);

        try {
            $fetcher->fetch($url);
            self::fail('The URL was accepted');
        } catch (ConversionException) {
            self::assertSame([], $this->requests);
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideRefusedUrls(): iterable
    {
        yield ['file:///etc/hosts'];
        yield ['/etc/hosts'];
        yield ['php://filter/resource=/etc/hosts'];
        yield ['data:text/html,x'];
        yield ['ftp://public.test/'];
        yield ['gopher://public.test/'];
        yield ['http://user:pass@public.test/'];
        yield ['http://public.test\\@private.test/'];
        yield ['http://public.test:0/'];
        yield ['http://public.test:99999/'];
        yield ["http://public.test
X: y/"];
        yield ['http://127.0.0.1/'];
        yield ['http://10.1.2.3/'];
        yield ['http://172.31.0.1/'];
        yield ['http://192.168.0.1/'];
        yield ['http://169.254.169.254/latest/meta-data/'];
        yield ['http://100.64.0.1/'];
        yield ['http://0.0.0.0/'];
        yield ['http://[::1]/'];
        yield ['http://[fd00::1]/'];
        yield ['http://[fe80::1]/'];
        yield ['http://[::ffff:127.0.0.1]/'];
        yield ['http://[64:ff9b::7f00:1]/'];
        yield ['http://[2002:7f00:1::]/'];
        yield ['http://private.test/'];
        yield ['http://mixed.test/'];
        yield ['http://unknown.test/'];
    }

    public function testSystemResolverFindsLoopbackInUnusualNotation(): void
    {
        foreach (['http://localhost/', 'http://2130706433/', 'http://0x7f.1/'] as $url) {
            try {
                (new HttpFetcher(timeout: 2))->fetch($url);
                self::fail("The URL was accepted: $url");
            } catch (ConversionException $e) {
                self::assertMatchesRegularExpression('/not public|Could not resolve/', $e->getMessage());
            }
        }
    }

    public function testConnectsToTheCheckedAddress(): void
    {
        $response = $this->createFetcher([self::ok('hello')])->fetch("https://public.test:8443/a b?q=\u{E9}#frag");

        self::assertSame('hello', $response['body']);
        self::assertSame(['8.8.8.8 8443 tls public.test /a%20b?q=%C3%A9'], $this->requests);
    }

    public function testLineBreaksCannotAddHeaders(): void
    {
        $this->createFetcher([self::ok('')])->fetch("http://public.test/a\r\nX: y\n");

        self::assertSame(['8.8.8.8 80 - public.test /a%0D%0AX:%20y%0A'], $this->requests);
    }

    public function testFollowsAndChecksRedirects(): void
    {
        $fetcher = $this->createFetcher([self::redirect('//other.test/x/y'), self::redirect('../z'), self::ok('done')]);
        $response = $fetcher->fetch('http://public.test/');

        self::assertSame('http://other.test/z', $response['url']);
        self::assertSame(['8.8.8.8 80 - public.test /', '1.1.1.1 80 - other.test /x/y', '1.1.1.1 80 - other.test /z'], $this->requests);
    }

    #[DataProvider('provideRefusedRedirects')]
    public function testRefusedRedirects(string $target): void
    {
        $fetcher = $this->createFetcher([self::redirect($target), self::ok('secret')]);

        try {
            $fetcher->fetch('http://public.test/');
            self::fail('The redirect was followed');
        } catch (ConversionException) {
            self::assertCount(1, $this->requests);
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideRefusedRedirects(): iterable
    {
        yield ['http://127.0.0.1/'];
        yield ['http://private.test/'];
        yield ['file:///etc/hosts'];
        yield [''];
    }

    public function testRedirectLimit(): void
    {
        $fetcher = $this->createFetcher(array_fill(0, 10, self::redirect('/again')));

        try {
            $fetcher->fetch('http://public.test/');
            self::fail('Redirects are not limited');
        } catch (ConversionException) {
            self::assertCount(4, $this->requests);
        }
    }

    public function testErrorStatusAndSize(): void
    {
        foreach ([['status' => 404, 'headers' => [], 'body' => 'x'], self::ok(str_repeat('x', 1001))] as $response) {
            try {
                $this->createFetcher([$response])->fetch('http://public.test/');
                self::fail('The response was accepted');
            } catch (ConversionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array{string, string, string} $case
     */
    #[DataProvider('provideRelativeUrls')]
    public function testResolveUrl(array $case): void
    {
        self::assertSame($case[2], HttpFetcher::resolveUrl($case[0], $case[1]));
    }

    /**
     * @return iterable<array{array{string, string, string}}>
     */
    public static function provideRelativeUrls(): iterable
    {
        yield [['https://example.com', 'a.png', 'https://example.com/a.png']];
        yield [['https://example.com/dir/', 'a.png', 'https://example.com/dir/a.png']];
        yield [['https://example.com/dir/page.html?x=/y', 'a.png?b', 'https://example.com/dir/a.png?b']];
        yield [['https://example.com/a/b/c', '../../../d/./e', 'https://example.com/d/e']];
        yield [['https://example.com/a/b', '/c', 'https://example.com/c']];
        yield [['https://example.com/a/b?x', '?y', 'https://example.com/a/b?y']];
        yield [['https://example.com/a', '//other.com/x', 'https://other.com/x']];
        yield [['https://example.com/a', 'http://other.com/x#f', 'http://other.com/x']];
    }

    public function testConvertUrlUsesCharsetAndBaseOfTheResponse(): void
    {
        $image = HtmlImageTest::createPng();
        $page = ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=ISO-8859-1'], 'body' => "<p>caf\xE9 <img src=\"i.png\" alt=\"ALT\"></p>"];

        $converter = HtmlConverter::create()->setHttpFetcher($this->createFetcher([$page]));
        $pdf = $converter->convertUrl('http://public.test/dir/page');
        self::assertSame("caf\u{E9} |ALT", DrawnText::readStrings($pdf)[0]);
        self::assertCount(1, $this->requests);
        self::assertStringContainsString('not allowed', $converter->getWarnings()[0]);

        $converter = HtmlConverter::create()->allowRemoteImages()->setHttpFetcher($this->createFetcher([$page, self::ok($image)]));
        $pdf = $converter->convertUrl('http://public.test/dir/page');
        self::assertSame('8.8.8.8 80 - public.test /dir/i.png', end($this->requests));
        self::assertCount(1, $pdf->getPages()[0]?->getImages() ?? []);
    }

    public function testRemotePageNeverReadsLocalImages(): void
    {
        $directory = \PdfLib\Tests\Support\TestOutput::directory('html-remote');
        file_put_contents("$directory/local.png", HtmlImageTest::createPng());

        $converter = HtmlConverter::create()
            ->setImageDirectory($directory)
            ->setHttpFetcher($this->createFetcher([self::ok('<img src="local.png" alt="ALT"><img src="file:///local.png">')]));
        $pdf = $converter->convertUrl('http://public.test/');

        self::assertSame([], $pdf->getPages()[0]?->getImages());
        self::assertCount(2, $converter->getWarnings());
    }

    public function testConvertUrlRefusesLocalFiles(): void
    {
        $this->expectException(ConversionException::class);
        HtmlConverter::create()->convertUrl(__FILE__);
    }

    /**
     * @param list<array{status: int, headers: array<string, string>, body: string}> $responses
     */
    private function createFetcher(array $responses): HttpFetcher
    {
        $this->requests = [];
        $record = function (string $request): void {
            $this->requests[] = $request;
        };
        $transport = new class ($responses, $record) implements HttpTransport {
            /**
             * @param list<array{status: int, headers: array<string, string>, body: string}> $responses
             * @param \Closure(string): void $record
             */
            public function __construct(private array $responses, private readonly \Closure $record) {}

            public function get(string $address, int $port, bool $tls, string $host, string $target, float $deadline, int $maxBytes): array
            {
                ($this->record)("$address $port " . ($tls ? 'tls' : '-') . " $host $target");

                return array_shift($this->responses) ?? throw new \LogicException('No response left');
            }
        };

        return new HttpFetcher(
            maxBytes: 1000,
            transport: $transport,
            resolver: static fn(string $host): array => match ($host) {
                'public.test' => ['8.8.8.8'],
                'other.test' => ['1.1.1.1', '2606:4700:4700::1111'],
                'private.test' => ['192.168.1.1'],
                'mixed.test' => ['8.8.8.8', '::1'],
                default => [],
            },
        );
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function ok(string $body): array
    {
        return ['status' => 200, 'headers' => [], 'body' => $body];
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function redirect(string $target): array
    {
        return ['status' => 302, 'headers' => ['location' => $target], 'body' => ''];
    }
}
