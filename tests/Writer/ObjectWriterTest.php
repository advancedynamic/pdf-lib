<?php

declare(strict_types=1);

namespace PdfLib\Tests\Writer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PdfLib\Exception\WriteException;
use PdfLib\Parser\Lexer;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\ObjectParser;
use PdfLib\Writer\ObjectWriter;
use PdfLib\Writer\PdfPlaceholder;
use PdfLib\Writer\StreamWriter;

final class ObjectWriterTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNames(): iterable
    {
        yield 'plain' => ['Helvetica-Bold'];
        yield 'space' => ['Arial Bold'];
        yield 'number sign' => ['A#20B'];
        yield 'delimiters' => ['a(b)c<d>e[f]g{h}i/j%k'];
        yield 'object injection' => ["X>>\nendobj\n99 0 obj\n<</S/JavaScript>>"];
        yield 'high bytes' => ["\xC3\xA9\xFF\x7F"];
    }

    #[DataProvider('provideNames')]
    public function testNamesSurviveAsKeyAndValue(string $name): void
    {
        $written = (new ObjectWriter())->write(new PdfDictionary([$name => PdfName::create($name)]));
        $parsed = $this->parse($written);

        $this->assertInstanceOf(PdfDictionary::class, $parsed);
        $this->assertSame([$name], $parsed->getKeys());
        $this->assertSame($name, $parsed->get($name)?->getValue());
        $this->assertMatchesRegularExpression('/^<<\n\S+ \S+\n>>$/', $written);
    }

    public function testNumericKeysAreWritten(): void
    {
        $dictionary = $this->parse('<< /1 (a) /02 (b) >>');

        $this->assertSame("<<\n/1 (a)\n/02 (b)\n>>", (new ObjectWriter())->write($dictionary));
    }

    public function testStringsOfAllBytesSurvive(): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255))) . '12)\\(';

        foreach ([PdfString::literal($bytes), PdfString::hex($bytes)] as $string) {
            $written = (new ObjectWriter())->write($string);
            $this->assertSame($bytes, $this->parse($written)->getValue());
            $this->assertMatchesRegularExpression('/^[ -~]+$/', $written);
        }
    }

    public function testNumbersDoNotDependOnLocale(): void
    {
        $previous = setlocale(LC_NUMERIC, '0');
        $locale = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'fr_FR.UTF-8');
        try {
            $this->assertSame('1.5', (new ObjectWriter())->write(PdfNumber::real(1.5)));
            $this->assertSame('0.00001', (new ObjectWriter())->write(PdfNumber::real(0.00001)));
            $this->assertSame('0', (new ObjectWriter())->write(PdfNumber::real(-0.000000000001)));
        } finally {
            setlocale(LC_NUMERIC, (string) $previous);
        }

        if ($locale === false) {
            $this->markTestSkipped('No locale with a decimal comma is installed');
        }
    }

    public function testNonFiniteNumbersAreRefused(): void
    {
        $this->expectException(WriteException::class);
        (new ObjectWriter())->write(PdfNumber::real(NAN));
    }

    public function testCyclicStructureIsRefused(): void
    {
        $array = new PdfArray();
        $array->push($array);

        $this->expectException(WriteException::class);
        (new ObjectWriter())->write($array);
    }

    public function testNestedStreamIsRefused(): void
    {
        $this->expectException(WriteException::class);
        (new ObjectWriter())->write(new PdfArray([PdfStream::fromData('x')]));
    }

    public function testWritingStreamDoesNotChangeItsDictionary(): void
    {
        $length = PdfReference::create(9);
        $stream = PdfStream::fromEncoded(new PdfDictionary(['Length' => $length]), 'abc');

        $this->assertSame("<<\n/Length 3\n>>\nstream\nabc\nendstream", (new ObjectWriter())->write($stream));
        $this->assertSame($length, $stream->getDictionary()->get('Length'));
    }

    public function testPlaceholderOffsetIsExact(): void
    {
        $placeholder = PdfPlaceholder::hexString(4);
        $writer = new ObjectWriter();
        $written = $writer->writeIndirect(
            new PdfDictionary([
                'Decoy' => PdfString::literal('<00000000>'),
                'Contents' => $placeholder,
            ]),
            7,
        );

        $offset = $writer->getPlaceholderOffsets()[$placeholder];
        $this->assertSame('/Contents <00000000>', substr($written, $offset - 10, 20));
        $this->assertSame(10, $placeholder->getLength());
    }

    public function testUncompressedContentStreamHasNoFilter(): void
    {
        $stream = (new StreamWriter())->createContentStream('BT ET', false);

        $this->assertSame('BT ET', $stream->getData());
        $this->assertFalse($stream->getDictionary()->has('Filter'));
    }

    public function testAscii85HasNoPostScriptPrefix(): void
    {
        $writer = new StreamWriter();
        $data = "\0\0\0\0hello";
        $encoded = $writer->encode($data, StreamWriter::FILTER_ASCII85);

        $this->assertStringStartsWith('z', $encoded);
        $this->assertSame($data, $writer->decode($encoded, StreamWriter::FILTER_ASCII85));
    }

    private function parse(string $content): PdfObject
    {
        return (new ObjectParser(new Lexer($content)))->parse();
    }
}
