<?php

declare(strict_types=1);

namespace PdfLib\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PdfLib\Form\TextString;

final class TextStringTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideEncodedText(): iterable
    {
        yield 'ASCII' => ['plain (text)', 'plain (text)'];
        yield 'UTF-16BE' => ["\xFE\xFF\x00\xE9\xD8\x3D\xDE\x00", "é\u{1F600}"];
        yield 'UTF-16LE' => ["\xFF\xFE\xE9\x00", 'é'];
        yield 'UTF-8' => ["\xEF\xBB\xBFé", 'é'];
        yield 'PDFDocEncoding' => ["\xE9 \x80 \xA0 \x18", "é • € \u{02D8}"];
    }

    #[DataProvider('provideEncodedText')]
    public function testDecode(string $bytes, string $expected): void
    {
        $this->assertSame($expected, TextString::decode($bytes));
    }

    public function testEncodeRoundTrip(): void
    {
        foreach (['ascii', 'é', '日本', "\u{1F600}", '', "a\nb"] as $text) {
            $this->assertSame($text, TextString::decode(TextString::encode($text)->getValue()));
        }

        $this->expectException(\InvalidArgumentException::class);
        TextString::encode("\xFF");
    }
}
