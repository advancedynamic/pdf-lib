<?php

declare(strict_types=1);

namespace PdfLib\Tests\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Exception\WriteException;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Writer\IncrementalWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading of files whose cross-reference data is damaged or missing.
 */
final class RepairTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function provideDamagedFiles(): array
    {
        $objects = PdfBuilder::onePage() + [5 => '<< /Title (Kept) >>'];
        $table = PdfBuilder::withTable($objects, '/Info 5 0 R');
        $compressed = [1 => $objects[1], 3 => $objects[3], 5 => $objects[5]];
        $stream = PdfBuilder::withStream(array_diff_key($objects, $compressed), '/Info 5 0 R', $compressed);
        $xref = (int) strpos($table, 'xref');

        return [
            'wrong startxref' => [(string) preg_replace('/startxref\n\d+/', "startxref\n3", $table)],
            'startxref behind the end' => [(string) preg_replace('/startxref\n\d+/', "startxref\n99999", $table)],
            'no startxref' => [substr($table, 0, (int) strpos($table, 'startxref'))],
            'offsets shifted' => [str_replace("%PDF-1.7\n", "%PDF-1.7\n%another line\n", $table)],
            'all offsets zero' => [(string) preg_replace('/\d{10} 00000 n/', '0000000000 00000 n', $table)],
            'first entry missing' => [str_replace("0 6\n0000000000 65535 f \n", "1 5\n", $table) . ''],
            'numbering off by one' => [str_replace("xref\n0 6\n", "xref\n1 6\n", $table)],
            'bad entry' => [(string) preg_replace('/\d{10} 00000 n/', 'xxxxxxxxxx 00000 n', $table, 1)],
            'bad prev' => [str_replace('/Info', '/Prev 3 /Info', $table)],
            'line endings converted' => [str_replace("\n", "\r\n", $table)],
            'junk in front' => ["HTTP/1.1 200 OK\r\n\r\n" . $table],
            'stream without startxref' => [substr($stream, 0, (int) strpos($stream, 'startxref'))],
            'stream with offsets shifted' => [str_replace("%PDF-1.7\n", "%PDF-1.7\n%another line\n", $stream)],
            'no trailer at all' => [substr($table, 0, $xref) . "\n"],
            'root points nowhere' => [str_replace('/Root 1 0 R', '/Root 9 0 R', $table)],
        ];
    }

    #[DataProvider('provideDamagedFiles')]
    public function testReadsDamagedFile(string $pdf): void
    {
        $parser = PdfParser::parseString($pdf);

        self::assertSame(1, $parser->getPageCount());
        self::assertSame('0 0 m 10 10 l S', trim($parser->getPageContent(0)));
        if (str_contains($pdf, '/Info')) {
            self::assertSame('Kept', $parser->getInfo()?->get('Title')?->getValue());
        }
    }

    public function testReportsRepairs(): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage());

        self::assertFalse(PdfParser::parseString($pdf)->wasRepaired());
        self::assertFalse(PdfParser::parseString("junk\n" . $pdf)->wasRepaired(), 'offsets count from the header');
        self::assertTrue(PdfParser::parseString(substr($pdf, 0, -30))->wasRepaired());

        $parser = PdfParser::parseString((string) preg_replace('/(\d{10})( 00000 n \n)(?=trailer)/', '0000000012$2', $pdf));
        self::assertFalse($parser->wasRepaired());
        self::assertSame('0 0 m 10 10 l S', $parser->getPageContent(0));
        self::assertTrue($parser->wasRepaired(), 'one wrong entry was corrected');
    }

    public function testLastVersionOfAnObjectCounts(): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage() + [5 => '(first)']);
        $pdf = substr($pdf, 0, (int) strpos($pdf, 'xref')) . "5 0 obj\n(second)\nendobj\n";

        self::assertSame('second', PdfParser::parseString($pdf)->getObject(5)?->getValue());
    }

    public function testVersionInObjectStreamIsOrderedByPosition(): void
    {
        $head = "%PDF-1.5\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] >>\nendobj\n";
        $plain = "5 0 obj\n(plain)\nendobj\n";
        $stream = "6 0 obj\n" . PdfBuilder::stream('5 0 (compressed)', '/Type /ObjStm /N 1 /First 4') . "\nendobj\n";

        self::assertSame('compressed', PdfParser::parseString($head . $plain . $stream)->getObject(5)?->getValue());
        self::assertSame('plain', PdfParser::parseString($head . $stream . $plain)->getObject(5)?->getValue());
    }

    public function testObjectsInsideStreamDataAreIgnored(): void
    {
        $inner = PdfBuilder::withTable([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [] >>', 4 => PdfBuilder::stream('evil')]);
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage() + [5 => PdfBuilder::stream($inner, '/Type /EmbeddedFile')]);
        $pdf = substr($pdf, 0, (int) strrpos($pdf, 'startxref'));

        $parser = PdfParser::parseString($pdf);

        self::assertSame(1, $parser->getPageCount());
        self::assertSame('0 0 m 10 10 l S', $parser->getPageContent(0));
    }

    public function testDanglingEntryIsNull(): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage() + [5 => '(x)']);
        $pdf = str_replace("5 0 obj\n(x)\nendobj", "% removed         ", $pdf);

        self::assertNull(PdfParser::parseString($pdf)->getObject(5));
    }

    public function testFileWithoutObjectsIsRefused(): void
    {
        $this->expectException(ParseException::class);
        PdfParser::parseString("%PDF-1.7\nnothing here\n");
    }

    public function testNoHeaderIsRefused(): void
    {
        $this->expectException(ParseException::class);
        PdfParser::parseString('hello');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideSlowFragments(): array
    {
        return [
            'unterminated strings' => ["%d 0 obj(Catalog\n"],
            'unterminated catalogs' => ["%d 0 obj<</Type/Catalog/A(()\n"],
            'streams without end' => ["%d 0 obj<<>>stream\n"],
            'trailers' => ['trailer<<'],
            'parentheses' => ["%d 0 obj(()\\)\n"],
            'dictionaries in comments' => ["%%%d 0 obj<<%%stream\n"],
        ];
    }

    public function testKeywordInsideADictionaryIsReadOnce(): void
    {
        $pdf = "%PDF-1.7\n1 0 obj\n<<" . str_repeat("/A 1 %stream\n", 80000) . ">>\nendobj\n";

        $start = hrtime(true);
        try {
            PdfParser::parseString($pdf);
            self::fail('No exception');
        } catch (ParseException) {
            self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
        }
    }

    public function testKeywordInFrontOfTheRealStream(): void
    {
        $data = "0 0 m\n9 0 obj\n(Not an object)\nendobj\n";
        $objects = PdfBuilder::onePage();
        $objects[4] = PdfBuilder::stream($data, "/A (stream\n) % stream\n");
        $pdf = PdfBuilder::withTable($objects);

        $parser = PdfParser::parseString(substr($pdf, 0, (int) strpos($pdf, 'startxref')));

        self::assertTrue($parser->wasRepaired());
        self::assertSame($data, $parser->getPageContent(0));
        self::assertNull($parser->getObject(9), 'Found inside the stream');
    }

    public function testWrongEntriesAreFound(): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage());
        self::assertNull(PdfParser::parseString($pdf)->findWrongEntry());
        $stream = PdfBuilder::withStream(PdfBuilder::onePage(), '', [7 => '(a)', 8 => '(b)']);
        self::assertNull(PdfParser::parseString($stream)->findWrongEntry());
        self::assertFalse(PdfParser::parseString($stream)->hasConflictingObjects());

        $shifted = str_replace("4 0 obj\n", " 4 0 obj", $pdf);
        self::assertNull(PdfParser::parseString($shifted)->findWrongEntry(), 'Blanks are allowed');
        self::assertSame(4, PdfParser::parseString(str_replace("4 0 obj\n", "5 0 obj\n", $pdf))->findWrongEntry());
        // Object 7 is in the object stream with the number 9, which says now that it is 6.
        $renumbered = str_replace('7 0 8 4 (a)', '6 0 8 4 (a)', $stream, $count);
        self::assertSame(1, $count);
        self::assertSame(7, PdfParser::parseString($renumbered)->findWrongEntry());
    }

    public function testDamagedFilesAreNotUpdated(): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage());
        $damaged = (string) preg_replace('/startxref\n\d+/', "startxref\n3", $pdf);

        $this->expectException(WriteException::class);
        $this->expectExceptionMessage('damaged cross-reference data');
        IncrementalWriter::fromString($damaged);
    }

    #[DataProvider('provideSlowFragments')]
    public function testScanTimeIsLinear(string $fragment): void
    {
        $pdf = "%PDF-1.7\n";
        for ($i = 1; strlen($pdf) < 1 << 20; $i++) {
            $pdf .= sprintf($fragment, $i);
        }

        $start = hrtime(true);
        try {
            PdfParser::parseString($pdf);
            self::fail('No exception');
        } catch (ParseException) {
            // Quadratic behavior takes minutes here.
            self::assertLessThan(10, (hrtime(true) - $start) / 1e9);
        }
    }
}
