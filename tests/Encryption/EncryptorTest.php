<?php

declare(strict_types=1);

namespace PdfLib\Tests\Encryption;

use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\XrefParser;
use PdfLib\Security\Encryption\Encryptor;
use PdfLib\Security\Encryption\InvalidPasswordException;
use PdfLib\Security\Encryption\Permissions;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EncryptorTest extends TestCase
{
    use QpdfAssertions;

    /**
     * @return array<string, array{int}>
     */
    public static function provideModes(): array
    {
        return [
            'RC4-40' => [Encryptor::RC4_40],
            'RC4-128' => [Encryptor::RC4_128],
            'AES-128' => [Encryptor::AES_128],
            'AES-256' => [Encryptor::AES_256],
        ];
    }

    #[DataProvider('provideModes')]
    public function testEncryptsEveryStringAndStream(int $mode): void
    {
        foreach (['plain' => null, 'aes128-clear-generate' => 'u', 'rc4-40-disable' => 'o', 'r6-generate' => 'u'] as $file => $password) {
            $encryptor = new Encryptor(__DIR__ . "/fixtures/$file.pdf", $password);
            $pdf = $encryptor->setPasswords('user', 'owner')->setEncryptionMode($mode)->encryptToString();

            foreach (['Secret', 'PLAINSECRET', 'because', 'Sig1', 'stream data', 'xmpmeta', '10 10 l'] as $plain) {
                self::assertStringNotContainsString($plain, $pdf);
                self::assertStringNotContainsString(bin2hex($plain), strtolower($pdf));
            }

            foreach (['user' => false, 'owner' => true] as $key => $isOwner) {
                $parser = PdfParser::parseString($pdf, $key);
                self::assertFalse($parser->wasRepaired());
                self::assertSame($isOwner, $parser->isOwnerAuthenticated());
                self::assertSame("Secret (title) \\ \x011\r\n", $parser->getInfo()?->get('Title')?->getValue());
                self::assertSame('0 0 m 10 10 l S', trim($parser->getPageContent(0)));
                self::assertSame(['PLAINSECRET', 'stream data'], $this->readExtra($parser));
                self::assertSame(['Sig1', "\xDE\xAD\xBE\xEF\0"], $this->readSignature($parser));
                // Signature contents are never encrypted, see ISO 32000-2, 7.6.2.
                self::assertMatchesRegularExpression('/\/Contents\s*<DEADBEEF00>/i', $pdf);
                self::assertQpdfAccepts($pdf, $key);
            }

            $this->assertPasswordRefused($pdf, 'bad');
            $this->assertPasswordRefused($pdf, null);
        }
    }

    public function testSparseObjectNumbersDoNotCollide(): void
    {
        $pdf = $this->encrypt(PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 9 9] /Resources << >> /Contents 6 0 R >>',
            4 => '(spare)',
            6 => PdfBuilder::stream('BT ET'),
        ]));
        $parser = PdfParser::parseString($pdf, 'user');

        self::assertSame(1, preg_match_all('/^6 0 obj/m', $pdf));
        self::assertSame('BT ET', $parser->getPageContent(0));
        self::assertSame(XrefParser::ENTRY_FREE, $parser->getXref()[5]['type']);
        self::assertStringNotContainsString('0000000000 00000 n', $pdf);
        self::assertQpdfAccepts($pdf, 'user');
    }

    public function testFreeAndMissingObjectsAreWrittenAsFree(): void
    {
        $source = PdfBuilder::withTable(PdfBuilder::onePage() + [6 => '(gone)', 8 => '(x)']);
        $source = str_replace("6 0 obj\n(gone)\nendobj", '%                    ', $source);
        $pdf = $this->encrypt($source);
        $xref = PdfParser::parseString($pdf, 'user')->getXref();

        foreach ([0, 5, 6, 7] as $number) {
            self::assertSame(XrefParser::ENTRY_FREE, $xref[$number]['type'], "object $number");
        }
        self::assertQpdfAccepts($pdf, 'user');
    }

    public function testVeryLargeObjectNumbersDoNotInflateTheFile(): void
    {
        $objects = PdfBuilder::onePage();
        $pdf = PdfBuilder::withTable($objects);
        $offset = (int) strpos($pdf, 'xref');
        $pdf = substr($pdf, 0, $offset) . "8000000 0 obj\n(far)\nendobj\n" . sprintf(
            "xref\n0 5\n%s8000000 1\n%010d 00000 n \ntrailer\n<< /Size 8000001 /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n",
            substr($pdf, $offset + 9, 100),
            $offset,
            $offset + strlen("8000000 0 obj\n(far)\nendobj\n"),
        );
        $output = $this->encrypt($pdf);

        self::assertLessThan(5000, strlen($output));
        self::assertSame('far', PdfParser::parseString($output, 'user')->getObject(8000000)?->getValue());
    }

    public function testGenerationNumbersAreKept(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[3] = str_replace('4 0 R', '4 3 R', $objects[3]);
        $pdf = $this->encrypt(PdfBuilder::withTable($objects, '', [4 => 3]));

        self::assertSame('0 0 m 10 10 l S', PdfParser::parseString($pdf, 'user')->getPageContent(0));
        self::assertQpdfAccepts($pdf, 'user');
    }

    public function testObjectAndXrefStreamsAreUnpacked(): void
    {
        $objects = PdfBuilder::onePage();
        $compressed = [1 => $objects[1], 2 => $objects[2], 3 => $objects[3], 5 => '<< /Title (T) >>'];
        $pdf = $this->encrypt(PdfBuilder::withStream([4 => $objects[4]], '/Info 5 0 R', $compressed));
        $parser = PdfParser::parseString($pdf, 'user');

        self::assertStringNotContainsString('/ObjStm', $pdf);
        self::assertStringNotContainsString('/XRef', $pdf);
        self::assertSame('T', $parser->getInfo()?->get('Title')?->getValue());
        self::assertSame(1, $parser->getPageCount());
        self::assertQpdfAccepts($pdf, 'user');
    }

    public function testInfoInsideTheTrailerIsEncryptedToo(): void
    {
        $pdf = $this->encrypt(PdfBuilder::withTable(PdfBuilder::onePage(), '/Info << /Title (Confidential) >>'));

        self::assertStringNotContainsString(bin2hex('Confidential'), strtolower($pdf));
        self::assertStringNotContainsString('Confidential', $pdf);
        self::assertSame('Confidential', PdfParser::parseString($pdf, 'user')->getInfo()?->get('Title')?->getValue());
    }

    public function testFirstPartOfTheDocumentIdIsKept(): void
    {
        $pdf = $this->encrypt(PdfBuilder::withTable(PdfBuilder::onePage(), '/ID [<414243> <00>]'));
        $id = PdfParser::parseString($pdf, 'user')->getTrailer()?->get('ID');

        self::assertInstanceOf(PdfArray::class, $id);
        self::assertSame('ABC', $id->get(0)?->getValue());
        self::assertNotSame("\0", $id->get(1)?->getValue());
    }

    public function testOldCryptFilterIsRemoved(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[4] = PdfBuilder::stream(bin2hex('BT ET'), '/Filter [/Crypt /ASCIIHexDecode] /DecodeParms [<< /Name /Identity >> null]');
        $objects[3] = str_replace('/Contents', '/Thumb 5 0 R /Contents', $objects[3]);
        $objects[5] = PdfBuilder::stream('x', '/Filter /Crypt');
        $parser = PdfParser::parseString($this->encrypt(PdfBuilder::withTable($objects)), 'user');

        self::assertSame('BT ET', $parser->getPageContent(0));
        $stream = $parser->getObject(5);
        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertSame([], $stream->getFilters());
        self::assertSame('x', $stream->getData());
    }

    public function testEncryptedInputNeedsItsPassword(): void
    {
        $encrypted = $this->encrypt(PdfBuilder::withTable(PdfBuilder::onePage()));
        foreach ([null, 'wrong'] as $password) {
            try {
                (new Encryptor())->loadContent($encrypted, $password);
                self::fail('No exception');
            } catch (InvalidPasswordException) {
                $this->addToAssertionCount(1);
            }
        }

        $pdf = (new Encryptor())->loadContent($encrypted, 'user')->setUserPassword('new')->encryptToString();
        self::assertSame('0 0 m 10 10 l S', PdfParser::parseString($pdf, 'new')->getPageContent(0));
        $this->assertPasswordRefused($pdf, 'user');
        self::assertQpdfAccepts($pdf, 'new');
    }

    public function testInputWithEmptyPasswordIsNotReplacedSilently(): void
    {
        $file = __DIR__ . '/fixtures/r6-empty-disable.pdf';
        self::assertInstanceOf(Encryptor::class, new Encryptor($file, ''));

        $this->expectException(InvalidPasswordException::class);
        $this->expectExceptionMessage('encrypted already');
        new Encryptor($file);
    }

    public function testPermissionsAreReadableAndStored(): void
    {
        foreach (self::provideModes() as [$mode]) {
            $pdf = (new Encryptor())->loadContent(PdfBuilder::withTable(PdfBuilder::onePage()))
                ->setPasswords('', 'owner')
                ->setEncryptionMode($mode)
                ->setPermissions(Permissions::denyAll()->allowPrinting())
                ->encryptToString();
            $permissions = PdfParser::parseString($pdf)->getPermissions();

            self::assertSame(['print'], $permissions?->toArray());
            self::assertQpdfAccepts($pdf);
        }
    }

    public function testPasswordZeroIsAPassword(): void
    {
        foreach (self::provideModes() as [$mode]) {
            $pdf = (new Encryptor())->loadContent(PdfBuilder::withTable(PdfBuilder::onePage()))
                ->setPasswords('user', '0')->setEncryptionMode($mode)->encryptToString();

            self::assertTrue(PdfParser::parseString($pdf, '0')->isOwnerAuthenticated());
            self::assertFalse(PdfParser::parseString($pdf, 'user')->isOwnerAuthenticated());
        }
    }

    public function testPasswordsWithAccents(): void
    {
        foreach (self::provideModes() as [$mode]) {
            $pdf = (new Encryptor())->loadContent(PdfBuilder::withTable(PdfBuilder::onePage()))
                ->setUserPassword('pässwörd€')->setEncryptionMode($mode)->encryptToString();

            self::assertSame(1, PdfParser::parseString($pdf, 'pässwörd€')->getPageCount());
        }
    }

    public function testPasswordThatTheModeCannotExpressIsRefused(): void
    {
        $encryptor = (new Encryptor())->loadContent(PdfBuilder::withTable(PdfBuilder::onePage()))->setUserPassword('密码');
        $pdf = $encryptor->setEncryptionMode(Encryptor::AES_256)->encryptToString();
        self::assertSame(1, PdfParser::parseString($pdf, '密码')->getPageCount());

        $this->expectException(\InvalidArgumentException::class);
        $encryptor->setEncryptionMode(Encryptor::AES_128)->encryptToString();
    }

    public function testAes256IsDeclaredAsExtension(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R /Extensions << /FOO << /BaseVersion /1.7 /ExtensionLevel 1 >> >> >>';
        $pdf = (new Encryptor())->loadContent(PdfBuilder::withTable($objects))
            ->setUserPassword('user')->setEncryptionMode(Encryptor::AES_256)->encryptToString();
        $extensions = PdfParser::parseString($pdf, 'user')->getCatalog()?->get('Extensions');

        self::assertInstanceOf(PdfDictionary::class, $extensions);
        self::assertSame(['FOO', 'ADBE'], $extensions->getKeys());
    }

    public function testVersionIsRaisedIfNeeded(): void
    {
        $source = str_replace('%PDF-1.7', '%PDF-1.3', PdfBuilder::withTable(PdfBuilder::onePage()));

        self::assertStringStartsWith('%PDF-1.5', $this->encrypt($source));
    }

    public function testDictionaryMatchesTheDocument(): void
    {
        $encryptor = (new Encryptor())->loadContent(PdfBuilder::withTable(PdfBuilder::onePage()))->setPasswords('user', 'owner');
        $values = $encryptor->getEncryptionDictionary();
        $dictionary = PdfParser::parseString($encryptor->encryptToString(), 'user')->getEncryptDict();

        self::assertSame($dictionary?->get('U')?->getValue(), $values['U']);
        self::assertSame($dictionary?->get('O')?->getValue(), $values['O']);
        self::assertSame($dictionary?->get('P')?->getValue(), $values['P']);
    }

    public function testUnreadableObjectIsNotDroppedSilently(): void
    {
        $encryptor = (new Encryptor())->loadContent(PdfBuilder::withTable(PdfBuilder::onePage() + [5 => '<< /Broken'])) ;

        $this->expectException(\PdfLib\Exception\ParseException::class);
        $encryptor->encryptToString();
    }

    public function testDocumentWithoutCatalogIsRefused(): void
    {
        $encryptor = (new Encryptor())->loadContent(PdfBuilder::withTable([1 => '(x)']));

        $this->expectException(WriteException::class);
        $encryptor->encryptToString();
    }

    public function testNothingLoaded(): void
    {
        $this->expectException(\RuntimeException::class);
        (new Encryptor())->encryptToString();
    }

    private function encrypt(string $pdf): string
    {
        return (new Encryptor())->loadContent($pdf)->setPasswords('user', 'owner')->encryptToString();
    }

    private function assertPasswordRefused(string $pdf, ?string $password): void
    {
        try {
            PdfParser::parseString($pdf, $password);
            self::fail('Opened with the wrong password');
        } catch (InvalidPasswordException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Read the name and the signature contents of the first form field.
     *
     * @return array{mixed, mixed}
     */
    private function readSignature(PdfParser $parser): array
    {
        $resolve = static fn(?PdfObject $object): ?PdfObject => $object instanceof PdfReference
            ? $parser->resolveReference($object)
            : $object;
        $form = $resolve($parser->getCatalog()?->get('AcroForm'));
        $fields = $form instanceof PdfDictionary ? $resolve($form->get('Fields')) : null;
        $field = $fields instanceof PdfArray ? $resolve($fields->get(0)) : null;
        self::assertInstanceOf(PdfDictionary::class, $field);
        $signature = $resolve($field->get('V'));
        self::assertInstanceOf(PdfDictionary::class, $signature);

        return [$resolve($field->get('T'))?->getValue(), $signature->get('Contents')?->getValue()];
    }

    /**
     * Read the stream behind /Extra of the page, which has a string in its dictionary.
     *
     * @return array{mixed, string}
     */
    private function readExtra(PdfParser $parser): array
    {
        $extra = $parser->getPage(0)?->get('Extra');
        $extra = $extra instanceof PdfReference ? $parser->resolveReference($extra) : $extra;
        $reference = $extra instanceof PdfArray ? $extra->get(0) : null;
        $stream = $reference instanceof PdfReference ? $parser->resolveReference($reference) : null;
        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertInstanceOf(PdfString::class, $stream->get('Note'));

        return [$stream->get('Note')->getValue(), $parser->decodeStream($stream)];
    }
}
