<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Exception\PdfException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\Encryptor;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\SignatureField;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\TestOutput;

final class SignerTest extends SigningTestCase
{
    /**
     * @dataProvider provideKeys
     */
    public function testSignatureIsAcceptedByOpenSsl(?string $curve, ?string $digest, string $expectedDigest): void
    {
        [$certificate, $key] = self::identity('Key', $curve);
        $signer = (new Signer())->loadContent(self::onePage())->setCertificateFromPem($certificate, $key);
        if ($digest !== null) {
            $signer->setDigestAlgorithm($digest);
        }
        $pdf = $signer->sign();

        self::assertOpenSslAccepts($pdf, $certificate);
        self::assertQpdfAccepts($pdf);
        self::assertSame(Signer::LEVEL_B, $signer->getSignatureLevel());
        self::assertTrue(Signer::verifyContent($pdf)['valid']);
        self::assertStringContainsString(
            (string) hex2bin(['sha256' => '0609608648016503040201', 'sha384' => '0609608648016503040202', 'sha512' => '0609608648016503040203'][$expectedDigest]),
            self::extract($pdf)['signature'],
        );
    }

    /**
     * @return array<string, array{string|null, string|null, string}>
     */
    public static function provideKeys(): array
    {
        return [
            'RSA' => [null, null, 'sha256'],
            'RSA with SHA-512' => [null, 'sha512', 'sha512'],
            'P-256' => ['prime256v1', null, 'sha256'],
            'P-384' => ['secp384r1', null, 'sha384'],
            'P-521' => ['secp521r1', null, 'sha512'],
            'P-256 with SHA-384' => ['prime256v1', 'sha384', 'sha384'],
        ];
    }

    public function testSignatureFollowsPades(): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $signature = self::extract($pdf)['signature'];

        self::assertSame('ETSI.CAdES.detached', self::lookup($pdf, 'AcroForm/Fields/0/V/SubFilter')?->getValue());
        // id-aa-signingCertificateV2 is present, signingTime is not.
        self::assertStringContainsString("\x06\x0B\x2A\x86\x48\x86\xF7\x0D\x01\x09\x10\x02\x2F", $signature);
        self::assertStringNotContainsString("\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x09\x05", $signature);

