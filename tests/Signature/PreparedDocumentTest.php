<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Extraction\TextExtractor;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Signature\Algorithm\SignatureAlgorithms;
use PdfLib\Security\Signature\Certificate;
use PdfLib\Security\Signature\Cms\SignedDataBuilder;
use PdfLib\Security\Signature\Pdf\ValidationDataWriter;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Writer\IncrementalWriter;

/**
 * Documents that were prepared before signing, so that they can be changed later.
 *
 * The signatures are made here by hand, because Signer refuses such documents.
 */
final class PreparedDocumentTest extends SigningTestCase
{
    private const SIGNATURE_LENGTH = 8192;

    private const GOOD = 'BT /F1 20 Tf 20 200 Td (Pay 10 euro) Tj ET';
    private const EVIL = 'BT /F1 20 Tf 20 200 Td (Pay 9999 euro) Tj ET';

    public function testSoundDocumentWithValidationDataIsValid(): void
    {
        $signed = self::signByHand(self::document());
        self::assertTrue(Signer::verifyContent($signed)['valid'], 'The signature made here is right');

        $result = Signer::verifyContent(self::addValidationData($signed));

        self::assertSame([], $result['errors']);
        self::assertTrue($result['valid']);
        self::assertSame('validation-data', $result['signatures'][0]['laterChanges']);
    }

