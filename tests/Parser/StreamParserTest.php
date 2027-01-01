<?php

declare(strict_types=1);

namespace PdfLib\Tests\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\StreamParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StreamParserTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>, array<string, int>, string}>
     */
    public static function provideStreams(): array
    {
        $zlib = (string) gzcompress('hello hello hello');

        return [
            'flate' => [$zlib, ['FlateDecode'], [], 'hello hello hello'],
            'flate with trailing bytes' => ["$zlib\r\n", ['FlateDecode'], [], 'hello hello hello'],
            'flate without checksum' => [substr($zlib, 0, -4), ['FlateDecode'], [], 'hello hello hello'],
            'raw deflate' => [(string) gzdeflate('hello'), ['Fl'], [], 'hello'],
            'empty flate' => ['', ['FlateDecode'], [], ''],
            'hex' => ["48 65\n6C6c 6F7>junk", ['ASCIIHexDecode'], [], 'Hellop'],
            'ascii85' => ["87cUR\nD]i,\"Ebo80~>", ['ASCII85Decode'], [], 'Hello World!'],
            'ascii85 with prefix and z' => ['<~z!!~>', ['A85'], [], "\0\0\0\0\0"],
            'run length' => ["\x02abc\xFEx\x80junk", ['RunLengthDecode'], [], 'abcxxx'],
            // The example from ISO 32000-1, 7.4.4.2.
            'lzw' => ["\x80\x0B\x60\x50\x22\x0C\x0C\x85\x01", ['LZWDecode'], [], '-----A---B'],
            'lzw without end marker' => ["\x80\x0B\x60\x50\x22\x0C\x0C\x85", ['LZWDecode'], [], '-----A---B'],
            'chain' => [bin2hex($zlib) . '>', ['ASCIIHexDecode', 'FlateDecode'], [], 'hello hello hello'],
            'image data stays as it is' => ['jpeg', ['DCTDecode'], [], 'jpeg'],
            'png up' => [
                (string) gzcompress("\2\1\2\3\2\1\1\1"), ['FlateDecode'],
                ['Predictor' => 12, 'Columns' => 3], "\1\2\3\2\3\4",
            ],
            // Two pixels of 4 bits are one byte, not two.
            'png with 4 bits per component' => [
                (string) gzcompress("\0\x12\0\x34"), ['FlateDecode'],
                ['Predictor' => 15, 'Columns' => 2, 'BitsPerComponent' => 4], "\x12\x34",
            ],
            'png sub, average and paeth' => [
                (string) gzcompress("\1\1\1\1\3\1\1\1\4\1\1\1"), ['FlateDecode'],
                ['Predictor' => 15, 'Columns' => 3], "\1\2\3\1\2\3\2\3\4",
            ],
            'tiff with 8 bits' => [
                (string) gzcompress("\1\2\3\1\1\1"), ['FlateDecode'],
                ['Predictor' => 2, 'Columns' => 2, 'Colors' => 3], "\1\2\3\2\3\4",
            ],
            'tiff with 16 bits' => [
                (string) gzcompress("\x00\xFF\x00\x01"), ['FlateDecode'],
                ['Predictor' => 2, 'Columns' => 2, 'BitsPerComponent' => 16], "\x00\xFF\x01\x00",
            ],
            'tiff with 4 bits' => [
                (string) gzcompress("\x1F\x21"), ['FlateDecode'],
                ['Predictor' => 2, 'Columns' => 4, 'BitsPerComponent' => 4], "\x10\x23",
            ],
        ];
    }

    /**
     * @param list<string> $filters
     * @param array<string, int> $params
     */
    #[DataProvider('provideStreams')]
    public function testDecodes(string $data, array $filters, array $params, string $expected): void
    {
        self::assertSame($expected, (new StreamParser())->decode(self::stream($data, $filters, $params)));
    }

    /**
     * @return array<string, array{string, list<string>, array<string, int>, string}>
     */
    public static function provideDamagedStreams(): array
    {
        $zlib = (string) gzcompress('abc');

        return [
            'flate' => ['no zlib data', ['FlateDecode'], [], 'FlateDecode'],
            'truncated flate' => [substr((string) gzcompress(random_bytes(100)), 0, 50), ['FlateDecode'], [], 'FlateDecode'],
            'hex' => ['4G>', ['ASCIIHexDecode'], [], 'ASCIIHexDecode'],
            'ascii85 character' => ['abc{d~>', ['ASCII85Decode'], [], 'ASCII85Decode'],
            'ascii85 overflow' => ['uuuuu~>', ['ASCII85Decode'], [], 'ASCII85Decode'],
            'lzw' => ["\x80\x7F\xFF", ['LZWDecode'], [], 'LZW'],
            'no columns' => [$zlib, ['FlateDecode'], ['Predictor' => 2, 'Columns' => 0], 'predictor'],
            'negative colors' => [$zlib, ['FlateDecode'], ['Predictor' => 12, 'Colors' => -1], 'predictor'],
            'bits per component' => [$zlib, ['FlateDecode'], ['Predictor' => 12, 'BitsPerComponent' => 7], 'predictor'],
            'unknown predictor' => [$zlib, ['FlateDecode'], ['Predictor' => 5], 'Predictor: 5'],
            'unknown filter' => ['', ['Foo'], [], 'Foo'],
            'too many filters' => ['', array_fill(0, 17, 'ASCIIHexDecode'), [], 'filters'],
        ];
    }

    /**
     * @param list<string> $filters
     * @param array<string, int> $params
     */
    #[DataProvider('provideDamagedStreams')]
    public function testRefusesDamagedData(string $data, array $filters, array $params, string $message): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);
        (new StreamParser())->decode(self::stream($data, $filters, $params));
    }

    /**
     * @return array<string, array{string, list<string>, array<string, int>}>
     */
    public static function provideBombs(): array
    {
        $zeros = str_repeat("\0", 2000);

        return [
            'flate' => [(string) gzcompress($zeros), ['FlateDecode'], []],
            'raw deflate' => [(string) gzdeflate($zeros), ['FlateDecode'], []],
            'flate twice' => [(string) gzcompress((string) gzcompress($zeros)), ['FlateDecode', 'FlateDecode'], []],
            'flate then hex' => [(string) gzcompress(str_repeat('0', 4000)), ['FlateDecode', 'ASCIIHexDecode'], []],
            'run length' => [str_repeat("\x81x", 20), ['RunLengthDecode'], []],
            'ascii85' => [str_repeat('z', 300), ['ASCII85Decode'], []],
            'lzw' => [self::lzwRun(60), ['LZWDecode'], []],
            'wide png row' => [(string) gzcompress('abc'), ['FlateDecode'], ['Predictor' => 12, 'Columns' => 900000000]],
            'wide tiff row' => [(string) gzcompress('abc'), ['FlateDecode'], ['Predictor' => 2, 'Columns' => 900000000]],
        ];
    }

    /**
     * @param list<string> $filters
     * @param array<string, int> $params
     */
    #[DataProvider('provideBombs')]
    public function testLimitsTheSizeForEveryFilter(string $data, array $filters, array $params): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('larger than the limit of 1000 bytes');
        (new StreamParser(1000))->decode(self::stream($data, $filters, $params));
    }

    public function testStopsInflatingAtTheLimit(): void
    {
        // 256 MiB decoded; producing that first would exceed the memory limit.
        $context = deflate_init(ZLIB_ENCODING_DEFLATE);
        self::assertNotFalse($context);
        $data = '';
        for ($i = 0; $i < 256; $i++) {
            $data .= deflate_add($context, str_repeat("\0", 1 << 20), ZLIB_NO_FLUSH);
        }
        $data .= deflate_add($context, '', ZLIB_FINISH);

        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + (64 << 20)));
        try {
            (new StreamParser(1 << 20))->decode(self::stream($data, ['FlateDecode'], []));
            self::fail('No exception');
        } catch (ParseException $e) {
            self::assertStringContainsString('larger than the limit', $e->getMessage());
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function provideNarrowPredictors(): array
    {
        return ['PNG' => [12, 1], 'TIFF' => [2, 1], 'PNG with wide rows' => [12, 100]];
    }

    #[DataProvider('provideNarrowPredictors')]
    public function testPredictorNeedsLittleMemory(int $predictor, int $columns): void
    {
        $limit = 2 << 20;
        $stream = self::stream(
            (string) gzcompress(str_repeat("\0", $limit), 9),
            ['FlateDecode'],
            ['Predictor' => $predictor, 'Columns' => $columns],
        );
        $script = sprintf(
            'ini_set("memory_limit", "24M"); require %s; $stream = unserialize(base64_decode(%s));'
            . ' echo strlen((new PdfLib\\Parser\\StreamParser(%d))->decode($stream));',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export(base64_encode(serialize($stream)), true),
            $limit,
        );

        // In another process, since running out of memory cannot be caught.
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
        $rowLength = $columns + 1;
        $expected = $predictor === 2 ? $limit : $limit - (int) ceil($limit / $rowLength);
        self::assertSame((string) $expected, implode("\n", $output));
    }

    public function testResultAtTheLimitIsAccepted(): void
    {
        $data = str_repeat('a', 1000);

        self::assertSame($data, (new StreamParser(1000))->decode(self::stream((string) gzcompress($data), ['FlateDecode'], [])));
    }

    public function testResolvesIndirectFilterAndParameters(): void
    {
        $objects = [
            5 => PdfName::create('FlateDecode'),
            6 => PdfDictionary::fromValues(['Predictor' => 12, 'Columns' => 3]),
        ];
        $parser = new StreamParser(1000, static fn(PdfReference $reference): ?PdfObject => $objects[$reference->getObjectNumber()] ?? null);
        $stream = PdfStream::fromEncoded(PdfDictionary::fromValues([
            'Filter' => PdfReference::create(5),
            'DecodeParms' => PdfReference::create(6),
        ]), (string) gzcompress("\2\1\2\3"));

        self::assertSame("\1\2\3", $parser->decode($stream));
    }

    public function testEncodedDataCanBeDecoded(): void
    {
        $parser = new StreamParser();
        foreach (['', 'a', "\0\0\0\0", "ab\0\0\0\0cde"] as $data) {
            $encoded = $parser->encode($data, ['ASCII85Decode', 'FlateDecode']);
            self::assertStringStartsNotWith('<~', $encoded);
            self::assertSame($data, $parser->decode(self::stream($encoded, ['ASCII85Decode', 'FlateDecode'], [])));
        }
        self::assertSame('87cURD]i,"Ebo80~>', $parser->encode('Hello World!', 'ASCII85Decode'));
    }

    /**
     * LZW code for a run of identical bytes that uses a new, longer entry each time.
     */
    private static function lzwRun(int $codes): string
    {
        $bits = sprintf('%09b%09b', 256, 0);
        for ($i = 0; $i < $codes; $i++) {
            $bits .= sprintf('%09b', 258 + $i);
        }
        $bits .= sprintf('%09b', 257);

        return implode('', array_map(
            static fn(string $byte): string => chr((int) bindec(str_pad($byte, 8, '0'))),
            str_split($bits, 8),
        ));
    }

    /**
     * @param list<string> $filters
     * @param array<string, int> $params For the last filter
     */
    private static function stream(string $data, array $filters, array $params): PdfStream
    {
        $decodeParms = array_fill(0, count($filters), null);
        $decodeParms[count($filters) - 1] = $params === [] ? null : PdfDictionary::fromValues($params);

        return PdfStream::fromEncoded(PdfDictionary::fromValues([
            'Filter' => array_map(PdfName::create(...), $filters),
            'DecodeParms' => $decodeParms,
        ]), $data);
    }
}
