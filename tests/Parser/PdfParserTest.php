<?php

declare(strict_types=1);

namespace PdfLib\Tests\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Lexer;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\ObjectParser;
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\XrefParser;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Writer\IncrementalWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading of intact files: cross-reference data, object streams and pages.
 */
final class PdfParserTest extends TestCase
{
    // ==================== Object streams ====================

    public function testObjectReplacedLaterIsNotServedFromObjectStream(): void
    {
        $objects = PdfBuilder::onePage();
        $compressed = [3 => $objects[3], 5 => '<< /Title (Old) >>'];
        unset($objects[3]);
        $update = IncrementalWriter::fromString(PdfBuilder::withStream($objects, '/Info 5 0 R', $compressed));
        $update->updateObject(PdfReference::create(5), PdfDictionary::fromValues(['Title' => 'New']));

        $parser = PdfParser::parseString($update->write());
        // Object 3 is in the same object stream as the old version of object 5.
        self::assertNotNull($parser->getPage(0));

        self::assertSame('New', $parser->getInfo()?->get('Title')?->getValue());
        self::assertSame('New', $parser->getObject(5) instanceof PdfDictionary ? $parser->getObject(5)->get('Title')?->getValue() : null);
    }

    public function testObjectNumberMustMatchTheObjectStream(): void
    {
        $pdf = $this->withEntries(
            PdfBuilder::onePage() + [5 => PdfBuilder::stream('7 0 8 4 (a) (b)', '/Type /ObjStm /N 2 /First 8')],
            [7 => pack('CNn', 2, 5, 1), 8 => pack('CNn', 2, 5, 1), 9 => pack('CNn', 2, 5, 0)],
        );
        $parser = PdfParser::parseString($pdf);

        self::assertSame('a', $parser->getObject(7)?->getValue(), 'wrong index, but in the stream');
        self::assertSame('b', $parser->getObject(8)?->getValue());
        self::assertNull($parser->getObject(9), 'not in the stream');
    }

    /**
     * @return array<string, array{array<int, string>, array<int, string>}>
     */
    public static function provideRecursiveObjectStreams(): array
    {
        return [
            'object in itself' => [[], [7 => pack('CNn', 2, 7, 0)]],
            'two streams in each other' => [[], [7 => pack('CNn', 2, 8, 0), 8 => pack('CNn', 2, 7, 0)]],
            'huge number of objects' => [
                [5 => PdfBuilder::stream('', '/Type /ObjStm /N 900000000 /First 0')],
                [7 => pack('CNn', 2, 5, 0)],
            ],
            'no object stream' => [[], [7 => pack('CNn', 2, 4, 0)]],
        ];
    }

    /**
     * @param array<int, string> $objects
     * @param array<int, string> $entries
     */
    #[DataProvider('provideRecursiveObjectStreams')]
    public function testDamagedObjectStreamsDoNotRecurse(array $objects, array $entries): void
    {
        $parser = PdfParser::parseString($this->withEntries(PdfBuilder::onePage() + $objects, $entries));

        self::assertNull($parser->getObject(7));
        self::assertSame(1, $parser->getPageCount());
    }

    public function testObjectStreamsRespectTheSizeLimit(): void
    {
        $data = (string) gzcompress('7 0 (' . str_repeat('a', 5000) . ')');
        $stream = PdfBuilder::stream($data, '/Type /ObjStm /N 1 /First 4 /Filter /FlateDecode');
        $pdf = $this->withEntries(PdfBuilder::onePage() + [5 => $stream], [7 => pack('CNn', 2, 5, 0)]);

        self::assertSame(str_repeat('a', 5000), PdfParser::parseString($pdf)->getObject(7)?->getValue());

        // The object must not look as if it were missing.
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('larger than the limit of 2000 bytes');
        PdfParser::parseString($pdf, null, 2000)->getObject(7);
    }

    // ==================== Cross-reference data ====================