    /**
     * The entry of the page content leads somewhere else, so readers search for the object.
     *
     * @dataProvider provideWrongEntries
     */
    public function testWrongEntryIsNotAccepted(string $pdf, bool $canBeReplaced): void
    {
        $signed = self::signByHand($pdf);
        $result = Signer::verifyContent($signed);
        self::assertFalse($result['valid']);
        self::assertTrue($result['coversWholeDocument']);
        self::assertStringContainsString('entry of object 4 is wrong', implode(' ', $result['errors']));

        $changed = self::addValidationData($signed . "4 0 obj\n" . PdfBuilder::stream(self::EVIL) . "\nendobj\n");
        if ($canBeReplaced) {
            self::assertStringContainsString('9999', TextExtractor::fromString($changed)->extractText(0));
        }
        $result = Signer::verifyContent($changed);
        self::assertFalse($result['valid']);
        self::assertFalse($result['postQuantumProtected']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideWrongEntries(): iterable
    {
        $pdf = self::document();
        $right = self::entry($pdf, 4);

        yield 'another object' => [str_replace($right, self::entry($pdf, 5), $pdf), true];
        yield 'another generation' => [str_replace($right, str_replace('00000 n', '00001 n', $right), $pdf), false];

        $missing = str_replace("4 0 obj\n", "9 0 obj\n", $pdf);
        yield 'object is missing' => [$missing, true];
    }

    public function testSignerRefusesWrongEntries(): void
    {
        $pdf = self::document();
        $pdf = str_replace(self::entry($pdf, 4), self::entry($pdf, 5), $pdf);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('entry of object 4 is wrong');
        self::signer($pdf)->sign();
    }

    public function testStreamThatContinuesInTheAppendedPart(): void
    {
        // The length is wrong in the signed part, and right as soon as data is appended.
        $build = static fn(int $length): string => self::signByHand(self::document([
            4 => sprintf("<< /Length %08d >>\nstream\n%s\nendstream", $length, self::GOOD),
        ]));
        $signed = $build(0);
        $start = (int) strpos($signed, self::GOOD);
        $end = (int) strpos(self::addValidationData($signed), "\nendstream", strlen($signed));

        $signed = $build($end - $start);
        $changed = self::addValidationData($signed);
        $read = static fn(string $pdf): int => strlen(PdfParser::parseString($pdf)->getPageContent(0));
        self::assertSame(strlen(self::GOOD), $read($signed));
        self::assertGreaterThan(strlen($signed) - $start, $read($changed));

        $result = Signer::verifyContent($changed);
        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
    }

    /**
     * Readers that find the end of the file damaged rebuild the list of objects and
     * take the last one with each number.
     */
    public function testUnlistedObjectsAreNotAccepted(): void
    {
        $signed = self::signByHand(self::document());
        $object = "4 0 obj\n" . PdfBuilder::stream(self::EVIL) . "\nendobj\n";

        self::assertFalse(Signer::verifyContent(self::addValidationData($signed . $object))['valid'], 'plain');

        $inStream = self::addValidationData($signed, "\n$object");
        self::assertFalse(Signer::verifyContent($inStream)['valid'], 'inside a stream');

        $damaged = self::addValidationData($signed) . str_repeat(' ', 2000);
        self::assertFalse(Signer::verifyContent($damaged)['valid'], 'startxref is out of reach');

        $hidden = self::document([6 => '[ null ]'], "4 0 obj\n" . PdfBuilder::stream(self::EVIL) . "\nendobj\n");
        $signed = self::signByHand($hidden);
        self::assertTrue(Signer::verifyContent($signed)['valid']);
        self::assertFalse(Signer::verifyContent(self::addValidationData($signed))['valid'], 'in the signed part');
    }

    /**
     * A reference to nothing in the signed part must not be filled later, not even
     * with an object that is listed as validation data as well.
     */
    public function testDanglingReferenceIsNotFilled(): void
    {
        $pdf = self::document([3 => str_replace('/Contents 4 0 R', '/Contents 20 0 R', self::page())]);
        $signed = self::signByHand($pdf);
        self::assertTrue(Signer::verifyContent($signed)['valid']);

        $writer = IncrementalWriter::fromString($signed);
        $references = [];
        do {
            $references[] = $reference = $writer->addObject(PdfStream::fromData(self::EVIL));
        } while ($reference->getObjectNumber() < 20);
        $catalog = clone $writer->getDictionary($writer->getRootReference());
        $catalog->set('DSS', new PdfDictionary(['Certs' => new PdfArray($references)]));
        $changed = $writer->updateObject($writer->getRootReference(), $catalog)->write();

        self::assertStringContainsString('9999', TextExtractor::fromString($changed)->extractText(0));
        $result = Signer::verifyContent($changed);
        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
    }

    /**
     * The gap may only hold /Contents. Here it holds another string, and the signature
     * itself is added later through a reference.
     */
    public function testGapWithAnotherString(): void
    {
        $signed = self::signByHand(self::document(), '/Contents 99 0 R /Other', $value);
        $xref = strlen($signed) + strlen("99 0 obj\n<$value>\nendobj\n");
        preg_match_all('/startxref\n(\d+)/', $signed, $matches);
        $changed = $signed . "99 0 obj\n<$value>\nendobj\nxref\n99 1\n" . sprintf("%010d 00000 n \n", strlen($signed))
            . "trailer\n<< /Size 100 /Root 1 0 R /Prev {$matches[1][0]} >>\nstartxref\n$xref\n%%EOF\n";
        self::assertInstanceOf(PdfString::class, PdfParser::parseString($changed)->getObject(99));

        $result = Signer::verifyContent($changed);

        self::assertFalse($result['valid']);
        self::assertFalse($result['signatures'][0]['intact']);
        self::assertStringContainsString('leaves out something else', implode(' ', $result['errors']));
    }

    public function testFieldsCannotShareASignature(): void
    {
        $pdf = self::signByHand(self::document([
            7 => '<< /Fields [8 0 R 10 0 R 11 0 R] /SigFlags 3 >>',
            10 => '<< /FT /Sig /T (Copy1) /V 9 0 R >>',
            11 => '<< /FT /Sig /T (Copy2) /V 9 0 R >>',
        ]));

        $result = Signer::verifyContent($pdf);

        self::assertFalse($result['valid']);
        self::assertTrue($result['signatures'][0]['intact']);
        self::assertFalse($result['signatures'][1]['intact']);
        self::assertFalse($result['signatures'][2]['intact']);
        self::assertStringContainsString('belongs to another field', $result['errors'][0]);
    }

    /**
     * Build a one-page document with an unsigned signature field.
     *
     * @param array<int, string> $objects Objects to replace or add
     * @param string $extra Data to put in front of object 5, without cross-reference entries
     */
    private static function document(array $objects = [], string $extra = ''): string
    {
        if ($extra !== '') {
            // Not followed by "endobj" of its own, since the builder adds that.
            $objects[4] = PdfBuilder::stream(self::GOOD) . "\nendobj\n" . substr($extra, 0, -strlen("\nendobj\n"));
        }

        return PdfBuilder::withTable($objects + [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 7 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => self::page(),
            4 => PdfBuilder::stream(self::GOOD),
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            7 => '<< /Fields [8 0 R] /SigFlags 3 >>',
            8 => '<< /FT /Sig /T (Signature) /V 9 0 R >>',
            9 => '<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached /ByteRange [0 '
                . str_repeat(' ', 40) . '] /Contents <' . str_repeat('0', 2 * self::SIGNATURE_LENGTH) . '> >>',
        ]);
    }

    private static function page(): string
    {
        return '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Contents 4 0 R '
            . '/Resources << /Font << /F1 5 0 R >> >> >>';
    }

    /**
     * Sign a document made by document() without any check.
     *
     * @param string $key Name of the entry for the signature, with everything in front of it
     * @param string|null $value Receives the signature in hexadecimal form
     */
    private static function signByHand(string $pdf, string $key = '/Contents', ?string &$value = null): string
    {
        if ($key !== '/Contents') {
            // Keep the length of the object.
            $filter = str_pad($key, strlen(' /Filter /Adobe.PPKLite /Contents'));
            $pdf = str_replace([' /Filter /Adobe.PPKLite', '/Contents <'], ['', "$filter<"], $pdf);
        }
        $start = (int) strpos($pdf, '<' . str_repeat('0', 2 * self::SIGNATURE_LENGTH) . '>');
        $end = $start + 2 * self::SIGNATURE_LENGTH + 2;
        $range = sprintf('[0 %d %d %d', $start, $end, strlen($pdf) - $end);
        $pdf = str_replace('[0 ' . str_repeat(' ', 40), str_pad($range, 43), $pdf);

        [$certificatePem, $keyPem] = self::identity();
        $certificate = Certificate::fromPem($certificatePem);
        $algorithm = SignatureAlgorithms::forPublicKey($certificate->getPublicKeyInfo());
        $builder = new SignedDataBuilder(
            $certificate,
            [],
            $algorithm,
            $algorithm->loadPrivateKey($keyPem, '', $certificate->getPublicKeyInfo()),
            'sha256',
            null,
        );
        $signature = $builder->build(hash('sha256', substr($pdf, 0, $start) . substr($pdf, $end), true));
        $value = str_pad(bin2hex($signature), 2 * self::SIGNATURE_LENGTH, '0');

        return substr_replace($pdf, "<$value>", $start, $end - $start);
    }

    /**
     * Append an ordinary update with a certificate.
     */
    private static function addValidationData(string $pdf, string $crl = ''): string
    {
        return ValidationDataWriter::append($pdf, [
            'Certs' => [self::certificate('Bob')->getDer()],
            'OCSPs' => [],
            'CRLs' => $crl === '' ? [] : [$crl],
            'VRI' => [],
        ]);
    }

    /**
     * Get a line of the cross-reference table.
     */
    private static function entry(string $pdf, int $number): string
    {
        return sprintf('%010d 00000 n', (int) strpos($pdf, "\n$number 0 obj\n") + 1);
    }
}
