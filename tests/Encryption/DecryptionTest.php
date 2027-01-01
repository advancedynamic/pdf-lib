<?php

declare(strict_types=1);

namespace PdfLib\Tests\Encryption;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\InvalidPasswordException;
use PdfLib\Security\Encryption\StandardKeyDerivation;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading of encrypted documents.
 *
 * Except for plain.pdf, which is their source, the files in the fixtures
 * directory were encrypted by qpdf 12.4 with user password "u" and owner
 * password "o". "generate" files have object and cross-reference streams,
 * "clear" files have EncryptMetadata false.
 */
final class DecryptionTest extends TestCase
{
    use QpdfAssertions;

    private const ID = "0123456789abcdef";

    private const PERMISSIONS = -4;

    /**
     * @return array<string, array{string, int}>
     */
    public static function provideModes(): array
    {
        $files = [];
        $modes = [
            'rc4-40' => 2, 'rc4-128' => 3, 'v4-rc4' => 4, 'v4-rc4-clear' => 4,
            'aes128' => 4, 'aes128-clear' => 4, 'r5' => 5, 'r6' => 6, 'r6-clear' => 6,
        ];
        foreach ($modes as $mode => $revision) {
            foreach (['disable', 'generate'] as $objectStreams) {
                $files["$mode, object streams $objectStreams"] = ["$mode-$objectStreams", $revision];
            }
        }

        return $files;
    }

    #[DataProvider('provideModes')]
    public function testOpensWithUserAndOwnerPassword(string $file, int $revision): void
    {
        $pdf = self::fixture($file);

        foreach (['u' => false, 'o' => true] as $password => $isOwner) {
            $parser = PdfParser::parseString($pdf, $password);

            self::assertSame(self::readEverything(self::plain()), self::readEverything($parser));
            self::assertTrue($parser->isEncrypted());
            self::assertTrue($parser->isDecrypted());
            self::assertSame($isOwner, $parser->isOwnerAuthenticated());
            self::assertSame($revision, $parser->getEncryptDict()?->get('R')?->getValue());
            self::assertTrue($parser->getPermissions()?->canPrint());
            self::assertFalse($parser->wasRepaired());
        }
    }

