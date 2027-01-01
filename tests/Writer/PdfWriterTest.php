<?php

declare(strict_types=1);

namespace PdfLib\Tests\Writer;

use PHPUnit\Framework\TestCase;
use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Encryption\Aes128Handler;
use PdfLib\Security\Encryption\EncryptionHandler;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Writer\PdfWriter;
use PdfLib\Writer\XrefWriter;

final class PdfWriterTest extends TestCase
{
    use QpdfAssertions;

    public function testXrefStreamDescribesItself(): void
    {
        $writer = PdfWriter::createMinimalDocument()
            ->setVersion('1.4')
            ->setXrefFormat(XrefWriter::FORMAT_STREAM);
        $pdf = $writer->write();

        $this->assertStringStartsWith('%PDF-1.5', $pdf);

        $parser = PdfParser::parseString($pdf);
        $xrefNumber = $writer->getNextObjectNumber();
        $this->assertSame(strpos($pdf, "$xrefNumber 0 obj"), $parser->getXref()[$xrefNumber]['offset'] ?? null);
        $this->assertSame($xrefNumber + 1, $parser->getTrailer()?->get('Size')?->getValue());
        $this->assertSame(1, $parser->getPageCount());
        self::assertQpdfAccepts($pdf);
    }

    public function testReservedObjectsCanReferToEachOther(): void
    {
        $writer = new PdfWriter();
        $pages = $writer->reserveObject();
        $page = $writer->addObject(new PdfDictionary([
            'Type' => PdfName::create('Page'),
            'Parent' => $pages,
            'MediaBox' => PdfArray::fromValues([0, 0, 100, 100]),
            'Resources' => new PdfDictionary(),
        ]));
        $writer->setObject($pages, new PdfDictionary([
            'Type' => PdfName::create('Pages'),
            'Kids' => new PdfArray([$page]),
            'Count' => PdfNumber::int(1),
        ]));
        $writer->setCatalog(new PdfDictionary(['Pages' => $pages]));
        $pdf = $writer->write();

        $this->assertSame(1, PdfParser::parseString($pdf)->getPageCount());
        self::assertQpdfAccepts($pdf);
    }

    public function testUnfilledReservationIsRefused(): void
    {
        $writer = PdfWriter::createMinimalDocument();
        $writer->reserveObject();

        $this->expectException(WriteException::class);
        $writer->write();
    }

    public function testEncryptionIsAppliedToStringsAndStreams(): void
    {
        $handler = $this->createStub(EncryptionHandler::class);
        $handler->method('encrypt')->willReturnCallback(
            static fn(string $data, string $key, int $number, int $generation): string
                => "[$key $number $generation]" . strrev($data),
        );

        $writer = PdfWriter::createMinimalDocument();
        $writer->addObject(PdfArray::fromValues([PdfString::literal('SECRET-STRING')]));
        $stream = $writer->addObject(PdfStream::fromData('SECRET-STREAM'));
        $encrypt = $writer->setEncrypt(PdfDictionary::fromValues(['O' => 'OWNER-KEY']));
        $pdf = $writer->setEncryption($handler, 'k')->setDocumentId('document-id')->write();

        $this->assertStringNotContainsString('SECRET', $pdf);
        $this->assertStringContainsString("[k {$stream->getObjectNumber()} 0]MAERTS-TERCES", $pdf);
        $this->assertStringContainsString('(OWNER-KEY)', $pdf);
        $this->assertStringContainsString("/Encrypt {$encrypt->getObjectNumber()} 0 R", $pdf);
        $this->assertStringContainsString(strtoupper(bin2hex('document-id')), $pdf);
    }

    public function testSignaturesAreNotEncryptedAndCryptFiltersRefused(): void
    {
        $handler = $this->createStub(EncryptionHandler::class);
        $handler->method('encrypt')->willReturnCallback(static fn(string $data): string => strrev($data));
        $writer = PdfWriter::createMinimalDocument();
        $writer->addObject(new PdfDictionary([
            'Type' => PdfName::create('Sig'),
            'ByteRange' => PdfArray::fromValues([0, 1, 2, 3]),
            'Contents' => PdfString::hex('SIGNATURE'),
            'Reason' => PdfString::literal('REASON'),
        ]));
        $writer->setEncrypt(new PdfDictionary());
        $pdf = $writer->setEncryption($handler, 'k')->write();

        $this->assertStringContainsString(strtoupper(bin2hex('SIGNATURE')), $pdf);
        $this->assertStringContainsString(strtoupper(bin2hex('NOSAER')), $pdf);

        $writer->addObject(PdfStream::fromData('x', new PdfDictionary(['Filter' => PdfName::create('Crypt')])));
        $this->expectException(WriteException::class);
        $this->expectExceptionMessage('Crypt filter');
        $writer->write();
    }

    public function testFileEncryptedWithRealHandlerOpensWithPassword(): void
    {
        $handler = new Aes128Handler();
        $id = random_bytes(16);
        $ownerKey = $handler->computeOwnerKey('owner', 'user');
        $key = $handler->computeEncryptionKey('user', $ownerKey, -4, $id);

        $writer = PdfWriter::createMinimalDocument();
        $writer->setEncrypt(new PdfDictionary([
            'Filter' => PdfName::create('Standard'),
            'V' => PdfNumber::int(4),
            'R' => PdfNumber::int(4),
            'Length' => PdfNumber::int(128),
            'O' => PdfString::hex($ownerKey),
            'U' => PdfString::hex($handler->computeUserKey($key, $id)),
            'P' => PdfNumber::int(-4),
            'CF' => new PdfDictionary(['StdCF' => new PdfDictionary([
                'CFM' => PdfName::create('AESV2'),
                'Length' => PdfNumber::int(16),
            ])]),
            'StmF' => PdfName::create('StdCF'),
            'StrF' => PdfName::create('StdCF'),
        ]));
        $pdf = $writer->setDocumentId($id)->setEncryption($handler, $key)->write();

        $this->assertStringNotContainsString('PdfLib', $pdf);
        self::assertQpdfAccepts($pdf, 'user');
    }

    public function testOffsetBeyondTableLimitIsRefused(): void
    {
        $entries = [1 => ['offset' => 10000000000, 'generation' => 0, 'inUse' => true]];

        $stream = (new XrefWriter())->setFormat(XrefWriter::FORMAT_STREAM)->write($entries, new PdfDictionary(), 0);
        $this->assertStringContainsString('/W [1 5 2]', $stream);

        $this->expectException(WriteException::class);
        (new XrefWriter())->write($entries, new PdfDictionary(), 0);
    }

    public function testEncryptionWithoutDictionaryIsRefused(): void
    {
        $writer = PdfWriter::createMinimalDocument()
            ->setEncryption($this->createStub(EncryptionHandler::class), 'k');

        $this->expectException(WriteException::class);
        $writer->write();
    }
}
