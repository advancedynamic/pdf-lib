<?php

declare(strict_types=1);

namespace PdfLib\Tests\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Lexer;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\ObjectParser;
use PdfLib\Writer\ObjectWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ObjectParserTest extends TestCase
{
    public function testNullValueHasAReturnTypePhp81Accepts(): void
    {
        // "null" as the only return type is a fatal error before PHP 8.2.
        $type = (new \ReflectionMethod(PdfNull::class, 'getValue'))->getReturnType();

        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame('mixed', $type->getName());
        self::assertNull(PdfNull::instance()->getValue());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideLiteralStrings(): array
    {
        return [
            'short octal' => ['\0a\0b', "\0a\0b"],
            'two octal digits' => ['\53x', '+x'],
            'three octal digits' => ['\0531', '+1'],
            'octal overflow' => ['\777', "\xFF"],
            'named escapes' => ['\n\r\t\b\f\(\)\\\\', "\n\r\t\x08\x0C()\\"],
            'unknown escape' => ['\q\8', 'q8'],
            'continued line' => ["a\\\r\nb\\\nc\\\rd", 'abcd'],
            'line endings' => ["a\r\nb\rc\nd", "a\nb\nc\nd"],
            'trailing backslash' => ['a\\', 'a'],
        ];
    }

    #[DataProvider('provideLiteralStrings')]
    public function testDecodesLiteralStrings(string $literal, string $expected): void
    {
        self::assertSame($expected, PdfString::fromLiteral($literal)->getValue());
    }

    public function testStringsSurviveWritingAndReading(): void
    {
        $value = implode('', array_map('chr', range(0, 255))) . "\r\n\0001(";
        foreach ([PdfString::literal($value), PdfString::hex($value)] as $string) {
            foreach ([$string->toPdfString(), (new ObjectWriter())->write($string)] as $written) {
                self::assertSame($value, $this->parse($written)->getValue());
            }
        }
    }

    public function testDictionaryWithNumericKeys(): void
    {
        $dictionary = $this->parse('<< /1 (a) /02 (b) /3 (c) >>');
        self::assertInstanceOf(PdfDictionary::class, $dictionary);

        self::assertSame(['1', '02', '3'], $dictionary->getKeys());
        $seen = [];
        foreach ($dictionary as $key => $value) {
            $seen[$key] = $value->getValue();
        }
        self::assertSame([1 => 'a', '02' => 'b', 3 => 'c'], $seen);
        self::assertStringContainsString('/1 (a)', $dictionary->toPdfString());

        $dictionary->remove('1');
        self::assertSame(['02', '3'], $dictionary->getKeys());
        self::assertSame(['x', '02', '3'], (new PdfDictionary(['x' => PdfNumber::int(1)]))->merge($dictionary)->getKeys());
    }

    public function testDictionaryEntryNeedsAKey(): void
    {
        $dictionary = new PdfDictionary();

        $this->expectException(\InvalidArgumentException::class);
        $dictionary[] = PdfNumber::int(1);
    }

    public function testNumbersDoNotDependOnTheLocale(): void
    {
        $previous = (string) setlocale(LC_NUMERIC, '0');
        if (setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'fr_FR.UTF-8', 'nl_NL.UTF-8') === false) {
            self::markTestSkipped('No locale with a decimal comma is installed');
        }
        try {
            self::assertSame('1.5', PdfNumber::create(1.5)->toPdfString());
        } finally {
            setlocale(LC_NUMERIC, $previous);
        }
    }

    public function testNestingIsLimited(): void
    {
        $ok = $this->parse(str_repeat('[', 500) . str_repeat(']', 500));
        self::assertInstanceOf(PdfArray::class, $ok);

        $parser = new ObjectParser(new Lexer(str_repeat('[', 100000)));
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('nested deeper than 500');
        $parser->parse();
    }

    public function testNumberOfItemsIsLimited(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('more than 1000000 items');
        $this->parse('[' . str_repeat('[]', 1000001) . ']');
    }

    public function testParserCanBeUsedAfterAnError(): void
    {
        $lexer = new Lexer(str_repeat('[', 300) . ' (x');
        $parser = new ObjectParser($lexer);
        for ($i = 0; $i < 3; $i++) {
            $lexer->setPosition(0);
            try {
                $parser->parseIndirectObject();
                self::fail('No exception');
            } catch (ParseException $e) {
                self::assertStringNotContainsString('nested', $e->getMessage());
            }
        }
    }

    public function testReferencesAndNumbers(): void
    {
        $array = $this->parse('[1 0 R 2 3 4.5]');
        self::assertInstanceOf(PdfArray::class, $array);

        self::assertInstanceOf(PdfReference::class, $array->get(0));
        self::assertSame([2, 3, 4.5], array_slice($array->toArray(), 1));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideStreams(): array
    {
        return [
            'correct length' => ["<< /Length 3 >>\nstream\nabc\nendstream", 'abc'],
            'data looks like the end' => ["<< /Length 15 >>\nstream\nabc endstream x\nendstream", 'abc endstream x'],
            'data ends in line feeds' => ["<< /Length 5 >>\nstream\nabc\n\n\nendstream", "abc\n\n"],
            'no line ending before the end' => ["<< /Length 3 >>\nstream\r\nabcendstream", 'abc'],
            'length too small' => ["<< /Length 1 >>\nstream\nabc\nendstream", 'abc'],
            'length too large' => ["<< /Length 999 >>\nstream\nabc\r\nendstream", 'abc'],
            'negative length' => ["<< /Length -1 >>\nstream\nabc\nendstream", 'abc'],
            'no length' => ["<< >>\nstream\nabc\nendstream", 'abc'],
            'unknown indirect length' => ["<< /Length 9 0 R >>\nstream\nab\n\nendstream", "ab\n"],
            'blank behind keyword' => ["<< /Length 3 >>\nstream \r\nabc\nendstream", 'abc'],
            'percent sign in front of the end' => ["<< /Length 3 >>\nstream\nab%\nendstream", 'ab%'],
            'empty' => ["<< /Length 0 >>\nstream\n\nendstream", ''],
        ];
    }

    #[DataProvider('provideStreams')]
    public function testReadsStreamData(string $body, string $expected): void
    {
        $object = (new ObjectParser(new Lexer("1 0 obj\n$body\nendobj")))->parseIndirectObject()['object'];

        self::assertInstanceOf(PdfStream::class, $object);
        self::assertSame($expected, $object->getData());
    }

    public function testIndirectObjectsDoNotShareTheirNumber(): void
    {
        $first = (new ObjectParser(new Lexer('1 0 obj /Name endobj')))->parseIndirectObject()['object'];
        $second = (new ObjectParser(new Lexer('2 0 obj /Name endobj')))->parseIndirectObject()['object'];

        self::assertSame(1, $first->getObjectNumber());
        self::assertSame(2, $second->getObjectNumber());
        self::assertNull(PdfName::create('Name')->getObjectNumber());
    }

    public function testAcceptsMissingEndobjAndEmptyObject(): void
    {
        $parser = new ObjectParser(new Lexer('1 0 obj (a) 2 0 obj endobj'));

        self::assertSame('a', $parser->parseIndirectObject()['object']->getValue());
        self::assertInstanceOf(PdfNull::class, $parser->parseIndirectObject()['object']);
    }

    public function testNameCacheIsBounded(): void
    {
        for ($i = 0; $i < 5000; $i++) {
            PdfName::create("bounded-$i");
        }
        $cache = (new \ReflectionClass(PdfName::class))->getStaticPropertyValue('cache');

        self::assertIsArray($cache);
        self::assertLessThanOrEqual(2048, count($cache));
        self::assertTrue(PdfName::create('bounded-4999')->equals(PdfName::create('bounded-4999')));
    }

    public function testNewStreamDataDropsTheOldFilter(): void
    {
        $stream = PdfStream::fromEncoded(PdfDictionary::fromValues([
            'Filter' => PdfName::create('FlateDecode'),
            'DecodeParms' => ['Predictor' => 12],
        ]), 'x');
        $stream->setData('BT ET');

        self::assertSame([], $stream->getFilters());
        self::assertFalse($stream->getDictionary()->has('DecodeParms'));
    }

    private function parse(string $data): PdfObject
    {
        return (new ObjectParser(new Lexer($data)))->parse();
    }
}