    #[DataProvider('provideModes')]
    public function testRefusesWrongPassword(string $file): void
    {
        foreach (['wrong' => 'neither', '' => 'neither', 'none' => 'needs a password'] as $password => $message) {
            try {
                PdfParser::parseString(self::fixture($file), $password === 'none' ? null : $password);
                self::fail("Opened with password '$password'");
            } catch (InvalidPasswordException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideFilesWithEmptyPassword(): array
    {
        return [
            'RC4' => ['rc4-empty-disable'],
            'RC4, object streams' => ['rc4-empty-generate'],
            'AES-256' => ['r6-empty-disable'],
            'AES-256, object streams' => ['r6-empty-generate'],
        ];
    }

    #[DataProvider('provideFilesWithEmptyPassword')]
    public function testTriesTheEmptyUserPassword(string $file): void
    {
        $parser = PdfParser::parseString(self::fixture($file));

        self::assertSame(self::readEverything(self::plain()), self::readEverything($parser));
        self::assertTrue($parser->isEncrypted());
        self::assertFalse($parser->isOwnerAuthenticated());
        self::assertTrue(PdfParser::parseString(self::fixture($file), 'o')->isOwnerAuthenticated());
    }

    public function testPasswordsWithAccents(): void
    {
        foreach (['unicode-aes128', 'unicode-aes256'] as $file) {
            self::assertSame(1, PdfParser::parseString(self::fixture($file), 'pässwörd€')->getPageCount());
        }
    }

    public function testDocumentWithoutEncryption(): void
    {
        $parser = PdfParser::parseString(self::fixture('plain'), 'ignored');

        self::assertFalse($parser->isEncrypted());
        self::assertFalse($parser->isDecrypted());
        self::assertFalse($parser->isOwnerAuthenticated());
        self::assertNull($parser->getPermissions());
    }

    public function testEncryptedFileWithDamagedXref(): void
    {
        foreach (['aes128-disable', 'r6-generate'] as $file) {
            $pdf = (string) preg_replace('/startxref\s+\d+/', "startxref\n5", self::fixture($file));
            $parser = PdfParser::parseString($pdf, 'u');

            self::assertTrue($parser->wasRepaired());
            self::assertSame(self::readEverything(self::plain()), self::readEverything($parser));
        }
    }

    public function testWrongPasswordIsReportedForDamagedFilesToo(): void
    {
        $pdf = (string) preg_replace('/startxref\s+\d+/', "startxref\n5", self::fixture('aes128-disable'));

        $this->expectException(InvalidPasswordException::class);
        PdfParser::parseString($pdf, 'wrong');
    }

    // ==================== Crypt filters ====================

    public function testStringsAndStreamsCanUseDifferentMethods(): void
    {
        foreach ([['Identity', 'StdCF'], ['StdCF', 'Identity'], ['Rc4', 'StdCF'], ['StdCF', 'None']] as [$streams, $strings]) {
            $pdf = $this->encryptedFile("/StmF /$streams /StrF /$strings", $streams, $strings);
            $parser = PdfParser::parseString($pdf);
            $stream = $parser->getObject(5);

            self::assertInstanceOf(PdfStream::class, $stream);
            self::assertSame('some data', $parser->decodeStream($stream), "$streams, $strings");
            self::assertSame('a note', $stream->get('Note')?->getValue(), "$streams, $strings");
        }
    }

    public function testMissingDefaultFiltersMeanIdentity(): void
    {
        $parser = PdfParser::parseString($this->encryptedFile('', 'Identity', 'Identity'));
        $stream = $parser->getObject(5);

        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertSame('some data', $stream->getData());
        self::assertSame('a note', $stream->get('Note')?->getValue());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideStreamFilters(): array
    {
        return [
            'identity' => ['/Filter /Crypt /DecodeParms << /Name /Identity >>', 'Identity'],
            'default name' => ['/Filter [/Crypt]', 'Identity'],
            'other filter' => ['/Filter [/Crypt] /DecodeParms [<< /Name /Rc4 >>]', 'Rc4'],
            'indirect' => ['/Filter 7 0 R /DecodeParms 8 0 R', 'Rc4'],
            'embedded file' => ['/Type /EmbeddedFile', 'Rc4'],
            'metadata' => ['/Type /Metadata', 'StdCF'],
        ];
    }

    #[DataProvider('provideStreamFilters')]
    public function testStreamsCanOverrideTheDefaultFilter(string $entries, string $filter): void
    {
        $pdf = $this->encryptedFile('/StmF /StdCF /StrF /StdCF /EFF /Rc4', $filter, 'StdCF', $entries);
        $parser = PdfParser::parseString($pdf);
        $stream = $parser->getObject(5);

        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertSame('some data', $parser->decodeStream($stream));
        self::assertSame('a note', $stream->get('Note')?->getValue());
    }

    public function testRc4KeyLengthIsTakenFromTheDictionary(): void
    {
        foreach ([40, 56, 64, 128] as $bits) {
            $owner = StandardKeyDerivation::computeOwnerKey('o', '', 3, intdiv($bits, 8));
            $key = StandardKeyDerivation::computeFileKey('', $owner, self::PERMISSIONS, self::ID, 3, intdiv($bits, 8));
            $pdf = $this->build("/V 2 /R 3 /Length $bits", $key, $owner, 3, 'Rc4', 'Rc4');

            foreach (['', 'o'] as $password) {
                $stream = PdfParser::parseString($pdf, $password)->getObject(5);
                self::assertInstanceOf(PdfStream::class, $stream);
                self::assertSame('some data', $stream->getData(), "$bits bits");
            }
            self::assertQpdfAccepts($pdf);
        }
    }

    public function testDamagedCiphertextIsTolerated(): void
    {
        $objects = [5 => PdfBuilder::stream('short', '/Note (short) /Empty ()')];
        $pdf = $this->encryptedFile('/StmF /StdCF /StrF /StdCF', 'StdCF', 'StdCF', '', $objects);
        $stream = PdfParser::parseString($pdf)->getObject(5);

        self::assertInstanceOf(PdfStream::class, $stream);
        self::assertSame('', $stream->getData());
        self::assertSame('', $stream->get('Empty')?->getValue());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideUnsupportedEncryption(): array
    {
        $strings = sprintf('/O <%s> /U <%s> /P -4', str_repeat('00', 48), str_repeat('00', 48));

        return [
            'public key handler' => ['<< /Filter /Adobe.PubSec /V 4 /R 4 >>', 'Adobe.PubSec'],
            'no handler' => ['<< /V 1 /R 2 >>', 'security handler'],
            'V 3' => ["<< /Filter /Standard /V 3 /R 3 $strings >>", 'V 3'],
            'V and R do not match' => ["<< /Filter /Standard /V 5 /R 4 $strings >>", 'V 5 and R 4'],
            'short O' => ['<< /Filter /Standard /V 1 /R 2 /O (x) /U (x) /P 0 >>', '/O'],
            'key length' => ["<< /Filter /Standard /V 2 /R 3 /Length 1000000 $strings >>", 'key length'],
            'undefined crypt filter' => ["<< /Filter /Standard /V 4 /R 4 /StmF /Foo $strings >>", 'Foo'],
            'method from another version' => [
                "<< /Filter /Standard /V 4 /R 4 /StmF /X /CF << /X << /CFM /AESV3 >> >> $strings >>", 'AESV3',
            ],
            'no dictionary' => ['(x)', 'encryption dictionary'],
        ];
    }

    #[DataProvider('provideUnsupportedEncryption')]
    public function testUnsupportedEncryptionIsRefused(string $dictionary, string $message): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage() + [9 => $dictionary], '/Encrypt 9 0 R');

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);
        PdfParser::parseString($pdf);
    }

    // ==================== Helpers ====================

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . "/fixtures/$name.pdf");
    }

