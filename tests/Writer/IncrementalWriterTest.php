<?php

declare(strict_types=1);

namespace PdfLib\Tests\Writer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PdfLib\Exception\WriteException;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Writer\IncrementalWriter;
use PdfLib\Writer\PdfPlaceholder;
use PdfLib\Writer\XrefWriter;

final class IncrementalWriterTest extends TestCase
{
    use QpdfAssertions;

    private const TRAILER = '/Info 5 0 R /ID [<AA01> <BB02>] /Custom (kept)';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFiles(): iterable
    {
        $objects = PdfBuilder::onePage() + [5 => '<< /Title (Old) >>'];
        $compressed = [5 => $objects[5], 3 => $objects[3]];

        yield 'table' => [PdfBuilder::withTable($objects, self::TRAILER), XrefWriter::FORMAT_TABLE];
        yield 'stream' => [PdfBuilder::withStream($objects, self::TRAILER), XrefWriter::FORMAT_STREAM];
        yield 'object stream' => [
            PdfBuilder::withStream(array_diff_key($objects, $compressed), self::TRAILER, $compressed),
            XrefWriter::FORMAT_STREAM,
        ];
        yield 'no final newline' => [
            rtrim(PdfBuilder::withTable($objects, self::TRAILER)),
            XrefWriter::FORMAT_TABLE,
        ];
    }