    public function testXrefStreamWithPredictor(): void
    {
        $pdf = "%PDF-1.5\n";
        $rows = [pack('CnC', 0, 0, 0)];
        foreach (PdfBuilder::onePage() as $number => $body) {
            $rows[] = pack('CnC', 1, strlen($pdf), 0);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $rows[] = pack('CnC', 1, $xref, 0);

        $data = '';
        $above = "\0\0\0\0";
        foreach ($rows as $row) {
            $data .= "\2";
            for ($i = 0; $i < 4; $i++) {
                $data .= chr((ord($row[$i]) - ord($above[$i])) & 0xFF);
            }
            $above = $row;
        }
        $stream = PdfBuilder::stream(
            (string) gzcompress($data),
            '/Type /XRef /W [1 2 1] /Size 6 /Root 1 0 R /Filter /FlateDecode /DecodeParms << /Predictor 12 /Columns 4 >>',
        );

        $parser = PdfParser::parseString("{$pdf}5 0 obj\n$stream\nendobj\nstartxref\n$xref\n%%EOF");

        self::assertSame(1, $parser->getPageCount());
        self::assertFalse($parser->wasRepaired());
    }

    public function testHybridFile(): void
    {
        // Objects 5 and 6 are in an object stream, which the table hides.
        $objects = PdfBuilder::onePage();
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R /Extra 5 0 R >>';
        $pdf = "%PDF-1.5\n";
        $offsets = [];
        $objects[7] = PdfBuilder::stream('5 0 6 9 (hidden) (also)', '/Type /ObjStm /N 2 /First 8');
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $streamOffset = strlen($pdf);
        $entries = pack('CNn', 2, 7, 0) . pack('CNn', 2, 7, 1) . pack('CNn', 1, $offsets[7], 0);
        $pdf .= "8 0 obj\n" . PdfBuilder::stream($entries, '/Type /XRef /W [1 4 2] /Index [5 3] /Size 9') . "\nendobj\n";

        $xref = strlen($pdf);
        $pdf .= "xref\n0 7\n0000000005 65535 f \n";
        for ($i = 1; $i <= 4; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "0000000006 00000 f \n0000000000 00000 f \n";
        $pdf .= "trailer\n<< /Size 9 /Root 1 0 R /XRefStm $streamOffset >>\nstartxref\n$xref\n%%EOF\n";

        $parser = PdfParser::parseString($pdf);

        self::assertSame('hidden', $parser->getObject(5)?->getValue());
        self::assertSame('also', $parser->getObject(6)?->getValue());
        self::assertSame(1, $parser->getPageCount());
        self::assertFalse($parser->wasRepaired());
    }

    public function testFreedObjectStaysFree(): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage() + [5 => '(old)']);
        preg_match('/startxref\n(\d+)/', $pdf, $match);
        $previous = (int) ($match[1] ?? 0);
        $xref = strlen($pdf);
        $pdf .= "xref\n5 1\n0000000000 00001 f \ntrailer\n<< /Size 6 /Root 1 0 R /Prev $previous >>\nstartxref\n$xref\n%%EOF\n";

        self::assertNull(PdfParser::parseString($pdf)->getObject(5));
    }

