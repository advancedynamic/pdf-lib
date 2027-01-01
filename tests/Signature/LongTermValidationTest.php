<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Parser\Object\PdfStream;
use PdfLib\Security\Signature\Asn1\Asn1Node;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\CertificateRevokedException;
use PdfLib\Security\Signature\Cms\SignedData;
use PdfLib\Security\Signature\LtvValidator;
use PdfLib\Security\Signature\Pdf\ValidationDataWriter;
use PdfLib\Security\Signature\Revocation\OcspResponse;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\SignatureVerifier;
use PdfLib\Security\Signature\Signer;

/**
 * Revocation data, issued by openssl.
 */
final class LongTermValidationTest extends SigningTestCase
{
    private TestPki $pki;

    protected function setUp(): void
    {
        $this->pki = TestPki::get() ?? self::markTestSkipped('OpenSSL 3 is not installed');
    }

    public function testValidationDataIsAdded(): void
    {
        $signer = $this->ltvSigner();
        $pdf = $signer->sign();

        self::assertSame(Signer::LEVEL_LTV, $signer->getSignatureLevel());
        self::assertSame([], $signer->getWarnings());
        // Signer, two CAs, timestamp server and OCSP responder.
        self::assertSame(5, self::countItems($pdf, 'DSS/Certs'));
        self::assertSame(2, self::countItems($pdf, 'DSS/OCSPs'));
        self::assertSame(1, self::countItems($pdf, 'DSS/CRLs'));
        $key = strtoupper(sha1(self::extract($pdf)['signature']));
        self::assertSame(2, self::countItems($pdf, "DSS/VRI/$key/OCSP"));
        self::assertQpdfAccepts($pdf);

        $result = Signer::verifyContent($pdf, [$this->pki->certificate('root')]);
        self::assertTrue($result['valid']);
        self::assertTrue($result['trusted']);
        self::assertFalse($result['coversWholeDocument']);
        self::assertSame('validation-data', $result['signatures'][0]['laterChanges']);
        self::assertSame('good', $result['signatures'][0]['trust']['revocation']);
        self::assertSame(['Alice Signer', 'Test Issuing CA', 'Test Root'], $result['signatures'][0]['trust']['chain']);

        // openssl accepts the chain with the embedded list.
        $crl = self::lookup($pdf, 'DSS/CRLs/0');
        self::assertInstanceOf(PdfStream::class, $crl);
        $this->pki->write('embedded.der', $crl->getData());
        $this->pki->run('crl', '-inform', 'DER', '-in', 'embedded.der', '-out', 'embedded.pem');
        self::assertStringContainsString('OK', $this->pki->run(
            'verify',
            '-crl_check',
            '-CAfile',
            'root.crt',
            '-CRLfile',
            'embedded.pem',
            'tsa.crt',
        ));
    }

    public function testSecondSignatureExtendsTheStore(): void
    {
        $first = $this->ltvSigner()->sign();
        $second = $this->ltvSigner($first)->sign();

        self::assertSame(5, self::countItems($second, 'DSS/Certs'));
        self::assertCount(2, (array) self::lookup($second, 'DSS/VRI')?->getValue());
        $result = Signer::verifyContent($second, [$this->pki->certificate('root')]);
        self::assertTrue($result['valid'], implode("\n", $result['errors']));
        self::assertTrue($result['trusted']);
        self::assertSame(['signatures', 'validation-data'], array_column($result['signatures'], 'laterChanges'));
        self::assertQpdfAccepts($second);
    }

    public function testCertifiedDocumentMayGetValidationData(): void
    {
        $pdf = $this->ltvSigner()->setSignatureField(self::field('C')->asCertifyNoChanges())->sign();

        $result = Signer::verifyContent($pdf);
        self::assertTrue($result['valid']);
        self::assertTrue($result['signatures'][0]['changesPermitted']);
    }

    public function testValidationDataNeedsATimestamp(): void
    {
        $signer = $this->ltvSigner()->disableTimestamp();

        $pdf = $signer->allowLowerLevel()->sign();
        self::assertSame(Signer::LEVEL_B, $signer->getSignatureLevel());
        self::assertNotNull(self::lookup($pdf, 'DSS'));

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('needs a timestamp');
        $signer->allowLowerLevel(false)->sign();
    }

