<?php

declare(strict_types=1);

namespace PdfLib\Tests\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Extraction\CMap;
use PHPUnit\Framework\TestCase;

final class CMapTest extends TestCase
{
    public function testMapsCharactersAndRanges(): void
    {
        $map = CMap::parse(<<<'CMAP'
            /CIDInit /ProcSet findresource begin
            1 begincodespacerange <0000> <FFFF> endcodespacerange
            3 beginbfchar
            <0001> <0041>
            <0002> <00660069>
            <0003> <D83DDE00>
            endbfchar
            3 beginbfrange
            <0010> <0012> <0061>
            <0020> <0022> [<0078> <0079007A> <00E9>]
            <0000> <00FF> <4E00>
            endbfrange
            CMAP);

        self::assertSame('A', $map->toText("\x00\x01"));
        self::assertSame('fi', $map->toText("\x00\x02"));
        self::assertSame("\u{1F600}", $map->toText("\x00\x03"));
        self::assertSame('c', $map->toText("\x00\x12"));
        self::assertSame('yz', $map->toText("\x00\x21"));
        self::assertSame('é', $map->toText("\x00\x22"));
        self::assertSame("\u{4E30}", $map->toText("\x00\x30"));
        self::assertNull($map->toText("\x01\x00"));
    }

    public function testSplitsCodesOfDifferentLengths(): void
    {
        $map = CMap::parse('2 begincodespacerange <00> <80> <8140> <9FFC> endcodespacerange');

        self::assertSame(['A', "\x81\x40", 'B', "\x9F\xFC"], $map->split("A\x81\x40B\x9F\xFC"));
    }

    public function testMapsCids(): void
    {
        $map = CMap::parse('/WMode 1 def 1 begincodespacerange <00> <FF> endcodespacerange
            1 begincidrange <20> <7E> 100 endcidrange 1 begincidchar <80> 7 endcidchar');

        self::assertTrue($map->isVertical());
        self::assertSame(133, $map->toCid('A'));
        self::assertSame(7, $map->toCid("\x80"));
        self::assertSame(0, $map->toCid("\xFF"));
    }

    public function testPredefinedMaps(): void
    {
        self::assertSame(0x1234, CMap::predefined('Identity-H')?->toCid("\x12\x34"));
        self::assertTrue(CMap::predefined('Identity-V')?->isVertical());
        $utf16 = CMap::predefined('UniJIS-UTF16-H');
        self::assertSame(["\x30\x42", "\xD8\x3D\xDE\x00"], $utf16?->split("\x30\x42\xD8\x3D\xDE\x00"));
        self::assertSame('あ', $utf16->toText("\x30\x42"));
        self::assertNull(CMap::predefined('GBK-EUC-H'));
    }

    public function testLargeRangesAreNotExpanded(): void
    {
        $before = memory_get_usage();
        $map = CMap::parse(str_repeat("1 beginbfrange <00000000> <FFFFFFFF> <0041> endbfrange\n", 1000));

        self::assertSame('B', $map->toText("\0\0\0\x01"));
        self::assertLessThan(5_000_000, memory_get_usage() - $before);
    }

    public function testLimitsEntries(): void
    {
        $this->expectException(ParseException::class);
        CMap::parse(str_repeat(str_repeat('<01> <41> ', 50000) . "endbfchar\n", 3));
    }
}