    public function testPrevCycleEnds(): void
    {
        $pdf = PdfBuilder::withTable(PdfBuilder::onePage());
        preg_match('/startxref\n(\d+)/', $pdf, $match);
        $pdf = str_replace('/Root 1 0 R', '/Root 1 0 R /Prev ' . ($match[1] ?? ''), $pdf);

        self::assertSame(1, PdfParser::parseString($pdf)->getPageCount());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideHostileXrefData(): array
    {
        $stream = static fn(string $data, string $entries): string => "%PDF-1.5\n1 0 obj\n"
            . PdfBuilder::stream($data, "/Type /XRef /Root 1 0 R $entries")
            . "\nendobj\nstartxref\n9\n%%EOF";

        return [
            'table without trailer' => ["%PDF-1.4\nxref\n0 0\nstartxref\n9\n%%EOF"],
            'huge table' => ["%PDF-1.4\nxref\n0 900000000\nstartxref\n9\n%%EOF"],
            'negative table' => ["%PDF-1.4\nxref\n-5 5\ntrailer<<>>\nstartxref\n9\n%%EOF"],
            'no offset' => ["%PDF-1.4\nstartxref\n%%EOF"],
            'huge stream' => [$stream('', '/W [0 1 1] /Size 900000000')],
            'huge index' => [$stream('abc', '/W [1 1 1] /Size 1 /Index [0 8000000000]')],
            'odd index' => [$stream('abc', '/W [1 1 1] /Size 1 /Index [0]')],
            'short W' => [$stream('ab', '/W [1 1] /Size 1')],
            'empty W' => [$stream('ab', '/W [0 0 0] /Size 1')],
            'wide W' => [$stream('ab', '/W [1 900000000 1] /Size 1')],
            'negative W' => [$stream('ab', '/W [1 -1 1] /Size 1')],
        ];
    }

    #[DataProvider('provideHostileXrefData')]
    public function testHostileXrefDataIsRefused(string $pdf): void
    {
        $this->expectException(ParseException::class);
        PdfParser::parseString($pdf);
    }

    public function testXrefStreamCannotDeclareMillionsOfObjects(): void
    {
        $data = (string) gzcompress(str_repeat("\1\0\1", 1000000));
        $pdf = "%PDF-1.5\n1 0 obj\n"
            . PdfBuilder::stream($data, '/Type /XRef /Root 1 0 R /W [1 1 1] /Size 1000000 /Filter /FlateDecode')
            . "\nendobj\nstartxref\n9\n%%EOF";

        $this->expectException(ParseException::class);
        PdfParser::parseString($pdf);
    }

    public function testEntryLimitOfOneXrefStream(): void
    {
        // Directly, because PdfParser has another check for all sections together.
        $parse = static function (int $count): int {
            $data = (string) gzcompress(str_repeat("\1\0\1", $count));
            $lexer = new Lexer("1 0 obj\n" . PdfBuilder::stream(
                $data,
                "/Type /XRef /Root 1 0 R /W [1 1 1] /Size $count /Filter /FlateDecode",
            ));
            $parser = new XrefParser($lexer, new ObjectParser($lexer));
            self::assertSame(100000, $parser->getEntryLimit());

            return count($parser->parse()['entries']);
        };
        self::assertSame(100000, $parse(100000));

        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('/: Too many entries$/');
        $parse(100001);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provideXrefStreamReuse(): array
    {
        return ['the same stream' => [false], 'a copy for each section' => [true]];
    }

    #[DataProvider('provideXrefStreamReuse')]
    public function testManySectionsWithLargeXrefStreams(bool $isCopied): void
    {
        $count = 99000;
        $stream = "9 0 obj\n" . PdfBuilder::stream(
            (string) gzcompress(str_repeat("\0\0\0", $count), 9),
            "/Type /XRef /W [1 1 1] /Size $count /Filter /FlateDecode",
        ) . "\nendobj\n";
        $pdf = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            . "2 0 obj\n<< /Type /Pages /Kids [] >>\nendobj\n";
        $offset = strlen($pdf);
        $pdf .= $stream;
        $previous = '';
        for ($i = 0; $i < 500; $i++) {
            if ($isCopied) {
                $offset = strlen($pdf);
                $pdf .= $stream;
            }
            $xref = strlen($pdf);
            $pdf .= "xref\n0 0\ntrailer\n<< /Size 9 /Root 1 0 R /XRefStm $offset $previous >>\n";
            $previous = "/Prev $xref";
        }

        $start = hrtime(true);
        self::assertSame(0, PdfParser::parseString("{$pdf}startxref\n$xref\n%%EOF")->getPageCount());
        // Without a limit for all sections together this takes about 20 seconds.
        self::assertLessThan(5, (hrtime(true) - $start) / 1e9);
    }

    public function testNegativeOffsetDoesNotHang(): void
    {
        $data = str_repeat("\0", 10) . "\1\x80" . str_repeat("\0", 8);
        $pdf = "%PDF-1.5\n5 0 obj\n"
            . PdfBuilder::stream($data, '/Type /XRef /W [1 8 1] /Size 2 /Root 1 0 R')
            . "\nendobj\nstartxref\n9\n%%EOF";

        self::assertNull(PdfParser::parseString($pdf)->getCatalog());
    }

    // ==================== Objects ====================

    public function testIndirectLengthIsUsed(): void
    {
        $data = "a\nendstream\nb\n\n";
        $objects = PdfBuilder::onePage();
        $objects[4] = "<< /Length 5 0 R >>\nstream\n$data\nendstream";
        $objects[5] = (string) strlen($data);

        self::assertSame($data, PdfParser::parseString(PdfBuilder::withTable($objects))->getPageContent(0));
    }

    public function testStreamWhoseLengthIsItself(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[4] = "<< /Length 4 0 R >>\nstream\nabc\nendstream";

        self::assertSame('abc', PdfParser::parseString(PdfBuilder::withTable($objects))->getPageContent(0));
    }

    public function testGenerationNumberHasToMatch(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable(PdfBuilder::onePage() + [5 => '(x)'], '', [5 => 2]));

        self::assertSame('x', $parser->getObject(5)?->getValue());
        self::assertSame('x', $parser->resolveReference(PdfReference::create(5, 2))?->getValue());
        self::assertNull($parser->resolveReference(PdfReference::create(5, 1)));
    }

    public function testReferencesToReferences(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable(PdfBuilder::onePage() + [
            5 => '6 0 R', 6 => '(end)', 7 => '8 0 R', 8 => '7 0 R',
        ]));

        self::assertSame('end', $parser->resolveReference(PdfReference::create(5))?->getValue());
        self::assertNull($parser->resolveReference(PdfReference::create(7)));
    }

