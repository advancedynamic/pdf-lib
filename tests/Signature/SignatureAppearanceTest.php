<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Archive\PdfAConformance;
use PdfLib\Document\PdfDocument;
use PdfLib\Font\TrueTypeFont;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Archive\VeraPdfAssertions;
use PdfLib\Tests\Font\FontBuilder;
use PdfLib\Tests\Support\TestOutput;

final class SignatureAppearanceTest extends SigningTestCase
{
    use VeraPdfAssertions;

    public function testShowsSignerReasonLocationAndDate(): void
    {
        $field = self::field('S')->setReason('Größe')->setLocation('Jakarta')->setSignerName('Jürgen Example');
        $pdf = self::signer(self::onePage(), 'Alice', $field)->sign();

        $content = $this->getAppearance($pdf);
        self::assertStringContainsString(bin2hex("Digitally signed by J\xFCrgen Example"), $content);
        self::assertStringContainsString(bin2hex("Reason: Gr\xF6\xDFe"), $content);
        self::assertStringContainsString(bin2hex('Location: Jakarta'), $content);
        self::assertStringContainsString(bin2hex('Date: ' . date('Y')), $content);
        self::assertSame('[0 0 150 60]', $this->getAppearanceStream($pdf)->get('BBox')?->toPdfString());
        self::assertQpdfAccepts($pdf);

        if (exec('command -v pdftotext') !== '') {
            $path = TestOutput::directory('appearance') . '/visible.pdf';
            file_put_contents($path, $pdf);
            self::assertStringContainsString(
                'Jürgen Example',
                (string) shell_exec('pdftotext -enc UTF-8 ' . escapeshellarg($path) . ' -'),
            );
        }
    }

    public function testLongTextIsMadeToFit(): void
    {
        $field = self::field('S')->setReason(str_repeat('A long reason ', 12));
        $content = $this->getAppearance(self::signer(self::onePage(), 'Alice', $field)->sign());

        self::assertSame(1, preg_match('/\/Helv ([\d.]+) Tf ([\d.]+) TL/', $content, $match));
        self::assertLessThan(12, (float) ($match[1] ?? 99));
        self::assertLessThanOrEqual(60, substr_count($content, 'Tj') * (float) ($match[2] ?? 99));
    }

    public function testBackgroundImageWithTransparency(): void
    {
        $image = imagecreatetruecolor(20, 10);
        self::assertNotFalse($image);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 200, 0, 0, 60));
        $path = TestOutput::directory('appearance') . '/stamp.png';
        imagepng($image, $path);

        $pdf = self::signer(self::onePage(), 'Alice', self::field('S')->setBackgroundImage($path))->sign();

        $content = $this->getAppearance($pdf);
        // 20 x 10 scaled into 150 x 60 and centred.
        self::assertStringContainsString('q 120 0 0 60 15 0 cm /Img Do Q', $content);
        self::assertStringContainsString(bin2hex('Digitally signed by Alice'), $content);
        $stream = $this->getAppearanceStream($pdf);
        self::assertStringContainsString('/Img', $stream->getDictionary()->get('Resources')?->toPdfString() ?? '');
        self::assertStringContainsString('/SMask', $pdf);
        self::assertTrue(Signer::verifyContent($pdf)['valid']);
        self::assertQpdfAccepts($pdf);
    }

    public function testMissingImageIsReported(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::signer(self::onePage(), 'Alice', self::field('S')->setBackgroundImage('/nonexistent.png'))->sign();
    }

    public function testCustomAppearance(): void
    {
        $custom = 'BT /Helv 10 Tf 5 5 Td (Approved) Tj ET';
        $pdf = self::signer(self::onePage(), 'Alice', self::field('S')->setCustomAppearance($custom))->sign();

        self::assertSame($custom, $this->getAppearance($pdf));
    }

    public function testTextOutsideTheFontIsReported(): void
    {
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('setCustomAppearance');
        self::signer(self::onePage(), 'Alice', self::field('S')->setSignerName('山田'))->sign();
    }

    public function testEmbeddedFontForPdfA(): void
    {
        // Every character has the same picture.
        $builder = new FontBuilder();
        $font = static fn(): TrueTypeFont => TrueTypeFont::fromString($builder->build());
        $builder->setFullCharacterMap([0x20 => 1] + array_fill(0x21, 94, 2) + [0x416 => 6]);

        $document = PdfDocument::create()->setTitle('T')->addPage()->setPdfA(PdfAConformance::PdfA2b);
        $document->getPage(0)?->setFont($font(), 12)->addText('A', 50, 700);
        $pdf = $document->render();

        $signed = self::signer($pdf, 'Alice', self::field('S')->setSignerName('Ж')->setFont($font()))->sign();
        self::assertTrue(Signer::verifyContent($signed)['valid']);
        self::assertStringContainsString('<', $this->getAppearance($signed));
        self::assertStringContainsString('0006', $this->getAppearance($signed));
        self::assertStringNotContainsString('/Helvetica', $signed);
        self::assertQpdfAccepts($signed);

        $invisible = self::signer($pdf, 'Alice', self::field('S')->invisible())->sign();
        $custom = self::field('S')->setCustomAppearance('0 0 10 10 re f');
        $drawn = self::signer($pdf, 'Alice', $custom)->sign();
        $verdicts = self::validate('2b', ['signed' => $signed, 'invisible' => $invisible, 'drawn' => $drawn]);
        self::assertContains($verdicts, [null, ['signed' => true, 'invisible' => true, 'drawn' => true]]);

        foreach ([self::field('S'), self::field('S')->setCustomAppearance('BT /Helv 9 Tf (x) Tj ET')] as $field) {
            try {
                self::signer($pdf, 'Alice', $field)->sign();
                self::fail('Nothing was thrown');
            } catch (SignatureException $exception) {
                self::assertStringContainsString('SignatureField::setFont()', $exception->getMessage());
            }
        }
    }

    private function getAppearance(string $pdf): string
    {
        return $this->getAppearanceStream($pdf)->getData();
    }

    private function getAppearanceStream(string $pdf): PdfStream
    {
        $stream = self::lookup($pdf, 'AcroForm/Fields/0/AP/N');
        self::assertInstanceOf(PdfStream::class, $stream);

        return $stream;
    }
}
