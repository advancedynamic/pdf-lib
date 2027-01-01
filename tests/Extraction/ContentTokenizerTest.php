<?php

declare(strict_types=1);

namespace PdfLib\Tests\Extraction;

use PdfLib\Exception\ParseException;
use PdfLib\Extraction\ContentDictionary;
use PdfLib\Extraction\ContentTokenizer;
use PdfLib\Parser\Object\PdfString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentTokenizerTest extends TestCase
{
    public function testReadsOperandsAndOperators(): void
    {
        $tokenizer = new ContentTokenizer("/F#201 12.5 Tf% comment\n-3 +.5 --4 Td[(a)-120<4 2>]TJ T*");

        self::assertSame('Tf', $tokenizer->next());
        self::assertSame(['/F 1', 12.5], $tokenizer->getOperands());
        self::assertSame('Td', $tokenizer->next());
        self::assertSame([-3, 0.5, -4], $tokenizer->getOperands());
        self::assertSame('TJ', $tokenizer->next());
        $items = $tokenizer->getOperands()[0];
        self::assertIsArray($items);
        self::assertCount(3, $items);
        self::assertSame(['a', -120, 'B'], array_map(
            static fn(mixed $item): mixed => $item instanceof PdfString ? $item->getValue() : $item,
            $items,
        ));
        self::assertSame('T*', $tokenizer->next());
        self::assertSame([], $tokenizer->getOperands());
        self::assertNull($tokenizer->next());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function literalStrings(): array
    {
        return [
            'nested parentheses' => ['(a(b)c)', 'a(b)c'],
            'escaped parentheses' => ['(a\\)\\(b)', 'a)(b'],
            'octal of three digits' => ['(\\1011)', 'A1'],
            'octal of one digit before text' => ['(\\0a\\53x)', "\0a+x"],
            'control characters' => ['(\\n\\t\\\\)', "\n\t\\"],
            'line continuation' => ["(a\\\r\nb\\\nc)", 'abc'],
            'line end' => ["(a\r\nb)", "a\nb"],
            'unknown escape' => ['(\\z)', 'z'],
            'unterminated' => ['(abc', 'abc'],
        ];
    }

    #[DataProvider('literalStrings')]
    public function testDecodesLiteralStrings(string $source, string $expected): void
    {
        $tokenizer = new ContentTokenizer("$source Tj");
        $tokenizer->next();

        $string = $tokenizer->getOperands()[0] ?? null;
        self::assertInstanceOf(PdfString::class, $string);
        self::assertSame($expected, str_replace(' Tj', '', $string->getValue()));
    }

    public function testReadsInlineDictionaries(): void
    {
        $tokenizer = new ContentTokenizer('/Span <</MCID 3/ActualText(x)/Nested<</A[1 2]>>>> BDC');

        self::assertSame('BDC', $tokenizer->next());
        $dictionary = $tokenizer->getOperands()[1];
        self::assertInstanceOf(ContentDictionary::class, $dictionary);
        self::assertSame(3, $dictionary->entries['MCID']);
        self::assertInstanceOf(ContentDictionary::class, $dictionary->entries['Nested']);
        self::assertSame([1, 2], $dictionary->entries['Nested']->entries['A']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function inlineImages(): array
    {
        return [
            // The data looks like the end of the image followed by text.
            'size from dimensions' => ["BI /W 16 /H 1 /CS /G /BPC 8 ID \n EI (no) Tj 12\nEI"],
            'size from length' => ["BI /W 9 /H 9 /F /Fl /L 16 ID \n EI (no) Tj 12\nEI"],
            'binary data after a false end' => ["BI /W 9 /H 9 /F /Fl ID ab EI \x80\xFF(no) Tj\nEI"],
            'image mask' => ["BI /W 128 /H 1 /IM true ID \n EI (no) Tj 12 EI"],
        ];
    }

    #[DataProvider('inlineImages')]
    public function testSkipsInlineImages(string $image): void
    {
        $tokenizer = new ContentTokenizer("$image\n(yes) Tj");

        self::assertSame('BI', $tokenizer->next());
        self::assertSame('Tj', $tokenizer->next());
        $string = $tokenizer->getOperands()[0] ?? null;
        self::assertInstanceOf(PdfString::class, $string);
        self::assertSame('yes', $string->getValue());
        self::assertNull($tokenizer->next());
    }

    public function testEndsOnMalformedInput(): void
    {
        foreach (['<<', '[', '<</A', '<</A>', '(', '<41', 'BI', 'BI /W', 'BI ID', '>>]})', '[1 Tj', '<<1 2>> x'] as $data) {
            $tokenizer = new ContentTokenizer($data);
            $count = 0;
            while ($tokenizer->next() !== null) {
                self::assertLessThan(5, $count++);
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testLimitsNesting(): void
    {
        $this->expectException(ParseException::class);
        (new ContentTokenizer(str_repeat('[', 100000)))->next();
    }

    public function testLimitsOperands(): void
    {
        $this->expectException(ParseException::class);
        (new ContentTokenizer(str_repeat('1 ', 300000)))->next();
    }
}
