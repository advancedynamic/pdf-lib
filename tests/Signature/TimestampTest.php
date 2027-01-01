<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Asn1\Der;
use PdfLib\Security\Signature\Cms\SignedData;
use PdfLib\Security\Signature\Http\HttpClient;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\Signer;
use PdfLib\Security\Signature\TimestampClient;
use PdfLib\Security\Signature\TimestampToken;

/**
 * RFC 3161 timestamps, issued by openssl.
 */
final class TimestampTest extends SigningTestCase
{
    private TestPki $pki;

    protected function setUp(): void
    {
        $this->pki = TestPki::get() ?? self::markTestSkipped('OpenSSL 3 is not installed');
    }

    public function testTokenIsEmbedded(): void
    {
        $signer = self::signer(self::onePage())->enableTimestamp(TestPki::TSA_URL)->setHttpClient($this->pki->client());
        $pdf = $signer->sign();

        self::assertSame(Signer::LEVEL_T, $signer->getSignatureLevel());
        self::assertSame([], $signer->getWarnings());

        $result = Signer::verifyContent($pdf, [$this->pki->certificate('root')]);
        $timestamp = $result['signatures'][0]['timestamp'];
        self::assertTrue($result['valid']);
        self::assertNotNull($timestamp);
        self::assertTrue($timestamp['valid']);
        self::assertTrue($timestamp['trusted']);
        self::assertSame('Test Timestamps', $timestamp['server']);
        self::assertEqualsWithDelta(time(), $timestamp['time']?->getTimestamp(), 60);
        self::assertOpenSslAccepts($pdf, self::identity()[0]);
        self::assertQpdfAccepts($pdf);

        // The token covers the signature value, as openssl confirms.
        $signature = SignedData::fromNode(Asn1Node::parsePrefix(self::extract($pdf)['signature']))->signer;
        $this->pki->write('value', $signature->getSignature());
        $this->pki->write('token', (string) $signature->getTimestampToken());
        self::assertStringContainsString('Verification: OK', $this->pki->run(
            'ts',
            '-verify',
            '-data',
            'value',
            '-in',
            'token',
            '-token_in',
            '-CAfile',
            'root.crt',
        ));
    }

    public function testTrustOfTheServerIsNotImplied(): void
    {
        $pdf = self::signer(self::onePage())->enableTimestamp(TestPki::TSA_URL)
            ->setHttpClient($this->pki->client())->sign();

        self::assertNull(Signer::verifyContent($pdf)['signatures'][0]['timestamp']['trusted'] ?? null);
        self::assertFalse(
            Signer::verifyContent($pdf, [self::certificate()])['signatures'][0]['timestamp']['trusted'] ?? null,
        );
    }

    public function testUnreachableServerMakesSigningFail(): void
    {
        $signer = self::signer(self::onePage())->enableTimestamp(TestPki::TSA_URL)
            ->setHttpClient($this->pki->client()->with(TestPki::TSA_URL, null));

        try {
            $signer->sign();
            self::fail('There is no timestamp');
        } catch (SignatureException $e) {
            self::assertStringContainsString('timestamp', $e->getMessage());
            self::assertNull($signer->getSignatureLevel());
        }

        $pdf = $signer->allowLowerLevel()->sign();
        self::assertSame(Signer::LEVEL_B, $signer->getSignatureLevel());
        self::assertSame(Signer::LEVEL_T, $signer->getRequestedLevel());
        self::assertCount(1, $signer->getWarnings());
        self::assertTrue(Signer::verifyContent($pdf)['valid']);
        self::assertNull(Signer::verifyContent($pdf)['signatures'][0]['timestamp']);
    }

    /**
     * @dataProvider provideBadAnswers
     *
     * @param \Closure(TestPki, string): string $answer
     */
    public function testBadAnswerIsRefused(\Closure $answer, string $message): void
    {
        $client = new FakeHttpClient([
            TestPki::TSA_URL => fn(string $request): string => $answer($this->pki, $request),
        ]);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage($message);
        (new TimestampClient(TestPki::TSA_URL))->setHttpClient($client)->getTimestamp('data');
    }

