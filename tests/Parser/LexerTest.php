<?php

declare(strict_types=1);

namespace PdfLib\Tests\Parser;

use PdfLib\Exception\ParseException;
use PdfLib\Parser\Lexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LexerTest extends TestCase
{
    /**
     * @return array<string, array{string, int|float, int}>
     */
    public static function provideNumbers(): array
    {
        return [
            'integer' => ['12 ', 12, 2],
            'negative' => ['-7/', -7, 2],
            'real' => ['+1.50]', 1.5, 5],
            'no integer part' => ['.5', 0.5, 2],
            'no fraction' => ['4.', 4.0, 2],
            'after comment' => ["% 9\n 3", 3, 6],
            'lone sign' => ['- 1', 0, 1],
        ];
    }

    #[DataProvider('provideNumbers')]
    public function testReadsNumbers(string $data, int|float $expected, int $position): void
    {
        $lexer = new Lexer($data);

        self::assertSame($expected, $lexer->readNumber());
        self::assertSame($position, $lexer->getPosition());
    }

    public function testMissingNumberIsAnError(): void
    {
        // Returning 0 without moving on made callers loop forever.
        $this->expectException(ParseException::class);
        (new Lexer('startxref'))->readNumber();
    }

    public function testNegativePositionIsRefused(): void
    {
        $this->expectException(ParseException::class);
        (new Lexer('abc'))->setPosition(-1);
    }

    public function testPositionBehindTheEndMeansEndOfFile(): void
    {
        $lexer = new Lexer('abc');
        $lexer->setPosition(PHP_INT_MAX);

        self::assertTrue($lexer->isEof());
        self::assertNull($lexer->peek());
    }

    public function testReadsNestedStringWithEscapes(): void
    {
        $lexer = new Lexer('(a (b) \) \\\\) /Next');

        self::assertSame('a (b) \) \\\\', $lexer->readLiteralString());
        self::assertSame('Next', $lexer->readName());
    }

    public function testUnterminatedStringsAreErrors(): void
    {
        foreach (['(a (b)', '(a\\', '<41 42'] as $data) {
            $lexer = new Lexer($data);
            try {
                $data[0] === '(' ? $lexer->readLiteralString() : $lexer->readHexString();
                self::fail("No exception for $data");
            } catch (ParseException $e) {
                self::assertStringContainsString('end of file', $e->getMessage());
            }
        }
    }

    public function testKeywordNeedsABoundary(): void
    {
        self::assertTrue((new Lexer('stream<'))->matchKeyword('stream'));
        self::assertTrue((new Lexer('stream'))->matchKeyword('stream'));
        self::assertFalse((new Lexer('streams'))->matchKeyword('stream'));
        self::assertFalse((new Lexer('strea'))->matchKeyword('stream'));
    }

    public function testReadsLinesWithAnyLineEnding(): void
    {
        $lexer = new Lexer("a\r\nb\rc\n\nd");
        $lines = [];
        while (!$lexer->isEof()) {
            $lines[] = $lexer->readLine();
        }

        self::assertSame(['a', 'b', 'c', '', 'd'], $lines);
    }
}
