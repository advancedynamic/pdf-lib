<?php

declare(strict_types=1);

namespace PdfLib\Tests\Archive;

use PdfLib\Archive\Attachment;
use PdfLib\Archive\AttachmentRelationship;
use PdfLib\Document\PdfDocument;
use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Editing\EditingTestCase;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Tests\Support\TestOutput;
use PHPUnit\Framework\Attributes\DataProvider;

final class AttachmentTest extends EditingTestCase
{
    use QpdfAssertions;

    public function testAttachmentsAreWritten(): void
    {
        $path = TestOutput::directory('attachment') . '/daftar.csv';
        file_put_contents($path, "a,b\n");
        touch($path, 1700000000);

        $pdf = PdfDocument::create()->addPage()
            ->attachFile(Attachment::fromString('ö.txt', 'umlaut', 'text/plain', description: 'Ж'))
            ->attachFile(Attachment::fromFile($path, 'text/csv', AttachmentRelationship::Data))
            ->attachFile(Attachment::fromString('10', 'ten', 'text/plain'))
            ->attachFile(Attachment::fromString('9', 'nine', 'text/plain'))
            ->render();

        self::assertQpdfAccepts($pdf);
        $parser = PdfParser::parseString($pdf);
        $tree = 'Names/EmbeddedFiles/Names/';
        $names = [];
        for ($i = 0; $i < 8; $i += 2) {
            $names[] = self::catalog($parser, $tree . $i);
        }
        self::assertSame(['10', '9', 'daftar.csv', "\xFE\xFF\x00\xF6\x00.\x00t\x00x\x00t"], $names);

        self::assertSame('daftar.csv', self::catalog($parser, $tree . '5/UF'));
        self::assertSame('Data', self::catalog($parser, $tree . '5/AFRelationship'));
        self::assertSame("\xFE\xFF\x04\x16", self::catalog($parser, $tree . '7/Desc'));
        $file = self::find($parser, $parser->getCatalog(), $tree . '5/EF/F');
        self::assertInstanceOf(PdfStream::class, $file);
        self::assertSame("a,b\n", $parser->decodeStream($file));
        self::assertSame('text/csv', self::look($parser, $file->get('Subtype')));
        self::assertSame(4, self::look($parser, $file->getDictionary(), 'Params/Size'));
        self::assertSame(md5("a,b\n", true), self::look($parser, $file->getDictionary(), 'Params/CheckSum'));
        self::assertSame("D:20231114221320+00'00'", self::look($parser, $file->getDictionary(), 'Params/ModDate'));
        self::assertSame('ö.txt', \PdfLib\Form\TextString::decode(self::text(self::catalog($parser, 'AF/0/F'))));
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);
        return $value;
    }

    public function testAttachmentsOfALoadedFileAreKept(): void
    {
        // The tree has a loop, as a hostile file might.
        $loaded = self::document(['q Q'], [
            5 => '<< /Kids [6 0 R 5 0 R] >>',
            6 => '<< /Names [(b.txt) 7 0 R] /Limits [(b.txt) (b.txt)] >>',
            7 => '<< /Type /Filespec /F (b.txt) /EF << /F 8 0 R >> >>',
            8 => PdfBuilder::stream('old'),
        ], '/Names << /EmbeddedFiles 5 0 R >> /AF [7 0 R]');

        $document = PdfDocument::loadFromString($loaded)
            ->attachFile(Attachment::fromString('a.txt', 'new', 'text/plain'));
        $parser = PdfParser::parseString($document->render());

        self::assertSame('a.txt', self::catalog($parser, 'Names/EmbeddedFiles/Names/0'));
        self::assertSame('b.txt', self::catalog($parser, 'Names/EmbeddedFiles/Names/2'));
        self::assertSame('b.txt', self::catalog($parser, 'AF/0/F'));
        self::assertSame('a.txt', self::catalog($parser, 'AF/1/F'));

        $this->expectException(WriteException::class);
        $this->expectExceptionMessage('two attachments named b.txt');
        $document->attachFile(Attachment::fromString('b.txt', 'other', 'text/plain'))->render();
    }

    public function testAttachmentToAnEncryptedFileIsNotIgnored(): void
    {
        $this->expectException(WriteException::class);
        PdfDocument::loadFromString(self::encryptedDocument())
            ->attachFile(Attachment::fromString('a', 'b', 'text/plain'))
            ->render();
    }

    /**
     * @return list<array{string, string}>
     */
    public static function provideInvalidArguments(): array
    {
        return [
            ['', 'text/plain'], ['../a', 'text/plain'], ['a\\b', 'text/plain'], ["a\nb", 'text/plain'],
            ['..', 'text/plain'], ["\xFF", 'text/plain'], ['a', 'text'], ['a', ''], ['a', "text/plain\n"],
        ];
    }

    #[DataProvider('provideInvalidArguments')]
    public function testInvalidArgumentsAreRefused(string $name, string $mimeType): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Attachment::fromString($name, '', $mimeType);
    }

    public function testNamesMustBeUnique(): void
    {
        $document = PdfDocument::create()->attachFile(Attachment::fromString('a', '', 'text/plain'));

        $this->expectException(\InvalidArgumentException::class);
        $document->attachFile(Attachment::fromString('a', '', 'text/plain'));
    }

    public function testOnlyLocalFilesAreRead(): void
    {
        $this->expectException(\RuntimeException::class);
        Attachment::fromFile('data://text/plain,abc', 'text/plain');
    }
}