    public function testMissingRevocationDataMakesSigningFail(): void
    {
        $client = $this->pki->client()->with(TestPki::OCSP_URL, null)->with(TestPki::CRL_URL, null);
        $signer = $this->ltvSigner()->setHttpClient($client);

        try {
            $signer->sign();
            self::fail('There is no revocation data');
        } catch (SignatureException $e) {
            self::assertStringContainsString('Alice Signer', $e->getMessage());
            self::assertStringContainsString('Connection refused', $e->getMessage());
        }

        $pdf = $signer->allowLowerLevel()->sign();
        self::assertSame(Signer::LEVEL_T, $signer->getSignatureLevel());
        self::assertNull(self::lookup($pdf, 'DSS'));
        self::assertNotSame([], $signer->getWarnings());
    }

    public function testMissingIssuerMakesSigningFail(): void
    {
        $signer = self::signerFor($this->pki, 'signer')->enableTimestamp(TestPki::TSA_URL)->enableLtv()
            ->setHttpClient($this->pki->client());

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('No trusted issuer found');
        $signer->sign();
    }

    public function testRevokedCertificateAlwaysMakesSigningFail(): void
    {
        $this->pki->issue('revoked', 'Revoked Signer', 'issuing', 'signer');
        $this->pki->revoke('revoked');

        $this->expectException(CertificateRevokedException::class);
        $this->ltvSigner(null, 'revoked')->allowLowerLevel()->sign();
    }

    public function testListIsUsedWhenTheResponderFails(): void
    {
        $validator = $this->validator();
        $client = $this->pki->client()->with(TestPki::OCSP_URL, static fn(): string => "\x30\x03\x0A\x01\x06");

        $validator->setHttpClient($client)->collect([$this->pki->certificate('signer')]);

        self::assertContains(TestPki::CRL_URL, $client->requests);
        self::assertStringContainsString('CRL', $validator->checkRevocation($this->pki->certificate('signer'))['message']);
    }

    public function testFetchReportsEveryFailure(): void
    {
        $result = $this->validator()->setHttpClient(new FakeHttpClient([]))->fetchValidationData();

        self::assertSame(0, $result['ocsp'] + $result['crl']);
        self::assertCount(4, $result['errors']);
    }

    public function testStatusFromOcsp(): void
    {
        $this->pki->issue('later-revoked', 'Later Revoked', 'issuing', 'signer');
        $certificate = $this->pki->certificate('later-revoked');
        $good = $this->fetchOcsp($certificate);
        $this->pki->revoke('later-revoked');
        $revoked = $this->fetchOcsp($certificate);

        self::assertSame(LtvValidator::CERT_GOOD, $this->validator($good)->checkRevocation($certificate)['status']);
        self::assertSame(LtvValidator::CERT_REVOKED, $this->validator($revoked)->checkRevocation($certificate)['status']);
        // A revocation counts even if an older answer says otherwise.
        self::assertSame(
            LtvValidator::CERT_REVOKED,
            $this->validator($good, $revoked)->checkRevocation($certificate)['status'],
        );
        // It does not change the past.
        $before = $this->validator($revoked)->checkRevocation($certificate, new \DateTimeImmutable('-1 hour'));
        self::assertSame(LtvValidator::CERT_GOOD, $before['status']);
        self::assertNotNull($before['revokedAt']);
        // The answer expires after seven days.
        $after = $this->validator($good)->checkRevocation($certificate, new \DateTimeImmutable('+8 days'));
        self::assertSame(LtvValidator::CERT_UNKNOWN, $after['status']);
        self::assertStringContainsString('out of date', $after['message']);
    }

    public function testStatusOfACertificateTheResponderDoesNotKnow(): void
    {
        $certificate = $this->pki->certificate('signer');
        $this->pki->write('known.index', $this->pki->read('issuing.index'));
        $this->pki->write('issuing.index', '');
        try {
            $response = $this->fetchOcsp($certificate);
        } finally {
            $this->pki->write('issuing.index', $this->pki->read('known.index'));
        }

        $status = $this->validator($response)->checkRevocation($certificate);
        self::assertSame(LtvValidator::CERT_UNKNOWN, $status['status']);
        self::assertStringContainsString('does not know', $status['message']);
    }

    /**
     * @dataProvider provideBadResponses
     *
     * @param \Closure(self): string $create
     */
    public function testBadResponseLeavesTheStatusUnknown(\Closure $create): void
    {
        $status = $this->validator($create($this))->checkRevocation($this->pki->certificate('signer'));

        self::assertSame(LtvValidator::CERT_UNKNOWN, $status['status']);
    }

