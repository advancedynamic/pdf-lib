<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Security\Signature\Cms\SignedData;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\TestOutput;
use PdfLib\Writer\IncrementalWriter;

final class SignatureVerifierTest extends SigningTestCase
{
    public function testGenuineSignature(): void
    {
        $path = TestOutput::directory('verify') . '/signed.pdf';
        file_put_contents($path, self::signer(self::onePage())->setReason('Approval')->sign());

        $result = Signer::verify($path);

        self::assertTrue($result['valid']);
        self::assertTrue($result['coversWholeDocument']);
        self::assertSame('Alice', $result['signer']);
        self::assertSame('Approval', $result['reason']);
        self::assertMatchesRegularExpression('/^\d{14}/', (string) $result['signTime']);
        self::assertSame([], $result['errors']);
        self::assertCount(1, $result['signatures']);
    }

    public function testTrustIsNeverImplied(): void
    {
        $pdf = self::signer(self::onePage())->sign();

        $unchecked = Signer::verifyContent($pdf);
        self::assertTrue($unchecked['valid']);
        self::assertFalse($unchecked['trusted']);
        self::assertSame('not_checked', $unchecked['signatures'][0]['trust']['status']);

        $other = Signer::verifyContent($pdf, [self::certificate('Bob')]);
        self::assertTrue($other['valid']);
        self::assertFalse($other['trusted']);
        self::assertSame('untrusted', $other['signatures'][0]['trust']['status']);

        $trusted = Signer::verifyContent($pdf, [self::certificate('Alice')]);
        self::assertTrue($trusted['trusted']);
    }

    public function testCertificateWithTheSameNameIsNotTrusted(): void
    {
        [$certificate, $key] = self::identity('Alice', 'secp384r1');
        $pdf = (new Signer())->loadContent(self::onePage())->setCertificateFromPem($certificate, $key)->sign();

        $result = Signer::verifyContent($pdf, [self::certificate('Alice')]);

        self::assertSame('Alice', $result['signer']);
        self::assertFalse($result['trusted']);
    }

    public function testTamperedDocument(): void
    {
        $pdf = str_replace('/Name (Alice)', '/Name (Mallo)', self::signer(self::onePage())->sign(), $count);
        self::assertSame(1, $count);

        $result = Signer::verifyContent($pdf);

        self::assertFalse($result['valid']);
        self::assertFalse($result['signatures'][0]['intact']);
        self::assertNull($result['signer']);
        self::assertStringContainsString('digest', $result['errors'][0]);
    }

    public function testTamperedSignatureValue(): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $parts = self::extract($pdf);
        $length = strlen(rtrim($parts['signature'], "\x00"));
        $position = $parts['start'] + 1 + ($length - 3) * 2;
        $pdf[$position] = $pdf[$position] === '0' ? '1' : '0';