    /**
     * @return array<string, array{\Closure(TestPki, string): string, string}>
     */
    public static function provideBadAnswers(): array
    {
        $request = static fn(string $data, string $nonce): string => Der::sequence(
            Der::integer(1),
            Der::sequence(
                Der::sequence(Der::oid('2.16.840.1.101.3.4.2.1')),
                Der::octetString(hash('sha256', $data, true)),
            ),
            $nonce,
            Der::boolean(true),
        );
        $nonceOf = static fn(string $der): string => Asn1Node::parse($der)->getSequence(3)[2]->getDer();

        return [
            'replayed answer' => [
                static fn(TestPki $pki, string $der): string => $pki->timestamp($request('data', Der::integer(5))),
                'nonce',
            ],
            'answer without nonce' => [
                static fn(TestPki $pki, string $der): string => $pki->timestamp($request('data', '')),
                'nonce',
            ],
            'other data' => [
                static fn(TestPki $pki, string $der): string => $pki->timestamp($request('other', $nonceOf($der))),
                'other data',
            ],
            'without certificate' => [
                static fn(TestPki $pki, string $der): string => $pki->timestamp(str_replace("\x01\x01\xFF", "\x01\x01\x00", $der)),
                'certificate is missing',
            ],
            'changed time' => [
                static function (TestPki $pki, string $der): string {
                    $answer = $pki->timestamp($der);
                    $time = TimestampToken::fromDer(Asn1Node::parse($answer)->getSequence(2)[1]->getDer())->getTime();

                    return str_replace(
                        $time->format('YmdHis'),
                        $time->modify('+1 hour')->format('YmdHis'),
                        $answer,
                    );
                },
                'does not match the signed digest',
            ],
            'rejection' => [
                static fn(): string => Der::sequence(Der::sequence(
                    Der::integer(2),
                    Der::sequence(Der::encode(0x0C, "quota exceeded\n")),
                )),
                'rejected with status 2: quota exceeded?',
            ],
            'granted without token' => [
                static fn(): string => Der::sequence(Der::sequence(Der::integer(0))),
                'No timestamp token',
            ],
            'HTML page' => [static fn(): string => '<html></html>', 'ASN.1'],
            'nothing' => [static fn(): string => '', 'ASN.1'],
        ];
    }

    public function testCertificateHasToBeMeantForTimestamps(): void
    {
        $token = TimestampToken::fromDer($this->getToken('data'));
        $this->pki->write('info', (string) SignedData::parse($token->getDer())->content);
        $this->pki->run(
            'cms',
            '-sign',
            '-binary',
            '-nodetach',
            '-cades',
            '-md',
            'sha256',
            '-in',
            'info',
            '-outform',
            'DER',
            '-econtent_type',
            '1.2.840.113549.1.9.16.1.4',
            '-signer',
            'tls.crt',
            '-inkey',
            'tls.key',
            '-out',
            'forged',
        );

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('not meant for timestamps');
        TimestampToken::fromDer($this->pki->read('forged'))->verify('data');
    }

    public function testServerWithoutTrustedRootIsRefused(): void
    {
        $client = (new TimestampClient(TestPki::TSA_URL))->setHttpClient($this->pki->client())
            ->setTrustedRoots([$this->pki->certificate('root')]);
        self::assertNotSame('', $client->getTimestamp('data'));

        $this->expectException(SignatureException::class);
        $client->setTrustedRoots([self::certificate()])->getTimestamp('data');
    }

    public function testKnownCertificateNeedNotBeInTheToken(): void
    {
        $token = (new TimestampClient(TestPki::TSA_URL))->setHttpClient($this->pki->client())
            ->setRequestCertificate(false)->addCertificate($this->pki->certificate('tsa'))->getTimestamp('data');

        self::assertSame([], TimestampToken::fromDer($token)->getCertificates());
    }

    public function testCredentialsAreSentAsHeader(): void
    {
        $http = $this->pki->client();
        (new TimestampClient(TestPki::TSA_URL))->setHttpClient($http)->setCredentials('user', 'secret')->getTimestamp('data');

        self::assertSame('Basic ' . base64_encode('user:secret'), $http->headers['Authorization']);
        self::assertSame('application/timestamp-query', $http->headers['Content-Type']);
    }

    public function testOtherFailuresOfAnHttpClientAreNotSwallowed(): void
    {
        $client = new class implements HttpClient {
            public function request(
                string $method,
                string $url,
                array $headers = [],
                string $body = '',
                int $timeout = 30,
                int $maxResponseSize = 1048576,
            ): string {
                throw new \RuntimeException('proxy down');
            }
        };

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('proxy down');
        self::signer(self::onePage())->enableTimestamp('http://x.test')->setHttpClient($client)->sign();
    }

    private function getToken(string $data): string
    {
        return (new TimestampClient(TestPki::TSA_URL))->setHttpClient($this->pki->client())->getTimestamp($data);
    }
}