    /**
     * @return array<string, array{\Closure(self): string}>
     */
    public static function provideBadResponses(): array
    {
        return [
            'unauthorized' => [static fn(): string => "\x30\x03\x0A\x01\x06"],
            'garbage' => [static fn(): string => "\x30\x03\x0A\x01\x06garbage"],
            'empty' => [static fn(): string => ''],
            'successful without content' => [static fn(): string => "\x30\x03\x0A\x01\x00"],
            'responder without permission' => [
                static fn(self $test): string => $test->fetchOcsp($test->pki->certificate('signer'), 'fake-ocsp'),
            ],
            'changed answer' => [static function (self $test): string {
                $response = $test->fetchOcsp($test->pki->certificate('signer'));
                // Changes the last digit of a date inside the signed part.
                $position = (int) strpos($response, "\x18\x0F" . gmdate('Y'));
                $response[$position + 15] = $response[$position + 15] === '1' ? '2' : '1';

                return $response;
            }],
            'answer about another certificate' => [
                static fn(self $test): string => $test->fetchOcsp($test->pki->certificate('ocsp')),
            ],
        ];
    }

    public function testResponseWithAnotherNonceIsRefused(): void
    {
        $certificate = $this->pki->certificate('signer');
        $replayed = $this->fetchOcsp($certificate);
        $validator = $this->validator()->setCheckCrl(false)
            ->setHttpClient(new FakeHttpClient([TestPki::OCSP_URL => static fn(): string => $replayed]));

        $result = $validator->fetchValidationData();

        self::assertStringContainsString('nonce', implode(' ', $result['errors']));
        self::assertSame(LtvValidator::CERT_UNKNOWN, $validator->checkRevocation($certificate)['status']);
    }

    public function testResponderCertificateIsCheckedUnlessExempt(): void
    {
        $this->pki->issue('checked-ocsp', 'Checked Responder', 'issuing', 'responder_checked');
        $client = $this->pki->client()
            ->with(TestPki::OCSP_URL, fn(string $body): string => $this->pki->ocsp($body, 'issuing', 'checked-ocsp'));
        $certificate = $this->pki->certificate('signer');

        $validator = $this->validator()->setHttpClient($client);
        $validator->collect([$certificate]);
        self::assertContains(TestPki::CRL_URL, $client->requests);

        $response = $this->fetchOcsp($certificate, 'checked-ocsp');
        $this->pki->revoke('checked-ocsp');
        $status = $this->validator($response)->addCrl($this->pki->crl())->setCheckOcsp(false);
        self::assertStringContainsString('CRL', $status->checkRevocation($certificate)['message']);
    }

    public function testStatusFromList(): void
    {
        $this->pki->issue('listed', 'Listed', 'issuing', 'signer');
        $this->pki->revoke('listed');
        $list = $this->pki->crl();
        $validator = $this->validator()->addCrl($list);

        self::assertSame(
            LtvValidator::CERT_REVOKED,
            $validator->checkRevocation($this->pki->certificate('listed'))['status'],
        );
        self::assertSame(
            LtvValidator::CERT_GOOD,
            $validator->checkRevocation($this->pki->certificate('signer'))['status'],
        );
        // The list of another CA says nothing.
        self::assertSame(
            LtvValidator::CERT_UNKNOWN,
            $validator->checkRevocation($this->pki->certificate('issuing'))['status'],
        );
    }

    public function testListWithWrongSignatureOrDateIsNotUsed(): void
    {
        $certificate = $this->pki->certificate('signer');

        $list = $this->pki->crl();
        $list[strlen($list) - 1] = $list[strlen($list) - 1] ^ "\x01";
        self::assertSame(LtvValidator::CERT_UNKNOWN, $this->validator()->addCrl($list)->checkRevocation($certificate)['status']);

        $expired = $this->pki->crl('issuing', '-crl_lastupdate', '20200101000000Z', '-crl_nextupdate', '20200201000000Z');
        $status = $this->validator()->addCrl($expired)->checkRevocation($certificate);
        self::assertSame(LtvValidator::CERT_UNKNOWN, $status['status']);
        self::assertStringContainsString('out of date', $status['message']);
    }

