<?php

declare(strict_types=1);

namespace PdfLib\Tests\Html;

use PdfLib\Html\HtmlConverter;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Tests\Support\TestOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlImageTest extends TestCase
{
    use QpdfAssertions;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TestOutput::directory('html-images');
        if (!is_dir("$this->directory/base/sub")) {
            mkdir("$this->directory/base/sub", 0700, true);
            file_put_contents("$this->directory/outside.png", self::createPng());
            file_put_contents("$this->directory/base/a.png", self::createPng());
            file_put_contents("$this->directory/base/sub/b c.png", self::createPng());
            file_put_contents("$this->directory/base/bad.png", "\x89PNG\r\n\x1a\nbroken");
            symlink("$this->directory/outside.png", "$this->directory/base/link.png");
            // Same prefix as the base directory
            mkdir("$this->directory/base2");
            file_put_contents("$this->directory/base2/a.png", self::createPng());
        }
    }

    public function testDataUriIsDrawnInItsSize(): void
    {
        $source = 'data:image/png;base64,' . base64_encode(self::createPng());
        $pdf = HtmlConverter::create()->convert("<p>before <img src=\"$source\" width=\"40\"> after</p>");
        $page = $pdf->getPages()[0];

        self::assertCount(1, $page?->getImages() ?? []);
        // 40 px are 30 pt, and the image is twice as wide as high
        self::assertMatchesRegularExpression('/^30\.0000 0\.0000 0\.0000 15\.0000 /m', $page?->getRenderedContent() ?? '');
        self::assertGreaterThan(DrawnText::find($pdf, 'before')->x + 60, DrawnText::find($pdf, 'after')->x);
        self::assertQpdfAccepts($pdf->render());
    }

    public function testLocalAndRemoteImagesAreNotLoadedByDefault(): void
    {
        $file = "$this->directory/base/page.html";
        file_put_contents($file, '<img src="a.png" alt="ALT"><img src="http://127.0.0.1:1/x.png">');
        $converter = HtmlConverter::create();
        $pdf = $converter->convertFile($file);

        self::assertSame([], $pdf->getPages()[0]?->getImages());
        self::assertSame('ALT', DrawnText::readStrings($pdf)[0]);
        self::assertCount(2, $converter->getWarnings());
    }

    public function testImagesInTheConfiguredDirectory(): void
    {
        foreach (['a.png', '/a.png', 'sub/b%20c.png', 'sub/../a.png', 'a.png?v=1'] as $source) {
            self::assertSame(1, $this->countImages($source), $source);
        }
    }

    public function testSetBaseUrlWithDirectory(): void
    {
        $pdf = HtmlConverter::create()->setBaseUrl("$this->directory/base")->convert('<img src="a.png">');

        self::assertCount(1, $pdf->getPages()[0]?->getImages() ?? []);
    }

    #[DataProvider('provideRefusedSources')]
    public function testRefusedSources(string $source): void
    {
        self::assertSame(0, $this->countImages(str_replace('{dir}', $this->directory, $source)));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideRefusedSources(): iterable
    {
        yield ['../outside.png'];
        yield ['sub/../../outside.png'];
        yield ['%2e%2e/outside.png'];
        yield ['../base2/a.png'];
        yield ['link.png'];
        yield ['{dir}/outside.png'];
        yield ['{dir}/base2/a.png'];
        yield ['file://{dir}/base/a.png'];
        yield ['php://filter/resource={dir}/base/a.png'];
        yield ['a.png%00.jpg'];
        yield ['bad.png'];
        yield ['sub'];
        yield ['data:image/png;base64,!!!'];
        yield ['data:,nothing'];
    }

    public function testImageWithTooManyPixelsIsRefused(): void
    {
        // Only the header says 60000 x 60000
        $header = pack('N', 13) . 'IHDR' . pack('NN', 60000, 60000) . "\x08\x02\0\0\0";
        $png = "\x89PNG\r\n\x1a\n" . $header . pack('N', crc32(substr($header, 4)));
        $converter = HtmlConverter::create();
        $converter->convert('<img src="data:image/png;base64,' . base64_encode($png) . '">');

        self::assertStringContainsString('pixels', $converter->getWarnings()[0]);
    }

    public function testSeveralDirectories(): void
    {
        $load = function (string $source, string ...$directories): bool {
            $converter = HtmlConverter::create()->setImageDirectory(...$directories);
            $pdf = $converter->convert("<img src=\"$source\">");
            self::assertSame($converter->getWarnings() === [], $pdf->getPages()[0]?->getImages() !== []);

            return $converter->getWarnings() === [];
        };
        $base = "$this->directory/base";
        $other = "$this->directory/base2";
        if (!is_link("$base/shared")) {
            file_put_contents("$other/only-here.png", self::createPng());
            symlink($other, "$base/shared");
        }

        self::assertTrue($load('only-here.png', $base, $other));
        self::assertTrue($load('/only-here.png', $base, $other));
        self::assertTrue($load("$other/only-here.png", $base, $other));
        self::assertTrue($load('shared/only-here.png', $base, $other));
        self::assertTrue($load("$base/shared/only-here.png", $base, $other));
        self::assertTrue($load("$base/a.png", $base));

        self::assertFalse($load('only-here.png', $base));
        self::assertFalse($load('shared/only-here.png', $base));
        self::assertFalse($load("$base/shared/only-here.png", $base));
        self::assertFalse($load("$other/only-here.png", $base));
        self::assertFalse($load('link.png', $base, $other));
        self::assertFalse($load("$this->directory/outside.png", $base, $other));
        self::assertFalse($load("$base/../outside.png", $base, $other));
    }

    public function testEachImageDirectoryMustExist(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HtmlConverter::create()->setImageDirectory($this->directory, "$this->directory/missing");
    }

    public function testImagesCanBeDisabled(): void
    {
        $pdf = HtmlConverter::create()->setImageDirectory("$this->directory/base")->enableImages(false)->convert('<p>x</p><img src="a.png">');

        self::assertSame([], $pdf->getPages()[0]?->getImages());
    }

    public function testImageFitsThePage(): void
    {
        $source = 'data:image/png;base64,' . base64_encode(self::createPng());
        $pdf = HtmlConverter::create()->convert("<img src=\"$source\" width=\"9999\" height=\"99999\">");

        self::assertSame(1, $pdf->getPageCount());
        preg_match('/^([\d.]+) 0\.0000 0\.0000 ([\d.]+) /m', $pdf->getPages()[0]?->getRenderedContent() ?? '', $match);
        self::assertLessThanOrEqual(495, (float) ($match[1] ?? INF));
        self::assertLessThanOrEqual(742, (float) ($match[2] ?? INF));
    }

    public static function createPng(): string
    {
        $row = "\0" . str_repeat("\xC8\x3C\x1E", 8);
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NN', 8, 4) . "\x08\x02\0\0\0")
            . $chunk('IDAT', (string) gzcompress(str_repeat($row, 4))) . $chunk('IEND', '');
    }

    private function countImages(string $source): int
    {
        $pdf = HtmlConverter::create()->setImageDirectory("$this->directory/base")->convert("<img src=\"$source\">");

        return count($pdf->getPages()[0]?->getImages() ?? []);
    }
}