    #[DataProvider('provideFiles')]
    public function testAppendsNewAndUpdatedObjects(string $original, string $format): void
    {
        $update = IncrementalWriter::fromString($original);
        $this->assertSame($format, $update->getXrefFormat());
        $this->assertSame($original, $update->write());

        $infoRef = PdfReference::create(5);
        $info = clone $update->getDictionary($infoRef);
        $info->set('Title', PdfString::literal('New (title)'));
        $update->updateObject($infoRef, $info);

        $pageRef = PdfReference::create(3);
        $extra = $update->addObject(PdfStream::fromData('1 0 0 RG'));
        $page = clone $update->getDictionary($pageRef);
        $page->set('Contents', new PdfArray([PdfReference::create(4), $extra]));
        $update->updateObject($pageRef, $page);

        $output = $update->write();

        $this->assertSame($original, substr($output, 0, strlen($original)));
        $this->assertSame($output, $update->write());
        self::assertQpdfAccepts($output);

        $parser = PdfParser::parseString($output);
        $this->assertSame('New (title)', $parser->getInfo()?->get('Title')?->getValue());
        $this->assertStringContainsString('1 0 0 RG', $parser->getPageContent(0));

        $before = PdfParser::parseString($original)->getTrailer();
        $after = $parser->getTrailer();
        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertSame($format === XrefWriter::FORMAT_STREAM, $after->getType() === 'XRef');
        foreach (['Root', 'Info', 'ID', 'Custom'] as $key) {
            $this->assertEquals($before->get($key), $after->get($key), $key);
        }

        $this->assertSame(1, preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $original, $match));
        $this->assertSame((int) ($match[1] ?? -1), $after->get('Prev')?->getValue());
        $this->assertSame($parser->getNextObjectId(), $after->get('Size')?->getValue());
        $this->assertSame(
            "{$extra->getObjectNumber()} 0 obj",
            substr($output, $update->getObjectOffset($extra), 7),
        );
    }

    #[DataProvider('provideFiles')]
    public function testUpdatesCanBeStacked(string $original): void
    {
        $content = $original;
        for ($i = 1; $i <= 3; $i++) {
            $update = IncrementalWriter::fromString($content);
            $info = clone $update->getDictionary(PdfReference::create(5));
            $info->set('Title', PdfString::literal("Revision $i"));
            $next = $update->updateObject(PdfReference::create(5), $info)->write();

            $this->assertSame($content, substr($next, 0, strlen($content)));
            $content = $next;
        }

        $this->assertSame('Revision 3', PdfParser::parseString($content)->getInfo()?->get('Title')?->getValue());
        self::assertQpdfAccepts($content);
    }

    #[DataProvider('provideFiles')]
    public function testSignerCanFillPlaceholders(string $original): void
    {
        $update = IncrementalWriter::fromString($original);
        $contents = PdfPlaceholder::hexString(32);
        $byteRange = PdfPlaceholder::integerArray();
        $signature = $update->addObject(new PdfDictionary([
            'Decoy' => PdfString::literal($contents->getValue() . $byteRange->getValue()),
            'ByteRange' => $byteRange,
            'Contents' => $contents,
        ]));
        $output = $update->write();

        $start = $update->getPlaceholderOffset($contents);
        $end = $start + $contents->getLength();
        $this->assertSame('/Contents <00', substr($output, $start - 10, 13));
        $this->assertSame('0>', substr($output, $end - 2, 2));

        $length = strlen($output);
        $ranges = [0, $start, $end, $length - $end];
        $update->patch($output, $byteRange, '[' . implode(' ', $ranges) . ']');
        $digest = hash('sha256', substr($output, 0, $start) . substr($output, $end));
        $update->patch($output, $contents, "<$digest>");

        $this->assertSame($length, strlen($output));
        $parsed = PdfParser::parseString($output)->getObject($signature->getObjectNumber());
        $this->assertInstanceOf(PdfDictionary::class, $parsed);
        $this->assertSame(hex2bin($digest), $parsed->get('Contents')?->getValue());
        $this->assertSame($digest, hash('sha256', substr($output, 0, $start) . substr($output, $end)));
        $parsedRange = $parsed->get('ByteRange');
        $this->assertInstanceOf(PdfArray::class, $parsedRange);
        $this->assertSame($ranges, $parsedRange->toArray());
        self::assertQpdfAccepts($output);
    }

    public function testTooLongPlaceholderValueIsRefused(): void
    {
        $update = IncrementalWriter::fromString(PdfBuilder::withTable(PdfBuilder::onePage()));
        $placeholder = PdfPlaceholder::hexString(2);
        $update->addObject(new PdfArray([$placeholder]));
        $output = $update->write();

        $this->expectException(WriteException::class);
        $update->patch($output, $placeholder, '<0000000000>');
    }

    public function testGenerationNumbersAreKept(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R /Extra 5 3 R >>';
        $objects[5] = '(old)';
        $update = IncrementalWriter::fromString(PdfBuilder::withTable($objects, '', [5 => 3]));

        $output = $update->updateObject(PdfReference::create(5, 3), PdfString::literal('new'))->write();

        $this->assertStringContainsString("5 3 obj\n(new)", $output);
        $this->assertSame(3, PdfParser::parseString($output)->getXref()[5]['generation']);
        $this->assertSame('new', PdfParser::parseString($output)->getObject(5, 3)?->getValue());
        self::assertQpdfAccepts($output);

        $this->expectException(WriteException::class);
        $update->updateObject(PdfReference::create(5, 0), PdfString::literal('wrong generation'));
    }

    public function testMissingObjectCannotBeUpdated(): void
    {
        $update = IncrementalWriter::fromString(PdfBuilder::withTable(PdfBuilder::onePage()));

        $this->expectException(WriteException::class);
        $update->updateObject(PdfReference::create(99), PdfString::literal('x'));
    }

    public function testNewObjectsDoNotReuseNumbersBelowSize(): void
    {
        $original = str_replace('/Size 5 ', '/Size 9 ', PdfBuilder::withTable(PdfBuilder::onePage()));
        $update = IncrementalWriter::fromString($original);

        $this->assertSame(9, $update->addObject(PdfString::literal('x'))->getObjectNumber());
    }

    public function testEncryptedFileIsRefused(): void
    {
        $objects = PdfBuilder::onePage() + [5 => '<< /Filter /Standard /V 1 /R 2 /O (o) /U (u) /P -4 >>'];
        $original = PdfBuilder::withTable($objects, '/Encrypt 5 0 R /ID [<00> <00>]');

        $this->expectException(\PdfLib\Exception\PdfException::class);
        IncrementalWriter::fromString($original);
    }

    public function testAbsurdObjectNumbersAreRefused(): void
    {
        $original = str_replace('/Size 5 ', '/Size 99999999999 ', PdfBuilder::withTable(PdfBuilder::onePage()));

        $this->expectException(\PdfLib\Exception\PdfException::class);
        IncrementalWriter::fromString($original);
    }

    public function testUnfilledReservationIsRefused(): void
    {
        $update = IncrementalWriter::fromString(PdfBuilder::withTable(PdfBuilder::onePage()));
        $update->reserveObject();

        $this->expectException(WriteException::class);
        $update->write();
    }
}