    public function testRequestHashesIssuerNameAndKeyBits(): void
    {
        $request = '';
        $client = $this->pki->client()->with(TestPki::OCSP_URL, function (string $body) use (&$request): string {
            $request = $body;

            return $this->pki->ocsp($body);
        });
        $this->validator()->setHttpClient($client)->fetchValidationData();

        $this->pki->write('ours.ocsp', $request);
        $text = $this->pki->run('ocsp', '-reqin', 'ours.ocsp', '-req_text');
        $this->pki->run('ocsp', '-issuer', 'issuing.crt', '-cert', 'signer.crt', '-no_nonce', '-reqout', 'theirs.ocsp');
        $expected = $this->pki->run('ocsp', '-reqin', 'theirs.ocsp', '-req_text');

        foreach (['Issuer Name Hash', 'Issuer Key Hash', 'Serial Number'] as $label) {
            self::assertSame(1, preg_match("/$label: (\w+)/", $expected, $match));
            self::assertStringContainsString($match[0] ?? '-', $text);
        }
    }

    public function testRevokedSignerIsNotTrusted(): void
    {
        $this->pki->issue('trusted-then-revoked', 'Mallory', 'issuing', 'signer');
        $pdf = self::signerFor($this->pki, 'trusted-then-revoked')
            ->addCertificateToChain($this->pki->certificate('issuing'))->sign();
        $root = $this->pki->certificate('root');

        $before = Signer::verifyContent($pdf, [$root]);
        self::assertTrue($before['trusted']);
        self::assertSame('unknown', $before['signatures'][0]['trust']['revocation']);

        $this->pki->revoke('trusted-then-revoked');
        $after = Signer::verifyContent($this->addCrl($pdf, $this->pki->crl()), [$root]);
        self::assertTrue($after['valid']);
        self::assertFalse($after['trusted']);
        self::assertSame('revoked', $after['signatures'][0]['trust']['revocation']);
    }

    public function testExpiredCertificateIsNotTrusted(): void
    {
        $this->pki->issue('expired', 'Expired', 'issuing', 'signer', '-startdate', '20200101000000Z', '-enddate', '20210101000000Z');
        $pdf = self::signerFor($this->pki, 'expired')->addCertificateToChain($this->pki->certificate('issuing'))->sign();

        $result = Signer::verifyContent($pdf, [$this->pki->certificate('root')]);

        self::assertTrue($result['valid']);
        self::assertFalse($result['trusted']);
        self::assertStringContainsString('not valid at', $result['signatures'][0]['trust']['errors'][0]);
    }

    public function testOnlyAnIntactTimestampProvesTheTime(): void
    {
        $end = time() + 2;
        $this->pki->issue('short', 'Short', 'issuing', 'signer', '-startdate', '20200101000000Z', '-enddate', gmdate('YmdHis\Z', $end));
        $pdf = self::signerFor($this->pki, 'short')->addCertificateToChain($this->pki->certificate('issuing'))
            ->enableTimestamp(TestPki::TSA_URL)->setHttpClient($this->pki->client())->sign();
        $signature = SignedData::fromNode(Asn1Node::parsePrefix(self::extract($pdf)['signature']))->signer;
        $token = bin2hex((string) $signature->getTimestampToken());
        $position = stripos($pdf, $token);
        self::assertIsInt($position);
        $last = $position + strlen($token) - 1;
        $damaged = $pdf;
        $damaged[$last] = $pdf[$last] === '0' ? '1' : '0';
        while (time() <= $end) {
            usleep(100000);
        }
        $root = $this->pki->certificate('root');

        self::assertTrue(Signer::verifyContent($pdf, [$root])['trusted']);

        $result = Signer::verifyContent($damaged, [$root]);
        $timestamp = $result['signatures'][0]['timestamp'];
        self::assertTrue($result['signatures'][0]['intact']);
        self::assertNotNull($timestamp);
        self::assertFalse($timestamp['valid']);
        self::assertNull($timestamp['time']);
        self::assertNotSame([], $timestamp['errors']);
        self::assertFalse($result['trusted']);
    }

