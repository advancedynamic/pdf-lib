<?php

declare(strict_types=1);

namespace PdfLib\Tests\Archive;

use PdfLib\Content\Image\Image;
use PdfLib\Document\PdfDocument;
use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Security\Encryption\Aes128Handler;
use PdfLib\Tests\Editing\EditingTestCase;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Tests\Support\TestOutput;
use PdfLib\Writer\PdfWriter;
use PdfLib\Writer\XrefWriter;

final class StreamingTest extends EditingTestCase
{
    use QpdfAssertions;

    private static function createDocument(): PdfDocument
    {
        $document = PdfDocument::create()->setTitle('Streaming');
        for ($i = 0; $i < 5; $i++) {
            $document->addPage();
            $page = $document->getPage($i);
            self::assertNotNull($page);
            $page->addText("Page $i", 50, 700);
            $page->drawImage(Image::fromRawData(random_bytes(30000), 100, 100), 50, 50);
        }

        return $document;
    }

    private static function withoutId(string $pdf): string
    {
        $result = preg_replace('/\/ID \[<\w{32}> <\w{32}>\]/', '/ID', $pdf, -1, $count);
        self::assertSame(1, $count);

        return (string) $result;
    }

    private static function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content);

        return $content;
    }

    public function testStreamedDocumentEqualsRenderedOne(): void
    {
        $document = self::createDocument();
        $rendered = $document->render();

        $handle = SlowStream::open();
        $size = $document->writeToStream($handle);
        self::assertSame(strlen(SlowStream::$received), $size);
        self::assertSame(self::withoutId($rendered), self::withoutId(SlowStream::$received));
        self::assertQpdfAccepts(SlowStream::$received);

        $path = TestOutput::directory('streaming') . '/new.pdf';
        self::assertSame($document, $document->saveStreaming($path));
        self::assertSame(self::withoutId($rendered), self::withoutId(self::read($path)));
    }

    public function testWriterGivesTheSameBytesInAllFormats(): void
    {
        foreach ([XrefWriter::FORMAT_TABLE, XrefWriter::FORMAT_STREAM] as $format) {
            $writer = PdfWriter::createMinimalDocument()->setXrefFormat($format)->setDocumentId('0123456789abcdef');
            $writer->addObject(PdfStream::fromData(str_repeat("stream\n", 1000)));
            $writer->addObject(PdfStream::fromData(''));

            $writer->writeToStream(SlowStream::open());
            self::assertSame($writer->write(), SlowStream::$received);
            self::assertQpdfAccepts(SlowStream::$received);
        }
    }

    public function testDeferredObjectsAreCreatedOneAtATime(): void
    {
        $writer = PdfWriter::createMinimalDocument()->setDocumentId('x');
        $alive = null;
        $create = static function () use (&$alive): PdfStream {
            self::assertNull($alive?->get(), 'The previous object is still in memory');
            $stream = PdfStream::fromData('deferred');
            $alive = \WeakReference::create($stream);
            return $stream;
        };
        $references = [$writer->deferObject($create), $writer->deferObject($create), $writer->deferObject($create)];

        self::assertSame(3, substr_count($writer->write(), 'deferred'));

        $writer->setObject($references[0], PdfString::literal('replaced'));
        $last = $writer->deferObject(static fn(): PdfStream => PdfStream::fromData('last'));
        self::assertInstanceOf(PdfStream::class, $writer->getObject($last->getObjectNumber()));
        $pdf = $writer->write();
        self::assertSame(2, substr_count($pdf, 'deferred'));
        self::assertStringContainsString('(replaced)', $pdf);
        self::assertQpdfAccepts($pdf);
    }

    public function testDeferredObjectsAreListed(): void
    {
        $writer = PdfWriter::createMinimalDocument();
        $number = $writer->deferObject(static fn(): PdfStream => PdfStream::fromData('x'))->getObjectNumber();
        $writer->addObject(PdfString::literal('after'));

        self::assertSame(range(1, $number + 1), array_keys($writer->getObjects()));
        self::assertInstanceOf(PdfStream::class, $writer->getObjects()[$number]['object']);
    }

    public function testStreamedOutputIsEncrypted(): void
    {
        $writer = PdfWriter::createMinimalDocument();
        $writer->addObject(PdfStream::fromData('secret stream'));
        $writer->addObject(PdfString::literal('secret string'));
        $writer->setEncrypt(new PdfDictionary([
            'Filter' => PdfName::create('Standard'),
            'V' => PdfNumber::int(4),
        ]));
        $writer->setEncryption(new Aes128Handler(), str_repeat('k', 16));

        $writer->writeToStream(SlowStream::open());
        self::assertStringNotContainsString('secret', SlowStream::$received);
    }

    public function testUnchangedEncryptedDocumentIsPassedOn(): void
    {
        $original = self::encryptedDocument();
        $document = PdfDocument::loadFromString($original);

        self::assertSame(strlen($original), $document->writeToStream(SlowStream::open()));
        self::assertSame($original, SlowStream::$received);

        $path = TestOutput::directory('streaming') . '/encrypted.pdf';
        $document->saveStreaming($path);
        self::assertSame($original, self::read($path));
    }

    public function testFailureLeavesAnExistingFileAlone(): void
    {
        $directory = TestOutput::directory('streaming-failure');
        $path = $directory . '/existing.pdf';
        file_put_contents($path, 'old');
        chmod($path, 0640);

        $writer = PdfWriter::createMinimalDocument();
        $writer->addObject(PdfNumber::real(NAN));
        try {
            $writer->streamToFile($path);
            self::fail('Nothing was thrown');
        } catch (WriteException) {
            self::assertSame('old', self::read($path));
            self::assertSame(['existing.pdf'], array_values(array_diff((array) scandir($directory), ['.', '..'])));
        }

        PdfDocument::create()->addPage()->saveStreaming($path);
        self::assertStringStartsWith('%PDF-', self::read($path));
        clearstatcache();
        self::assertSame(0640, fileperms($path) & 0777);
        self::assertSame(['existing.pdf'], array_values(array_diff((array) scandir($directory), ['.', '..'])));
    }

    public function testTargetOfASymbolicLinkIsReplaced(): void
    {
        $directory = TestOutput::directory('streaming-link');
        file_put_contents($directory . '/target.pdf', 'old');
        symlink($directory . '/target.pdf', $directory . '/link.pdf');

        PdfDocument::create()->addPage()->saveStreaming($directory . '/link.pdf');
        self::assertTrue(is_link($directory . '/link.pdf'));
        self::assertStringStartsWith('%PDF-', self::read($directory . '/target.pdf'));
    }

    public function testErrorsOfTheTargetAreReported(): void
    {
        $document = PdfDocument::create()->addPage();
        $closed = fopen('php://memory', 'wb');
        self::assertIsResource($closed);
        fclose($closed);

        foreach ([
            static fn() => $document->writeToStream(SlowStream::open(500)),
            static fn() => $document->saveStreaming('php://memory'),
            static fn() => $document->saveStreaming(TestOutput::directory('streaming')),
            static fn() => $document->saveStreaming(TestOutput::directory('streaming') . '/missing/a.pdf'),
        ] as $save) {
            try {
                $save();
                self::fail('Nothing was thrown');
            } catch (WriteException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $document->writeToStream($closed);
    }

    public function testOutputIsNotHeldInMemory(): void
    {
        if (!function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('Peak memory cannot be measured before PHP 8.2');
        }

        // 20 streams of 1 MB each share one string, so only the output is large.
        $writer = PdfWriter::createMinimalDocument();
        $data = str_repeat('x', 1 << 20);
        for ($i = 0; $i < 20; $i++) {
            $writer->addObject(PdfStream::fromData($data));
        }
        $handle = fopen(TestOutput::directory('streaming') . '/memory.pdf', 'wb');
        self::assertIsResource($handle);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $size = $writer->writeToStream($handle);
        fclose($handle);

        self::assertGreaterThan(20 << 20, $size);
        self::assertLessThan(3 << 20, memory_get_peak_usage() - $before);
    }
}
