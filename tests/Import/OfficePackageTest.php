<?php

declare(strict_types=1);

namespace PdfLib\Tests\Import;

use PdfLib\Html\ConversionException;
use PdfLib\Import\Docx\DocxToPdfConverter;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\Pptx\PptxToPdfConverter;
use PdfLib\Import\Xlsx\XlsxToPdfConverter;
use PdfLib\Tests\Html\DrawnText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfficePackageTest extends TestCase
{
    private const PARAGRAPH = '<w:p><w:r><w:t>text</w:t></w:r></w:p>';

    #[DataProvider('provideDoctypes')]
    public function testDoctypeIsRefusedInEveryFormat(string $doctype, string $encoding = 'UTF-8'): void
    {
        $encode = static fn(string $xml): string => $encoding === 'UTF-8'
            ? $xml
            : "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
        $files = [
            [DocxToPdfConverter::create(), ['word/document.xml' => $encode($doctype . '<d><b>&e;</b></d>')]],
            [PptxToPdfConverter::create(), ['ppt/presentation.xml' => $encode($doctype . '<d><b>&e;</b></d>')]],
            [XlsxToPdfConverter::create(), ['xl/workbook.xml' => $encode($doctype . '<d><b>&e;</b></d>')]],
        ];

        foreach ($files as [$converter, $parts]) {
            try {
                $converter->toPdfDocument(OfficeFile::write($parts));
                self::fail('The DOCTYPE was accepted');
            } catch (ConversionException $e) {
                self::assertStringContainsString('DOCTYPE', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function provideDoctypes(): iterable
    {
        yield 'internal entity' => ['<!DOCTYPE d [<!ENTITY e "x">]>'];
        yield 'nested entities' => ['<!DOCTYPE d [<!ENTITY a "x"><!ENTITY b "&a;&a;"><!ENTITY e "&b;&b;">]>'];
        yield 'parameter entity' => ['<!DOCTYPE d [<!ENTITY % p "<!ENTITY e \'x\'>"> %p;]>'];
        yield 'external entity' => ['<?xml version="1.0"?><!-- c --><!DOCTYPE d [<!ENTITY e SYSTEM "file:///etc/hosts">]>'];
        yield 'after a long comment' => ['<!--' . str_repeat('x', 20000) . '--><!DOCTYPE d [<!ENTITY e "x">]>'];
        yield 'UTF-16' => ['<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE d [<!ENTITY e "x">]>', 'UTF-16'];
    }

    public function testDoctypeInSheetAndSharedStringsIsRefused(): void
    {
        $doctype = '<!DOCTYPE d [<!ENTITY e "x">]>';
        $cell = '<row><c t="s"><v>0</v></c></row>';
        $files = [
            OfficeFile::xlsx('', ['xl/worksheets/sheet1.xml' => $doctype . OfficeFile::sheet($cell)]),
            OfficeFile::xlsx($cell, ['xl/sharedStrings.xml' => $doctype . OfficeFile::sharedStrings('<si><t>&e;</t></si>')]),
        ];
        foreach ($files as $file) {
            try {
                XlsxToPdfConverter::create()->toPdfDocument($file);
                self::fail('The DOCTYPE was accepted');
            } catch (ConversionException $e) {
                self::assertStringContainsString('DOCTYPE', $e->getMessage());
            }
        }
    }

    public function testLargeEntryIsRefused(): void
    {
        $file = OfficeFile::docx(self::PARAGRAPH . '<!--' . str_repeat(' ', 2_000_000) . '-->');

        self::assertSame(['text'], self::convert($file, new OfficeLimits()));
        $this->expectException(ConversionException::class);
        self::convert($file, new OfficeLimits(maxEntryBytes: 1_000_000));
    }

    public function testDefaultLimitStopsZipBombBeforeReadingIt(): void
    {
        $file = OfficeFile::write(['word/document.xml' => str_repeat(' ', 60_000_000)]);
        self::assertLessThan(100_000, filesize($file));

        $memory = memory_get_peak_usage();
        try {
            self::convert($file, new OfficeLimits());
            self::fail('The file was accepted');
        } catch (ConversionException) {
            self::assertLessThan(5_000_000, memory_get_peak_usage() - $memory);
        }
    }

    /**
     * @param \Closure(): OfficeLimits $limits
     */
    #[DataProvider('provideLimits')]
    public function testLimits(\Closure $limits): void
    {
        $file = OfficeFile::docx(str_repeat('<w:p><w:r><w:br w:type="page"/><w:t>text</w:t></w:r></w:p>', 20));
        self::assertGreaterThan(19, count(self::convert($file, new OfficeLimits())));

        $this->expectException(ConversionException::class);
        self::convert($file, $limits());
    }

    /**
     * @return iterable<string, array{\Closure(): OfficeLimits}>
     */
    public static function provideLimits(): iterable
    {
        yield 'entries' => [static fn(): OfficeLimits => new OfficeLimits(maxEntries: 1)];
        yield 'total size' => [static fn(): OfficeLimits => new OfficeLimits(maxTotalBytes: 500)];
        yield 'nodes' => [static fn(): OfficeLimits => new OfficeLimits(maxXmlNodes: 50)];
        yield 'text' => [static fn(): OfficeLimits => new OfficeLimits(maxTextBytes: 50)];
        yield 'pages' => [static fn(): OfficeLimits => new OfficeLimits(maxPages: 10)];
    }

    public function testCellAndRepeatedTextLimits(): void
    {
        $file = OfficeFile::xlsx(
            '<row>' . str_repeat('<c t="s"><v>0</v></c>', 100) . '</row>',
            ['xl/sharedStrings.xml' => OfficeFile::sharedStrings('<si><t>' . str_repeat('x', 1000) . '</t></si>')],
        );
        foreach ([new OfficeLimits(maxCells: 99), new OfficeLimits(maxTextBytes: 50_000)] as $limits) {
            try {
                XlsxToPdfConverter::create()->setLimits($limits)->toPdfDocument($file);
                self::fail('The limit has no effect');
            } catch (ConversionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testMissingMainPartIsReported(): void
    {
        $file = OfficeFile::write(['other.xml' => '<a/>']);

        foreach ([DocxToPdfConverter::create(), XlsxToPdfConverter::create(), PptxToPdfConverter::create()] as $converter) {
            try {
                $converter->toPdfDocument($file);
                self::fail('The file was accepted');
            } catch (ConversionException $e) {
                self::assertStringContainsString('Invalid', $e->getMessage());
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function convert(string $file, OfficeLimits $limits): array
    {
        return DrawnText::readStrings(DocxToPdfConverter::create()->setLimits($limits)->toPdfDocument($file));
    }
}