    public function testEndCertificateCannotIssueOthers(): void
    {
        $this->pki->run(
            'req',
            '-new',
            '-x509',
            '-key',
            'tls.key',
            '-subj',
            '/CN=Victim',
            '-CA',
            'signer.crt',
            '-CAkey',
            'signer.key',
            '-days',
            '30',
            '-config',
            'openssl.cnf',
            '-out',
            'victim.crt',
        );
        $pdf = (new Signer())->loadContent(self::onePage())
            ->setCertificateFromPem($this->pki->certificate('victim')->getPem(), $this->pki->key('tls'))
            ->addCertificateToChain($this->pki->certificate('signer'))
            ->addCertificateToChain($this->pki->certificate('issuing'))->sign();

        $result = Signer::verifyContent($pdf, [$this->pki->certificate('root')]);

        self::assertFalse($result['trusted']);
        self::assertStringContainsString('may not issue certificates', $result['signatures'][0]['trust']['errors'][0]);
    }

    public function testCertificateForEncryptionCannotSign(): void
    {
        $this->pki->issue('encipherment', 'Encryption Only', 'issuing', 'encipherment');

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('not meant for signatures');
        self::signerFor($this->pki, 'encipherment')->sign();
    }

    public function testExtendedKeyUsageHasToSuitDocuments(): void
    {
        $this->pki->issue('web', 'www.example.com', 'root', 'tls_server');
        $this->pki->issue('documents', 'Document Signer', 'root', 'document_signer');
        $root = [$this->pki->certificate('root')];
        $serverAuth = '1.3.6.1.5.5.7.3.1';

        $signed = self::signerFor($this->pki, 'documents')->sign();
        self::assertTrue(Signer::verifyContent($signed, $root)['trusted']);

        // A certificate for a web server is fine if the caller says so, and only then.
        $signed = self::signerFor($this->pki, 'web')->setDocumentSigningPurposes([$serverAuth])->sign();
        $result = Signer::verifyContent($signed, $root);
        self::assertTrue($result['valid']);
        self::assertFalse($result['trusted']);
        self::assertSame('untrusted', $result['signatures'][0]['trust']['status']);
        self::assertStringContainsString('not meant for signatures', implode(' ', $result['signatures'][0]['trust']['errors']));
        $verifier = (new SignatureVerifier($root))->setDocumentSigningPurposes([$serverAuth]);
        self::assertTrue($verifier->verify($signed)['trusted']);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('not meant for signatures');
        self::signerFor($this->pki, 'web')->sign();
    }

    public function testIssuerIsFoundByNameAndSignature(): void
    {
        self::assertFalse($this->pki->certificate('signer')->isSelfSigned());
        self::assertTrue($this->pki->certificate('root')->isSelfSigned());
        self::assertTrue($this->pki->certificate('signer')->isIssuedBy($this->pki->certificate('issuing')));
        self::assertFalse($this->pki->certificate('signer')->isIssuedBy($this->pki->certificate('root')));

        // The same name with another key.
        $this->pki->issue('impostor', 'Test Issuing CA', 'root', 'issuing_ca');
        self::assertFalse($this->pki->certificate('signer')->isIssuedBy($this->pki->certificate('impostor')));
    }

    private function ltvSigner(?string $pdf = null, string $name = 'signer'): Signer
    {
        return self::signerFor($this->pki, $name, $pdf)
            ->addCertificateToChain($this->pki->certificate('issuing'))
            ->addCertificateToChain($this->pki->certificate('root'))
            ->enableTimestamp(TestPki::TSA_URL)
            ->enableLtv()
            ->setHttpClient($this->pki->client());
    }

    private static function signerFor(TestPki $pki, string $name, ?string $pdf = null): Signer
    {
        return (new Signer())->loadContent($pdf ?? self::onePage())
            ->setCertificateFromPem($pki->certificate($name)->getPem(), $pki->key($name));
    }

    private function validator(string ...$responses): LtvValidator
    {
        $validator = (new LtvValidator())->addCertificate($this->pki->certificate('signer'))
            ->addCertificate($this->pki->certificate('issuing'))->addCertificate($this->pki->certificate('root'));
        foreach ($responses as $response) {
            $validator->addOcspResponse($response);
        }

        return $validator;
    }

    private function fetchOcsp(Certificate $certificate, string $responder = 'ocsp'): string
    {
        $issuer = $this->pki->certificate('issuing');
        $request = OcspResponse::buildRequest($certificate, $issuer, 'nonce');

        return $this->pki->ocsp($request, 'issuing', $responder);
    }

    private function addCrl(string $pdf, string $crl): string
    {
        return ValidationDataWriter::append(
            $pdf,
            ['Certs' => [], 'OCSPs' => [], 'CRLs' => [$crl], 'VRI' => []],
        );
    }
}