        $time = self::lookup($pdf, 'AcroForm/Fields/0/V/M');
        self::assertInstanceOf(PdfString::class, $time);
        self::assertMatchesRegularExpression("/^D:\d{14}[+-]\d\d'\d\d'$/", $time->getValue());
    }

    public function testByteRangeLeavesOutExactlyTheContents(): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $parts = self::extract($pdf);

        self::assertSame('<', $pdf[$parts['start']]);
        self::assertSame('>', $pdf[$parts['end'] - 1]);
        self::assertSame(strlen($pdf), strlen($parts['data']) + $parts['end'] - $parts['start']);
    }

    public function testObjectNumberThatIsASuffixOfAnotherIsNotConfused(): void
    {
        $objects = [13 => '<< /Secret /WrongObject >>'] + PdfBuilder::onePage();
        // Object 13 comes first in the file, and "3 0 obj" is part of "13 0 obj".
        $pdf = "%PDF-1.7\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 1\n0000000000 65535 f \n";
        foreach ($offsets as $number => $offset) {
            $pdf .= sprintf("%d 1\n%010d 00000 n \n", $number, $offset);
        }
        $pdf .= "trailer\n<< /Size 14 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";

        $page = self::lookup(self::signer($pdf)->sign(), 'Pages/Kids/0');

        self::assertInstanceOf(PdfDictionary::class, $page);
        self::assertSame('Page', $page->getType());
        self::assertTrue($page->has('Contents'));
        self::assertFalse($page->has('Secret'));
    }

    public function testSecondSignatureKeepsFirstWidget(): void
    {
        $first = self::signer(self::onePage(), 'Alice', self::field('First'))->sign();
        $second = self::signer($first, 'Bob', self::field('Second'))->sign();

        self::assertSame(2, self::countItems($second, 'Pages/Kids/0/Annots'));
        self::assertSame(2, self::countItems($second, 'AcroForm/Fields'));
        self::assertSame($first, substr($second, 0, strlen($first)));

        $result = Signer::verifyContent($second);
        self::assertTrue($result['valid']);
        self::assertSame('Bob', $result['signer']);
        self::assertSame([true, true], array_column($result['signatures'], 'intact'));
        self::assertSame(['signatures', 'none'], array_column($result['signatures'], 'laterChanges'));
        self::assertQpdfAccepts($second);
    }

    /**
     * @dataProvider provideAcroForms
     */
    public function testExistingFormIsKept(string $acroForm, string $annotations): void
    {
        $pdf = PdfBuilder::withTable([
            1 => "<< /Type /Catalog /Pages 2 0 R /AcroForm $acroForm /Lang (en) >>",
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Annots $annotations >>",
            5 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /V (x) /Rect [0 0 50 20] >>',
            6 => '<< /Fields [5 0 R] /DA (/Helv 0 Tf 0 g) /NeedAppearances true /SigFlags 0 >>',
            7 => '[5 0 R]',
            8 => '<< /Fields 7 0 R /DA (/Helv 0 Tf 0 g) /NeedAppearances true >>',
        ] + PdfBuilder::onePage());

        $signed = self::signer($pdf)->sign();

        $form = self::lookup($signed, 'AcroForm');
        self::assertInstanceOf(PdfDictionary::class, $form);
        self::assertSame('/Helv 0 Tf 0 g', $form->get('DA')?->getValue());
        self::assertInstanceOf(PdfBoolean::class, $form->get('NeedAppearances'));
        self::assertSame(3, $form->get('SigFlags')?->getValue());
        self::assertSame(2, self::countItems($signed, 'AcroForm/Fields'));
        self::assertSame('name', self::lookup($signed, 'AcroForm/Fields/0/T')?->getValue());
        self::assertSame(2, self::countItems($signed, 'Pages/Kids/0/Annots'));
        self::assertSame('en', self::lookup($signed, 'Lang')?->getValue());
        self::assertLessThanOrEqual(1, substr_count(substr($signed, strlen($pdf)), '/AcroForm'));
        self::assertTrue(Signer::verifyContent($signed)['valid']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideAcroForms(): array
    {
        return [
            'inline' => ['<< /Fields [5 0 R] /DA (/Helv 0 Tf 0 g) /NeedAppearances true >>', '[5 0 R]'],
            'reference' => ['6 0 R', '[5 0 R]'],
            'references to arrays' => ['8 0 R', '7 0 R'],
        ];
    }

    public function testCompressedCatalogCanBeSignedTwice(): void
    {
        $objects = PdfBuilder::onePage();
        $pdf = PdfBuilder::withStream([4 => $objects[4]], '', [1 => $objects[1], 2 => $objects[2], 3 => $objects[3]]);

        $first = self::signer($pdf, 'Alice', self::field('First'))->sign();
        $second = self::signer($first, 'Bob', self::field('Second'))->sign();

        self::assertSame(2, self::countItems($second, 'AcroForm/Fields'));
        self::assertSame(2, self::countItems($second, 'Pages/Kids/0/Annots'));
        self::assertTrue(Signer::verifyContent($second)['valid']);
        self::assertQpdfAccepts($second);
    }

    public function testEncryptedDocumentIsRefused(): void
    {
        $encrypted = (new Encryptor())->loadContent(self::onePage())->setOwnerPassword('pw')->encryptToString();

        self::assertFalse(Signer::verifyContent($encrypted)['valid']);
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('Encrypted documents cannot be signed');
        self::signer($encrypted)->sign();
    }

    public function testDocumentWithUserPasswordIsRefused(): void
    {
        $encrypted = (new Encryptor())->loadContent(self::onePage())->setUserPassword('pw')->encryptToString();

        try {
            self::signer($encrypted)->sign();
            self::fail('The document is encrypted');
        } catch (\RuntimeException|PdfException $e) {
            self::assertStringContainsStringIgnoringCase('encrypted', $e->getMessage());
        }
    }

    public function testSignatureLargerThanReservedSpaceIsRefused(): void
    {
        [$certificate, $key] = self::identity('Key', null);
        $signer = (new Signer())->loadContent(self::onePage())->setCertificateFromPem($certificate, $key)
            ->reserveSignatureSize(1024);

        try {
            $signer->sign();
            self::fail('The signature cannot fit');
        } catch (SignatureException $e) {
            self::assertStringContainsString('reserveSignatureSize', $e->getMessage());
            self::assertNull($signer->getSignatureLevel());
        }

        self::assertTrue(Signer::verifyContent($signer->reserveSignatureSize(4096)->sign())['valid']);
    }

    public function testDefaultNamesAreUnique(): void
    {
        $pdf = self::signer(self::signer(self::onePage())->setReason('One')->sign())->setReason('Two')->sign();

        self::assertSame('Signature', self::lookup($pdf, 'AcroForm/Fields/0/T')?->getValue());
        self::assertSame('Signature2', self::lookup($pdf, 'AcroForm/Fields/1/T')?->getValue());
    }

    public function testChosenNameThatIsTakenIsRefused(): void
    {
        $pdf = self::signer(self::onePage(), 'Alice', self::field('Approval'))->sign();

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('already has a field "Approval"');
        self::signer($pdf, 'Bob', self::field('Approval'))->sign();
    }

    /**
     * @dataProvider provideEmptyFields
     */
    public function testEmptySignatureFieldIsFilled(string $field, string $widget, int $annotation): void
    {
        $pdf = PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [5 0 R] >> >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Annots [' . $annotation . ' 0 R] >>',
            5 => $field,
            6 => $widget,
            7 => '<< /Type /SigFieldLock /Action /Include /Fields [(amount)] >>',
        ] + PdfBuilder::onePage());

        $signed = self::signer($pdf, 'Alice', SignatureField::create('Approval')->setReason('Agreed'))->sign();

        self::assertSame(1, self::countItems($signed, 'AcroForm/Fields'));
        self::assertSame(1, self::countItems($signed, 'Pages/Kids/0/Annots'));
        self::assertSame('Agreed', self::lookup($signed, 'AcroForm/Fields/0/V/Reason')?->getValue());
        self::assertSame(
            'FieldMDP',
            self::lookup($signed, 'AcroForm/Fields/0/V/Reference/0/TransformMethod')?->getValue(),
        );
        self::assertSame(
            'amount',
            self::lookup($signed, 'AcroForm/Fields/0/V/Reference/0/TransformParams/Fields/0')?->getValue(),
        );
        $appearance = self::lookup($signed, 'Pages/Kids/0/Annots/0/AP/N');
        self::assertInstanceOf(PdfStream::class, $appearance);
        self::assertStringContainsString(bin2hex('Reason: Agreed'), $appearance->getData());
        self::assertTrue(Signer::verifyContent($signed)['valid']);
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function provideEmptyFields(): array
    {
        $widget = '/Type /Annot /Subtype /Widget /Rect [10 10 190 90] /F 4';

        return [
            'merged' => ["<< $widget /FT /Sig /T (Approval) /Kids [] /Lock 7 0 R >>", 'null', 5],
            'separate widget' => [
                '<< /FT /Sig /T (Approval) /Kids [6 0 R] /Lock 7 0 R >>',
                "<< $widget /Parent 5 0 R >>",
                6,
            ],
        ];
    }

    public function testKeyOfAnotherCertificateIsRefused(): void
    {
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('does not belong');
        (new Signer())->setCertificateFromPem(self::identity('Alice')[0], self::identity('Bob')[1]);
    }

    public function testEncryptedKeyNeedsItsPassword(): void
    {
        [$certificate, $key] = self::identity();
        $loaded = openssl_pkey_get_private($key);
        self::assertNotFalse($loaded);
        openssl_pkey_export($loaded, $protected, 'secret');
        self::assertIsString($protected);

        $pdf = (new Signer())->loadContent(self::onePage())
            ->setCertificateFromPem($certificate, $protected, 'secret')->sign();
        self::assertTrue(Signer::verifyContent($pdf)['valid']);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('Invalid private key or password');
        (new Signer())->setCertificateFromPem($certificate, $protected, 'wrong');
    }

    public function testKeyIsNotReadFromAPath(): void
    {
        [$certificate, $key] = self::identity();
        $path = TestOutput::directory('keys') . '/key.pem';
        file_put_contents($path, $key);

        $this->expectException(SignatureException::class);
        (new Signer())->setCertificateFromPem($certificate, "file://$path");
    }

    public function testPkcs12WithChain(): void
    {
        [$certificate, $key] = self::identity();
        $extra = self::identity('Extra')[0];
        openssl_pkcs12_export($certificate, $p12, $key, 'secret', ['extracerts' => [$extra]]);
        $path = TestOutput::directory('keys') . '/key.p12';
        file_put_contents($path, $p12);

        $pdf = (new Signer())->loadContent(self::onePage())->loadCertificate($path, 'secret')->sign();

        self::assertTrue(Signer::verifyContent($pdf)['valid']);
        self::assertStringContainsString(self::certificate('Extra')->getDer(), self::extract($pdf)['signature']);
    }

    public function testMissingPageIsReported(): void
    {
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('no page 2');
        self::signer(self::onePage(), 'Alice', self::field('S')->setPage(2))->sign();
    }

    public function testCyclicPageTreeAndFieldTreeEnd(): void
    {
        $pdf = PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [5 0 R] >> >>',
            2 => '<< /Type /Pages /Kids [2 0 R 3 0 R] /Count 1 >>',
            5 => '<< /T (a) /Kids [5 0 R 6 0 R] >>',
            6 => '<< /T (b) /Parent 5 0 R /Kids [5 0 R] >>',
        ] + PdfBuilder::onePage());

        self::assertSame(2, self::countItems(self::signer($pdf)->sign(), 'AcroForm/Fields'));
    }

    public function testSignerCanBeUsedAgain(): void
    {
        $signer = self::signer(self::onePage());

        self::assertTrue(Signer::verifyContent($signer->sign())['valid']);
        self::assertTrue(Signer::verifyContent($signer->sign())['valid']);
        self::assertTrue(Signer::verifyContent($signer->loadContent($signer->sign())->sign())['valid']);
    }

    public function testInvisibleSignatureHasEmptyRectangle(): void
    {
        $pdf = self::signer(self::onePage())->sign();
        $rectangle = self::lookup($pdf, 'AcroForm/Fields/0/Rect');

        self::assertInstanceOf(PdfArray::class, $rectangle);
        self::assertSame('[0 0 0 0]', $rectangle->toPdfString());
        self::assertSame(132, self::lookup($pdf, 'AcroForm/Fields/0/F')?->getValue());
    }

    /**
     * @dataProvider provideCertifications
     */
    public function testCertification(SignatureField $field, int $level): void
    {
        $pdf = self::signer(self::onePage(), 'Alice', $field)->sign();

        $value = self::lookup($pdf, 'AcroForm/Fields/0/V');
        self::assertSame($value?->toPdfString(), self::lookup($pdf, 'Perms/DocMDP')?->toPdfString());
        self::assertSame('DocMDP', self::lookup($pdf, 'Perms/DocMDP/Reference/0/TransformMethod')?->getValue());
        $parameter = self::lookup($pdf, 'Perms/DocMDP/Reference/0/TransformParams/P');
        self::assertInstanceOf(PdfNumber::class, $parameter);
        self::assertSame($level, $parameter->toInt());

        $result = Signer::verifyContent($pdf);
        self::assertTrue($result['valid']);
        self::assertSame($level, $result['signatures'][0]['certificationLevel']);
        self::assertTrue($result['signatures'][0]['changesPermitted']);
        self::assertQpdfAccepts($pdf);
    }

    /**
     * @return array<string, array{SignatureField, int}>
     */
    public static function provideCertifications(): array
    {
        return [
            'no changes' => [SignatureField::create('C')->asCertifyNoChanges(), 1],
            'forms' => [SignatureField::create('C')->asCertifyFormFill(), 2],
            'annotations' => [SignatureField::create('C')->asCertifyAnnotate(), 3],
        ];
    }

    public function testApprovalSignatureDoesNotCertify(): void
    {
        $pdf = self::signer(self::onePage())->sign();

        self::assertNull(self::lookup($pdf, 'Perms'));
        self::assertNull(self::lookup($pdf, 'AcroForm/Fields/0/V/Reference'));
    }

    public function testDocumentCertifiedWithoutChangesCannotBeSigned(): void
    {
        $pdf = self::signer(self::onePage(), 'Alice', self::field('C')->asCertifyNoChanges())->sign();

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('does not allow changes');
        self::signer($pdf, 'Bob')->sign();
    }

    public function testCertificationHasToBeTheFirstSignature(): void
    {
        $pdf = self::signer(self::onePage())->sign();

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('first signature');
        self::signer($pdf, 'Bob', self::field('C')->asCertifyFormFill())->sign();
    }

    public function testFormFillCertificationAllowsAnotherSignature(): void
    {
        $pdf = self::signer(self::onePage(), 'Alice', self::field('C')->asCertifyFormFill())->sign();
        $result = Signer::verifyContent(self::signer($pdf, 'Bob')->sign());

        self::assertTrue($result['valid']);
        self::assertTrue($result['signatures'][0]['changesPermitted']);
    }

    public function testTextsAreEncoded(): void
    {
        $field = SignatureField::create('S')->setReason('Größe (1) \\ ok')->setSignerName("Zoë")->setLocation('東京');
        $pdf = self::signer(self::onePage(), 'Alice', $field)->sign();

        $signature = Signer::verifyContent($pdf)['signatures'][0];
        self::assertSame('Größe (1) \\ ok', $signature['reason']);
        self::assertSame('Zoë', $signature['claimedName']);
        self::assertSame('東京', $signature['location']);
        self::assertSame('Alice', $signature['signer']);
    }

    public function testGenerationNumbersAreKept(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[2] = '<< /Type /Pages /Kids [3 2 R] /Count 1 >>';
        $pdf = PdfBuilder::withTable($objects, '', [3 => 2]);

        $signed = self::signer($pdf)->sign();

        self::assertSame(1, self::countItems($signed, 'Pages/Kids/0/Annots'));
        self::assertSame(2, PdfParser::parseString($signed)->getXref()[3]['generation'] ?? null);
        self::assertInstanceOf(PdfName::class, self::lookup($signed, 'Pages/Kids/0/Type'));
    }
}