    private static function plain(): PdfParser
    {
        return PdfParser::parseString(self::fixture('plain'));
    }

    /**
     * Read all strings and streams of the test document.
     *
     * @return array<string, mixed>
     */
    private static function readEverything(PdfParser $parser): array
    {
        $follow = static function (?PdfObject $object, string|int ...$path) use ($parser): ?PdfObject {
            foreach ([null, ...$path] as $key) {
                $object = match (true) {
                    $key === null => $object,
                    $object instanceof PdfDictionary => $object->get((string) $key),
                    $object instanceof PdfArray => $object->get((int) $key),
                    default => null,
                };
                $object = $object instanceof PdfReference ? $parser->resolveReference($object) : $object;
            }
            return $object;
        };

        $field = $follow($parser->getCatalog(), 'AcroForm', 'Fields', 0);
        $metadata = $follow($parser->getCatalog(), 'Metadata');
        $extra = $follow($parser->getPage(0), 'Extra', 0);
        self::assertInstanceOf(PdfStream::class, $metadata);
        self::assertInstanceOf(PdfStream::class, $extra);

        $result = [
            'title' => $parser->getInfo()?->get('Title')?->getValue(),
            'author' => $parser->getInfo()?->get('Author')?->getValue(),
            'content' => trim($parser->getPageContent(0)),
            'metadata' => $parser->decodeStream($metadata),
            'field' => $follow($field, 'T')?->getValue(),
            'reason' => $follow($field, 'V', 'Reason')?->getValue(),
            // Never encrypted, see ISO 32000-2, 7.6.2.
            'signature' => $follow($field, 'V', 'Contents')?->getValue(),
            'note' => $extra->get('Note')?->getValue(),
            'data' => $parser->decodeStream($extra),
        ];
        self::assertSame("Secret (title) \\ \x011\r\n", $result['title']);
        self::assertSame("\xDE\xAD\xBE\xEF\0", $result['signature']);
        self::assertSame('PLAINSECRET', $result['note']);

        return $result;
    }

    /**
     * Build a file with V 4 and the crypt filters StdCF, Rc4 and None.
     *
     * @param array<int, string> $objects Objects that are used as they are
     */
    private function encryptedFile(
        string $defaults,
        string $streamFilter,
        string $stringFilter,
        string $streamEntries = '',
        array $objects = [],
    ): string {
        $owner = StandardKeyDerivation::computeOwnerKey('o', '', 4, 16);
        $key = StandardKeyDerivation::computeFileKey('', $owner, self::PERMISSIONS, self::ID, 4, 16);
        $filters = '/CF << /StdCF << /CFM /AESV2 /Length 16 >> /Rc4 << /CFM /V2 /Length 16 >> /None << /CFM /None >> >>';

        return $this->build("/V 4 /R 4 $filters $defaults", $key, $owner, 4, $streamFilter, $stringFilter, $streamEntries, $objects);
    }

    /**
     * @param array<int, string> $objects
     */
    private function build(
        string $encrypt,
        string $key,
        string $owner,
        int $revision,
        string $streamFilter,
        string $stringFilter,
        string $streamEntries = '',
        array $objects = [],
    ): string {
        $user = StandardKeyDerivation::computeUserKey($key, self::ID, $revision);
        $note = bin2hex($this->encrypt('a note', $key, 5, $stringFilter));
        $objects += [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 9 9] /Resources << >> /Extra 5 0 R >>',
            5 => PdfBuilder::stream($this->encrypt('some data', $key, 5, $streamFilter), "$streamEntries /Note <$note>"),
            6 => sprintf(
                '<< /Filter /Standard %s /O <%s> /U <%s> /P %d >>',
                $encrypt,
                bin2hex($owner),
                bin2hex($user),
                self::PERMISSIONS,
            ),
            7 => '[/Crypt]',
            8 => '[<< /Name /Rc4 >>]',
        ];

        $id = bin2hex(self::ID);

        return PdfBuilder::withTable($objects, "/Encrypt 6 0 R /ID [<$id> <$id>]");
    }

    private function encrypt(string $data, string $key, int $number, string $filter): string
    {
        if ($filter === 'Rc4') {
            return StandardKeyDerivation::rc4($data, StandardKeyDerivation::computeObjectKey($key, $number, 0, false));
        }
        if ($filter !== 'StdCF') {
            return $data;
        }

        return self::ID . openssl_encrypt(
            $data,
            'AES-128-CBC',
            StandardKeyDerivation::computeObjectKey($key, $number, 0, true),
            OPENSSL_RAW_DATA,
            self::ID,
        );
    }
}