    public function testResolveAllStopsAtCycles(): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable(PdfBuilder::onePage()));
        $page = $parser->resolveAll(PdfReference::create(3));

        self::assertInstanceOf(PdfDictionary::class, $page);
        self::assertInstanceOf(PdfStream::class, $page->get('Contents'));
        $parent = $page->get('Parent');
        self::assertInstanceOf(PdfDictionary::class, $parent);
        $kids = $parent->get('Kids');
        self::assertInstanceOf(PdfArray::class, $kids);
        self::assertInstanceOf(PdfReference::class, $kids->get(0), 'the way back stays a reference');
    }

    public function testResolveAllSharesRepeatedObjects(): void
    {
        // Expanding every path would need 2^60 steps.
        $objects = PdfBuilder::onePage();
        for ($i = 10; $i < 70; $i++) {
            $next = $i + 1;
            $objects[$i] = "[$next 0 R $next 0 R]";
        }
        $objects[70] = '(leaf)';
        $object = PdfParser::parseString(PdfBuilder::withTable($objects))->resolveAll(PdfReference::create(10));

        for ($i = 0; $i < 60; $i++) {
            self::assertInstanceOf(PdfArray::class, $object);
            $object = $object->get($i % 2);
        }
        self::assertInstanceOf(PdfString::class, $object);
    }

    // ==================== Pages ====================

    public function testPagesHaveInheritedAttributes(): void
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 6 0 R] /Count 2 /MediaBox [0 0 842 1191] /Rotate 90 /Resources 5 0 R >>',
            3 => '<< /Type /Pages /Parent 2 0 R /Kids [4 0 R] /Count 1 /Rotate 180 >>',
            4 => '<< /Type /Page /Parent 3 0 R /CropBox [0 0 1 1] /MediaBox null >>',
            5 => '<< /Font << >> >>',
            6 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 5 5] /Rotate 0 /Resources << >> >>',
        ];
        $parser = PdfParser::parseString(PdfBuilder::withTable($objects));
        [$first, $second] = $parser->getPages();

        self::assertSame([0, 0, 842, 1191], $first->get('MediaBox') instanceof PdfArray ? $first->get('MediaBox')->toArray() : null);
        self::assertSame(180, $first->get('Rotate')?->getValue());
        self::assertInstanceOf(PdfReference::class, $first->get('Resources'));
        self::assertFalse($second->has('CropBox'), 'not from a sibling');
        self::assertSame(0, $second->get('Rotate')?->getValue());

        // Callers compare pages by identity.
        self::assertSame($first, $parser->getPage(0));
        self::assertSame($first, $parser->getPages()[0]);
        self::assertSame(['id' => 4, 'gen' => 0], $parser->getPageReference(0));

        $original = $parser->getObject(4);
        self::assertInstanceOf(PdfDictionary::class, $original);
        self::assertFalse($original->has('Resources'), 'the object itself is not changed');
    }

    /**
     * @return array<string, array{array<int, string>, int}>
     */
    public static function providePageTrees(): array
    {
        $page = '<< /Type /Page /MediaBox [0 0 9 9] >>';
        $wide = [];
        for ($i = 10; $i < 60; $i++) {
            $wide[$i] = '<< /Type /Pages /Kids [' . str_repeat(($i + 1) . ' 0 R ', 9) . '] >>';
        }

        return [
            'node is its own kid' => [[2 => '<< /Type /Pages /Kids [2 0 R 3 0 R] /Count 2 >>'], 1],
            'kid points to ancestor' => [
                [2 => '<< /Type /Pages /Kids [5 0 R] /Count 1 >>', 5 => '<< /Type /Pages /Kids [2 0 R 3 0 R] /Count 1 >>'], 1,
            ],
            'huge count' => [[2 => '<< /Type /Pages /Kids [3 0 R] /Count 2000000000 >>'], 1],
            'count too small' => [[2 => '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 1 >>', 5 => $page], 2],
            'negative count' => [[2 => '<< /Type /Pages /Kids [3 0 R] /Count -1 >>'], 1],
            'indirect kids' => [[2 => '<< /Type /Pages /Kids 5 0 R /Count 1 >>', 5 => '[3 0 R]'], 1],
            'missing kid' => [[2 => '<< /Type /Pages /Kids [99 0 R 3 0 R (x)] /Count 2 >>'], 1],
            'no types' => [[2 => '<< /Kids [3 0 R] >>', 3 => '<< /MediaBox [0 0 9 9] >>'], 1],
            'empty node' => [[2 => '<< /Type /Pages /Count 0 >>'], 0],
            'every node named nine times' => [[2 => '<< /Type /Pages /Kids [10 0 R] >>', 60 => $page] + $wide, 9],
        ];
    }

    /**
     * @param array<int, string> $objects
     */
    #[DataProvider('providePageTrees')]
    public function testWalksThroughAnyPageTree(array $objects, int $expected): void
    {
        $parser = PdfParser::parseString(PdfBuilder::withTable($objects + PdfBuilder::onePage()));

        self::assertSame($expected, $parser->getPageCount());
        self::assertCount($expected, $parser->getPages());
        self::assertNull($parser->getPage($expected));
        self::assertNull($parser->getPageReference($expected));
        self::assertNull($parser->getPage(-1));
    }

    public function testPageContentOfManyStreamsIsLimited(): void
    {
        $objects = PdfBuilder::onePage();
        $objects[3] = '<< /Type /Page /Parent 2 0 R /Contents [' . str_repeat('4 0 R ', 1000) . '] >>';
        $pdf = PdfBuilder::withTable($objects);

        self::assertStringStartsWith("0 0 m 10 10 l S\n0 0 m", PdfParser::parseString($pdf)->getPageContent(0));
        $this->expectException(ParseException::class);
        PdfParser::parseString($pdf, null, 10000)->getPageContent(0);
    }

    public function testParserCanBeReused(): void
    {
        $parser = new PdfParser();
        $parser->parse(PdfBuilder::withTable(PdfBuilder::onePage() + [9 => '(x)']));
        self::assertSame(1, $parser->getPageCount());

        $parser->parse(PdfBuilder::withTable([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [] >>']));
        self::assertSame(0, $parser->getPageCount());
        self::assertNull($parser->getObject(9));
    }

    /**
     * Build a file whose cross-reference stream has additional entries.
     *
     * @param array<int, string> $objects
     * @param array<int, string> $extra Packed entries by object number
     */
    private function withEntries(array $objects, array $extra): string
    {
        $pdf = "%PDF-1.5\n";
        $entries = $extra;
        foreach ($objects as $number => $body) {
            $entries[$number] = pack('CNn', 1, strlen($pdf), 0);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        ksort($entries);
        $index = implode(' ', array_map(static fn(int $number): string => "$number 1", array_keys($entries)));
        $xref = strlen($pdf);

        return "{$pdf}20 0 obj\n"
            . PdfBuilder::stream(implode('', $entries), "/Type /XRef /W [1 4 2] /Index [$index] /Size 21 /Root 1 0 R")
            . "\nendobj\nstartxref\n$xref\n%%EOF\n";
    }
}