        self::assertFalse(Signer::verifyContent($pdf)['valid']);
    }

    /**
     * @dataProvider provideAppendedData
     */
    public function testAppendedDataIsReported(string $appended): void
    {
        $result = Signer::verifyContent(self::signer(self::onePage())->sign() . $appended);

        self::assertFalse($result['valid']);
        self::assertFalse($result['coversWholeDocument']);
        self::assertTrue($result['signatures'][0]['intact']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
        self::assertStringContainsString('changed after this signature', implode(' ', $result['errors']));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideAppendedData(): array
    {
        return ['comment' => ["\n% appended\n"], 'newline' => ["\n"]];
    }

    public function testReplacedPageContentIsReported(): void
    {
        $writer = IncrementalWriter::fromString(self::signer(self::onePage())->sign());
        $writer->updateObject(PdfReference::create(4), PdfStream::fromData('(Changed) Tj'));
        $changed = $writer->write();

        $result = Signer::verifyContent($changed);
        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);

        // Signing the changed file does not make it valid again.
        $result = Signer::verifyContent(self::signer($changed, 'Mallory')->sign());
        self::assertSame('Mallory', $result['signer']);
        self::assertTrue($result['coversWholeDocument']);
        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
    }

    public function testChangeAfterCertificationIsReported(): void
    {
        $writer = IncrementalWriter::fromString(
            self::signer(self::onePage(), 'Alice', self::field('C')->asCertifyNoChanges())->sign(),
        );
        $writer->updateObject(PdfReference::create(4), PdfStream::fromData('0 0 m'));

        $result = Signer::verifyContent($writer->write());

        self::assertFalse($result['valid']);
        self::assertFalse($result['signatures'][0]['changesPermitted']);
    }

    /**
     * A signature object that is not part of the form, over unrelated data.
     */
    public function testForgedObjectOutsideTheFormIsNotASignature(): void
    {
        $pdf = self::onePage() . "9 0 obj\n<< /Type /Sig /Name (The CEO) /ByteRange [0 1 0 1] /Contents <"
            . bin2hex($this->createOpaqueSignature('unrelated')) . "> >>\nendobj\n";

        $result = Signer::verifyContent($pdf);

        self::assertFalse($result['valid']);
        self::assertNull($result['signer']);
        self::assertSame(['No signature found in document'], $result['errors']);
    }

    public function testSignatureWithEmbeddedDataIsNotAccepted(): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $parts = self::extract($pdf);
        $forged = $this->createOpaqueSignature($parts['data']);
        $pdf = $this->replaceSignature($pdf, $forged);

        $result = Signer::verifyContent($pdf);

        self::assertFalse($result['valid']);
        self::assertStringContainsString('embedded data', $result['errors'][0]);
    }

    /**
     * @dataProvider provideByteRanges
     */
    public function testWrongByteRange(string $byteRange): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $parts = self::extract($pdf);
        $byteRange = strtr($byteRange, [
            'START+1' => (string) ($parts['start'] + 1),
            'START-9' => (string) ($parts['start'] - 9),
            'START' => (string) $parts['start'],
            'END-1' => (string) ($parts['end'] - 1),
            'END+9' => (string) ($parts['end'] + 9),
            'END' => (string) $parts['end'],
            'REST+1' => (string) (strlen($pdf) - $parts['end'] + 1),
            'REST' => (string) (strlen($pdf) - $parts['end']),
        ]);

        $result = Signer::verifyContent($this->replaceByteRange($pdf, $byteRange));

        self::assertFalse($result['valid']);
        self::assertFalse($result['signatures'][0]['intact']);
        self::assertStringContainsString('ByteRange', $result['errors'][0]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideByteRanges(): array
    {
        return [
            'nothing signed' => ['[0 1 0 1]'],
            'start left out' => ['[1 START END REST]'],
            'overlap' => ['[0 END START REST]'],
            'gap too large before' => ['[0 START-9 END REST]'],
            'gap too large after' => ['[0 START END+9 9]'],
            'delimiters signed' => ['[0 START+1 END-1 REST]'],
            'beyond the end' => ['[0 START END REST+1]'],
            'three numbers' => ['[0 START END]'],
            'six numbers' => ['[0 START END 5 6 7]'],
            'real number' => ['[0.5 START END REST]'],
            'negative' => ['[0 START END -5]'],
            'huge' => ['[0 START END 9223372036854775807]'],
        ];
    }

    /**
     * A new signature dictionary that reuses the value and range of a genuine one.
     */
    public function testSignatureOfAnotherDictionaryIsNotAccepted(): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $writer = IncrementalWriter::fromString($pdf);
        $genuine = self::lookup($pdf, 'AcroForm/Fields/0/V');
        self::assertInstanceOf(PdfDictionary::class, $genuine);
        $forged = clone $genuine;
        $forged->set('Name', PdfString::literal('The CEO'))->set('Reason', PdfString::literal('I agree'));

        $fieldReference = $this->getFieldReference($pdf);
        $field = clone $writer->getDictionary($fieldReference);
        $field->set('V', $writer->addObject($forged));
        $writer->updateObject($fieldReference, $field);

        $result = Signer::verifyContent($writer->write());

        self::assertFalse($result['valid']);
        self::assertFalse($result['signatures'][0]['intact']);
        self::assertNull($result['signer']);
    }

    public function testDataAfterTheSignatureValueIsNotAccepted(): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $parts = self::extract($pdf);
        $pdf[$parts['end'] - 2] = '1';

        $result = Signer::verifyContent($pdf);

        self::assertFalse($result['valid']);
        self::assertStringContainsString('unexpected data', $result['errors'][0]);
    }

    /**
     * The signed file already refers to an object that only the update defines.
     */
    public function testContentHiddenInValidationDataIsReported(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[3] = str_replace('/Contents 4 0 R', '/Contents [4 0 R 11 0 R]', $objects[3]);
        $signed = self::signer(PdfBuilder::withTable($objects))->sign();

        $writer = IncrementalWriter::fromString($signed);
        do {
            $reference = $writer->addObject(PdfStream::fromData('BT (Pay 1000000) Tj ET'));
        } while ($reference->getObjectNumber() < 11);
        $result = Signer::verifyContent($this->addStore($writer, $reference));

        self::assertSame(11, $reference->getObjectNumber());
        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
    }

    /**
     * @dataProvider provideStoreUpdates
     */
    public function testOnlyAPureStoreUpdateIsHarmless(bool $changePage, bool $addStranger, string $expected): void
    {
        $writer = IncrementalWriter::fromString(self::signer(self::onePage())->sign());
        if ($changePage) {
            $writer->updateObject(PdfReference::create(4), PdfStream::fromData('0 0 m'));
        }
        if ($addStranger) {
            $writer->addObject(PdfStream::fromData('unused'));
        }
        $pdf = $this->addStore($writer, $writer->addObject(PdfStream::fromData('certificate')));

        $result = Signer::verifyContent($pdf);

        self::assertSame($expected, $result['signatures'][0]['laterChanges']);
        self::assertSame($expected === 'validation-data', $result['valid']);
        self::assertFalse($result['coversWholeDocument']);
    }

    /**
     * @return array<string, array{bool, bool, string}>
     */
    public static function provideStoreUpdates(): array
    {
        return [
            'only the store' => [false, false, 'validation-data'],
            'store and page' => [true, false, 'other'],
            'store and another object' => [false, true, 'other'],
        ];
    }

    public function testPageContentInTheStoreIsReported(): void
    {
        $writer = IncrementalWriter::fromString(self::signCertified());
        $writer->updateObject(PdfReference::create(4), PdfStream::fromData('0 0 m'));

        self::assertChangeIsReported($this->addStore($writer, PdfReference::create(4)));
    }

    /**
     * @dataProvider provideCatalogChanges
     */
    public function testOtherCatalogChangesAreReported(string $key, PdfObject $value): void
    {
        $writer = IncrementalWriter::fromString(self::signCertified());
        $catalog = clone $writer->getDictionary($writer->getRootReference());
        $writer->updateObject($writer->getRootReference(), $catalog->set($key, $value));

        self::assertChangeIsReported($this->addStore($writer, $writer->addObject(PdfStream::fromData('x'))));
    }

    /**
     * @return array<string, array{string, PdfObject}>
     */
    public static function provideCatalogChanges(): array
    {
        return [
            'action' => ['OpenAction', (new PdfDictionary())->set('S', PdfName::create('JavaScript'))],
            'pages' => ['Pages', PdfReference::create(3)],
            'form' => ['AcroForm', new PdfDictionary()],
        ];
    }

    private static function signCertified(): string
    {
        return self::signer(self::onePage(), 'Alice', self::field('C')->asCertifyNoChanges())->sign();
    }

    private static function assertChangeIsReported(string $pdf): void
    {
        $result = Signer::verifyContent($pdf);

        self::assertFalse($result['valid']);
        foreach ($result['signatures'] as $signature) {
            self::assertSame('other', $signature['laterChanges']);
            self::assertFalse($signature['changesPermitted']);
        }
    }

    /**
     * @dataProvider provideDamagedValues
     */
    public function testDamagedSignatureValue(string $value): void
    {
        $result = Signer::verifyContent($this->replaceSignature(self::signer(self::onePage())->sign(), $value));

        self::assertFalse($result['valid']);
        self::assertFalse($result['signatures'][0]['intact']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideDamagedValues(): array
    {
        return [
            'empty' => [''],
            'indefinite length' => ["\x30\x80\x06\x01\x00\x00\x00"],
            'length beyond the data' => ["\x30\x84\x7F\xFF\xFF\xFF"],
            'other type' => ["\x04\x02ab"],
            'empty sequence' => ["\x30\x00"],
        ];
    }

    public function testSignatureWithSha1IsNotAccepted(): void
    {
        $openssl = TestPki::findOpenSsl();
        if ($openssl === null) {
            self::markTestSkipped('OpenSSL 3 is not installed');
        }
        $pdf = str_replace(
            '/ETSI.CAdES.detached',
            '/adbe.pkcs7.detached',
            self::signer(self::onePage())->sign(),
        );

        foreach (['sha256' => true, 'sha1' => false] as $digest => $expected) {
            $signature = $this->signWithOpenSsl($openssl, self::extract($pdf)['data'], '-md', $digest);
            $result = Signer::verifyContent($this->replaceSignature($pdf, $signature));
            self::assertSame($expected, $result['valid'], implode("\n", $result['errors']));
        }
    }

    public function testUnreadableFiles(): void
    {
        self::assertSame(['File not found'], Signer::verify('/nonexistent/file.pdf')['errors']);
        self::assertFalse(Signer::verify(sys_get_temp_dir())['valid']);
        self::assertFalse(Signer::verifyContent('')['valid']);
        self::assertFalse(Signer::verifyContent('%PDF-1.7 garbage')['valid']);
        self::assertSame(['No signature found in document'], Signer::verifyContent(self::onePage())['errors']);
    }

    private function createOpaqueSignature(string $data): string
    {
        $directory = TestOutput::directory('verify');
        [$certificate, $key] = self::identity('The CEO');
        file_put_contents("$directory/data", $data);
        $certificate = openssl_x509_read($certificate);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_cms_sign(
            "$directory/data",
            "$directory/opaque.der",
            $certificate,
            $key,
            null,
            OPENSSL_CMS_BINARY,
            OPENSSL_ENCODING_DER,
        ));
        $signature = (string) file_get_contents("$directory/opaque.der");
        self::assertSame($data, SignedData::parse($signature)->content);

        return $signature;
    }

    private function signWithOpenSsl(string $openssl, string $data, string ...$options): string
    {
        $directory = TestOutput::directory('verify');
        [$certificate, $key] = self::identity();
        file_put_contents("$directory/data", $data);
        file_put_contents("$directory/certificate.pem", $certificate);
        file_put_contents("$directory/key.pem", $key);
        exec(implode(' ', array_map(escapeshellarg(...), [
            $openssl, 'cms', '-sign', '-binary', '-in', "$directory/data", '-signer', "$directory/certificate.pem",
            '-inkey', "$directory/key.pem", '-outform', 'DER', '-out', "$directory/signature.der", ...array_values($options),
        ])) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));

        return (string) file_get_contents("$directory/signature.der");
    }

    private function replaceSignature(string $pdf, string $signature): string
    {
        $parts = self::extract($pdf);
        $length = $parts['end'] - $parts['start'] - 2;

        return substr_replace($pdf, str_pad(bin2hex($signature), $length, '0'), $parts['start'] + 1, $length);
    }

    private function replaceByteRange(string $pdf, string $byteRange): string
    {
        self::assertSame(1, preg_match('/\/ByteRange (\[[^\]]*\] *)/', $pdf, $match, PREG_OFFSET_CAPTURE));
        [$current, $offset] = $match[1] ?? ['', 0];
        $length = strlen($current);
        self::assertLessThanOrEqual($length, strlen($byteRange));

        return substr_replace($pdf, str_pad($byteRange, $length), $offset, $length);
    }

    private function getFieldReference(string $pdf): PdfReference
    {
        $fields = self::lookup($pdf, 'AcroForm/Fields')?->getValue();
        self::assertIsArray($fields);
        self::assertInstanceOf(PdfReference::class, $fields[0]);

        return $fields[0];
    }

    private function addStore(IncrementalWriter $writer, PdfReference $stream): string
    {
        $store = new PdfDictionary();
        $store->set('Certs', new PdfArray([$stream]));
        $catalog = clone $writer->getDictionary($writer->getRootReference());
        $writer->updateObject($writer->getRootReference(), $catalog->set('DSS', $store));

        return $writer->write();
    }
}
