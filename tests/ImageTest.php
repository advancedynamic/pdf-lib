<?php

declare(strict_types=1);

namespace PdfLib\Tests;

use PdfLib\Content\Image\Image;
use PdfLib\Content\Image\ImageFactory;
use PdfLib\Content\Image\ImageDownloader;
use PHPUnit\Framework\TestCase;
use PdfLib\Tests\Support\TestOutput;

class ImageTest extends TestCase
{
    // Image Tests

    public function testImageFromRawData(): void
    {
        // Create 2x2 RGB image
        $data = str_repeat("\xFF\x00\x00", 4); // 4 red pixels
        $image = Image::fromRawData($data, 2, 2, Image::COLORSPACE_RGB, 8);

        $this->assertSame(2, $image->getWidth());
        $this->assertSame(2, $image->getHeight());
        $this->assertSame(8, $image->getBitsPerComponent());
        $this->assertSame(Image::COLORSPACE_RGB, $image->getColorSpace());
    }

    public function testImageAspectRatio(): void
    {
        $data = str_repeat("\x00", 200 * 100 * 3); // 200x100 RGB
        $image = Image::fromRawData($data, 200, 100, Image::COLORSPACE_RGB, 8);

        $this->assertSame(2.0, $image->getAspectRatio());
    }

    public function testImageColorSpaces(): void
    {
        $this->assertSame('DeviceGray', Image::COLORSPACE_GRAY);
        $this->assertSame('DeviceRGB', Image::COLORSPACE_RGB);
        $this->assertSame('DeviceCMYK', Image::COLORSPACE_CMYK);
    }

    public function testImageFilters(): void
    {
        $this->assertSame('', Image::FILTER_NONE);
        $this->assertSame('FlateDecode', Image::FILTER_FLATE);
        $this->assertSame('DCTDecode', Image::FILTER_DCT);
        $this->assertSame('ASCII85Decode', Image::FILTER_ASCII85);
    }

    public function testImageToPdfStream(): void
    {
        $data = str_repeat("\x80", 10 * 10 * 3);
        $image = Image::fromRawData($data, 10, 10, Image::COLORSPACE_RGB, 8);

        $stream = $image->toPdfStream();

        $dict = $stream->getDictionary();
        $this->assertSame('XObject', $dict->get('Type')->getValue());
        $this->assertSame('Image', $dict->get('Subtype')->getValue());
        $this->assertSame(10, $dict->get('Width')->getValue());
        $this->assertSame(10, $dict->get('Height')->getValue());
        $this->assertSame(8, $dict->get('BitsPerComponent')->getValue());
        $this->assertSame('DeviceRGB', $dict->get('ColorSpace')->getValue());
    }

    public function testImageNoSoftMask(): void
    {
        $data = str_repeat("\x00", 10 * 10 * 3);
        $image = Image::fromRawData($data, 10, 10, Image::COLORSPACE_RGB, 8);

        $this->assertFalse($image->hasSoftMask());
        $this->assertNull($image->getSoftMaskData());
        $this->assertNull($image->createSoftMaskStream());
    }

    public function testImageGrayscale(): void
    {
        $data = str_repeat("\x80", 5 * 5);
        $image = Image::fromRawData($data, 5, 5, Image::COLORSPACE_GRAY, 8);

        $this->assertSame(Image::COLORSPACE_GRAY, $image->getColorSpace());
    }

    // ImageFactory Tests

    public function testImageFactoryDetectJpeg(): void
    {
        // JPEG magic bytes: FF D8 FF
        $jpegHeader = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00";
        $type = ImageFactory::detectImageType($jpegHeader);

        $this->assertSame('jpeg', $type);
    }

    public function testImageFactoryDetectPng(): void
    {
        // PNG magic bytes
        $pngHeader = "\x89PNG\r\n\x1a\n";
        $type = ImageFactory::detectImageType($pngHeader);

        $this->assertSame('png', $type);
    }

    public function testImageFactoryDetectGif(): void
    {
        $gif89a = "GIF89a\x00\x00";
        $type = ImageFactory::detectImageType($gif89a);

        $this->assertSame('gif', $type);

        $gif87a = "GIF87a\x00\x00";
        $type = ImageFactory::detectImageType($gif87a);

        $this->assertSame('gif', $type);
    }

    public function testImageFactoryDetectBmp(): void
    {
        $bmpHeader = "BM\x00\x00\x00\x00\x00\x00";
        $type = ImageFactory::detectImageType($bmpHeader);

        $this->assertSame('bmp', $type);
    }

    public function testImageFactoryDetectTiffLittleEndian(): void
    {
        $tiffLE = "II\x2A\x00\x00\x00\x00\x00";
        $type = ImageFactory::detectImageType($tiffLE);

        $this->assertSame('tiff', $type);
    }

    public function testImageFactoryDetectTiffBigEndian(): void
    {
        $tiffBE = "MM\x00\x2A\x00\x00\x00\x00";
        $type = ImageFactory::detectImageType($tiffBE);

        $this->assertSame('tiff', $type);
    }

    public function testImageFactoryDetectWebP(): void
    {
        $webpHeader = "RIFF\x00\x00\x00\x00WEBP";
        $type = ImageFactory::detectImageType($webpHeader);

        $this->assertSame('webp', $type);
    }

    public function testImageFactoryDetectUnknown(): void
    {
        $unknown = "\x00\x00\x00\x00\x00\x00\x00\x00";
        $type = ImageFactory::detectImageType($unknown);

        $this->assertSame('unknown', $type);
    }

    public function testImageFactoryDetectTooShort(): void
    {
        $short = "\xFF\xD8";
        $type = ImageFactory::detectImageType($short);

        $this->assertSame('unknown', $type);
    }

    public function testImageFactorySupportedFormats(): void
    {
        $formats = ImageFactory::getSupportedFormats();

        $this->assertContains('jpeg', $formats);
        $this->assertContains('jpg', $formats);
        $this->assertContains('png', $formats);
        $this->assertCount(3, $formats);
    }

    public function testImageFactoryFromFileNotFound(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Image file not found');

        ImageFactory::fromFile('/nonexistent/path/to/image.jpg');
    }

    public function testImageFactoryFromStringUnsupported(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported image format');

        // Pass an unsupported format (GIF)
        $gifData = "GIF89a\x01\x00\x01\x00\x00\xFF\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x00;";
        ImageFactory::fromString($gifData);
    }

    public function testImageFactoryPlaceholder(): void
    {
        $image = ImageFactory::placeholder(100, 50, 200, 100, 50);

        $this->assertSame(100, $image->getWidth());
        $this->assertSame(50, $image->getHeight());
        $this->assertSame(Image::COLORSPACE_RGB, $image->getColorSpace());
    }

    public function testImageFactoryPlaceholderDefaultColor(): void
    {
        $image = ImageFactory::placeholder(10, 10);

        $this->assertSame(10, $image->getWidth());
        $this->assertSame(10, $image->getHeight());
    }

    /**
     * Test JPEG filter is set correctly.
     */
    public function testJpegImageFilter(): void
    {
        // Skip if GD extension is not available
        if (!function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD extension not available');
        }

        // Create a small valid JPEG using GD
        $gd = imagecreatetruecolor(2, 2);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 255, 0, 0));

        ob_start();
        imagejpeg($gd, null, 100);
        $jpegData = ob_get_clean();

        $image = Image::fromJpegData($jpegData);

        $this->assertSame(Image::FILTER_DCT, $image->getFilter());
        $this->assertSame(2, $image->getWidth());
        $this->assertSame(2, $image->getHeight());
    }

    /**
     * Test PNG parsing with GD.
     */
    public function testPngImageWithGd(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        // Create a small PNG using GD
        $gd = imagecreatetruecolor(4, 4);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 0, 0, 255));

        ob_start();
        imagepng($gd);
        $pngData = ob_get_clean();

        $image = Image::fromPngData($pngData);

        $this->assertSame(4, $image->getWidth());
        $this->assertSame(4, $image->getHeight());
        $this->assertSame(Image::FILTER_FLATE, $image->getFilter());
    }

    /**
     * Test PNG with alpha channel.
     */
    public function testPngWithAlpha(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        // Create a PNG with transparency
        $gd = imagecreatetruecolor(4, 4);
        imagesavealpha($gd, true);
        imagealphablending($gd, false);

        $transparent = imagecolorallocatealpha($gd, 255, 0, 0, 64);
        imagefill($gd, 0, 0, $transparent);

        ob_start();
        imagepng($gd);
        $pngData = ob_get_clean();

        $image = Image::fromPngData($pngData);

        $this->assertSame(4, $image->getWidth());
        $this->assertSame(4, $image->getHeight());
        $this->assertTrue($image->hasSoftMask());
        $this->assertNotNull($image->getSoftMaskData());
    }

    /**
     * Test ImageFactory::fromGd.
     */
    public function testImageFactoryFromGd(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        $gd = imagecreatetruecolor(8, 8);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 0, 255, 0));

        $image = ImageFactory::fromGd($gd, 'png');

        $this->assertSame(8, $image->getWidth());
        $this->assertSame(8, $image->getHeight());
    }

    /**
     * Test ImageFactory::fromGd with JPEG.
     */
    public function testImageFactoryFromGdJpeg(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        $gd = imagecreatetruecolor(8, 8);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 128, 128, 128));

        $image = ImageFactory::fromGd($gd, 'jpeg');

        $this->assertSame(8, $image->getWidth());
        $this->assertSame(Image::FILTER_DCT, $image->getFilter());
    }

    /**
     * Test ImageFactory::fromGd with unsupported format.
     */
    public function testImageFactoryFromGdUnsupportedFormat(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        $gd = imagecreatetruecolor(2, 2);
        $exception = null;

        try {
            ImageFactory::fromGd($gd, 'bmp');
        } catch (\InvalidArgumentException $e) {
            $exception = $e;
        }


        $this->assertNotNull($exception);
        $this->assertStringContainsString('Unsupported GD format', $exception->getMessage());
    }

    public function testImageGetData(): void
    {
        $originalData = str_repeat("\xFF", 4 * 4 * 3);
        $image = Image::fromRawData($originalData, 4, 4, Image::COLORSPACE_RGB, 8);

        $data = $image->getData();
        $this->assertNotEmpty($data);
    }

    public function testImageGetFilter(): void
    {
        $data = str_repeat("\x00", 4 * 4 * 3);
        $image = Image::fromRawData($data, 4, 4, Image::COLORSPACE_RGB, 8);

        // Raw data has no filter
        $this->assertSame(Image::FILTER_NONE, $image->getFilter());
    }

    // ===== Integration Tests - PDF Output =====

    /**
     * Ensure target directory exists.
     */
    private function ensureTargetDirectory(): string
    {
        $targetDir = TestOutput::directory('image');
        return $targetDir;
    }

    /**
     * Test creating a PDF with a raw RGB image.
     */
    public function testPdfWithRawImage(): void
    {
        $targetDir = $this->ensureTargetDirectory();

        // Create a 100x100 gradient image
        $width = 100;
        $height = 100;
        $data = '';
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $r = (int)(255 * $x / $width);
                $g = (int)(255 * $y / $height);
                $b = 128;
                $data .= chr($r) . chr($g) . chr($b);
            }
        }

        $image = Image::fromRawData($data, $width, $height, Image::COLORSPACE_RGB, 8);

        $doc = new \PdfLib\Document\PdfDocument();
        $page = new \PdfLib\Page\Page(\PdfLib\Page\PageSize::a4());
        $page->drawImage($image, 50, 700, 200, 200);
        $page->addText('Raw RGB Image Test', 50, 650);
        $doc->addPageObject($page);

        $outputPath = $targetDir . '/image_raw_rgb.pdf';
        $doc->save($outputPath);

        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));

        // Verify PDF header
        $content = file_get_contents($outputPath);
        $this->assertStringStartsWith('%PDF-', $content);
    }

    /**
     * Test creating a PDF with a placeholder image.
     */
    public function testPdfWithPlaceholderImage(): void
    {
        $targetDir = $this->ensureTargetDirectory();

        // Create placeholder images with different colors
        $redImage = ImageFactory::placeholder(150, 100, 255, 0, 0);
        $greenImage = ImageFactory::placeholder(150, 100, 0, 255, 0);
        $blueImage = ImageFactory::placeholder(150, 100, 0, 0, 255);

        $doc = new \PdfLib\Document\PdfDocument();
        $page = new \PdfLib\Page\Page(\PdfLib\Page\PageSize::a4());

        $page->addText('Placeholder Images Test', 50, 800);
        $page->drawImage($redImage, 50, 650, 150, 100);
        $page->addText('Red', 50, 630);

        $page->drawImage($greenImage, 220, 650, 150, 100);
        $page->addText('Green', 220, 630);

        $page->drawImage($blueImage, 390, 650, 150, 100);
        $page->addText('Blue', 390, 630);

        $doc->addPageObject($page);

        $outputPath = $targetDir . '/image_placeholders.pdf';
        $doc->save($outputPath);

        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    /**
     * Test creating a PDF with a JPEG image from GD.
     */
    public function testPdfWithJpegFromGd(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        $targetDir = $this->ensureTargetDirectory();

        // Create a colorful image with GD
        $gd = imagecreatetruecolor(200, 150);

        // Draw a gradient background
        for ($x = 0; $x < 200; $x++) {
            $color = imagecolorallocate($gd, $x, 100, 255 - $x);
            imageline($gd, $x, 0, $x, 150, $color);
        }

        // Draw some shapes
        $white = imagecolorallocate($gd, 255, 255, 255);
        imagefilledellipse($gd, 100, 75, 80, 60, $white);

        $black = imagecolorallocate($gd, 0, 0, 0);
        imagerectangle($gd, 20, 20, 180, 130, $black);

        $image = ImageFactory::fromGd($gd, 'jpeg');

        $doc = new \PdfLib\Document\PdfDocument();
        $page = new \PdfLib\Page\Page(\PdfLib\Page\PageSize::a4());

        $page->addText('JPEG Image from GD Test', 50, 800);
        $page->drawImage($image, 50, 600, 300, 225);

        $doc->addPageObject($page);

        $outputPath = $targetDir . '/image_jpeg_gd.pdf';
        $doc->save($outputPath);

        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    /**
     * Test creating a PDF with a PNG image from GD.
     */
    public function testPdfWithPngFromGd(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        $targetDir = $this->ensureTargetDirectory();

        // Create PNG with transparency
        $gd = imagecreatetruecolor(200, 200);
        imagesavealpha($gd, true);
        imagealphablending($gd, false);

        // Fill with transparent background
        $transparent = imagecolorallocatealpha($gd, 0, 0, 0, 127);
        imagefill($gd, 0, 0, $transparent);

        // Draw a semi-transparent red circle
        $red = imagecolorallocatealpha($gd, 255, 0, 0, 50);
        imagefilledellipse($gd, 100, 100, 150, 150, $red);

        // Draw a semi-transparent blue circle overlapping
        $blue = imagecolorallocatealpha($gd, 0, 0, 255, 50);
        imagefilledellipse($gd, 130, 100, 150, 150, $blue);

        $image = ImageFactory::fromGd($gd, 'png');

        $doc = new \PdfLib\Document\PdfDocument();
        $page = new \PdfLib\Page\Page(\PdfLib\Page\PageSize::a4());

        $page->addText('PNG Image with Alpha from GD Test', 50, 800);
        $page->drawImage($image, 50, 550, 200, 200);

        $doc->addPageObject($page);

        $outputPath = $targetDir . '/image_png_alpha_gd.pdf';
        $doc->save($outputPath);

        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    /**
     * Test creating a PDF with grayscale image.
     */
    public function testPdfWithGrayscaleImage(): void
    {
        $targetDir = $this->ensureTargetDirectory();

        // Create a grayscale gradient
        $width = 256;
        $height = 50;
        $data = '';
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $data .= chr($x); // 0-255 grayscale gradient
            }
        }

        $image = Image::fromRawData($data, $width, $height, Image::COLORSPACE_GRAY, 8);

        $doc = new \PdfLib\Document\PdfDocument();
        $page = new \PdfLib\Page\Page(\PdfLib\Page\PageSize::a4());

        $page->addText('Grayscale Image Test', 50, 800);
        $page->drawImage($image, 50, 700, 512, 100);
        $page->addText('0 (black)', 50, 680);
        $page->addText('255 (white)', 500, 680);

        $doc->addPageObject($page);

        $outputPath = $targetDir . '/image_grayscale.pdf';
        $doc->save($outputPath);

        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    /**
     * Test creating a PDF with multiple images on same page.
     */
    public function testPdfWithMultipleImages(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not available');
        }

        $targetDir = $this->ensureTargetDirectory();

        // Create several different images
        $images = [];
        $colors = [
            ['r' => 255, 'g' => 100, 'b' => 100, 'name' => 'Coral'],
            ['r' => 100, 'g' => 255, 'b' => 100, 'name' => 'Lime'],
            ['r' => 100, 'g' => 100, 'b' => 255, 'name' => 'Sky'],
            ['r' => 255, 'g' => 255, 'b' => 100, 'name' => 'Yellow'],
            ['r' => 255, 'g' => 100, 'b' => 255, 'name' => 'Pink'],
            ['r' => 100, 'g' => 255, 'b' => 255, 'name' => 'Cyan'],
        ];

        foreach ($colors as $color) {
            $gd = imagecreatetruecolor(80, 80);
            $bgColor = imagecolorallocate($gd, $color['r'], $color['g'], $color['b']);
            imagefill($gd, 0, 0, $bgColor);

            // Add a border
            $borderColor = imagecolorallocate($gd, 0, 0, 0);
            imagerectangle($gd, 0, 0, 79, 79, $borderColor);

            $images[] = [
                'image' => ImageFactory::fromGd($gd, 'png'),
                'name' => $color['name']
            ];
        }

        $doc = new \PdfLib\Document\PdfDocument();
        $page = new \PdfLib\Page\Page(\PdfLib\Page\PageSize::a4());

        $page->addText('Multiple Images Test', 50, 800);

        $x = 50;
        $y = 700;
        $col = 0;
        foreach ($images as $item) {
            $page->drawImage($item['image'], $x, $y, 80, 80);
            $page->addText($item['name'], $x, $y - 15);

            $x += 100;
            $col++;
            if ($col >= 5) {
                $col = 0;
                $x = 50;
                $y -= 120;
            }
        }

        $doc->addPageObject($page);

        $outputPath = $targetDir . '/image_multiple.pdf';
        $doc->save($outputPath);

        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    /**
     * Test creating a PDF with image scaling (aspect ratio).
     */
    public function testPdfWithImageScaling(): void
    {
        $targetDir = $this->ensureTargetDirectory();

        // Create a wide image (300x100)
        $width = 300;
        $height = 100;
        $data = '';
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                // Create a checkerboard pattern
                $isWhite = (intdiv($x, 20) + intdiv($y, 20)) % 2 === 0;
                $val = $isWhite ? 255 : 0;
                $data .= chr($val) . chr($val) . chr($val);
            }
        }

        $image = Image::fromRawData($data, $width, $height, Image::COLORSPACE_RGB, 8);

        $doc = new \PdfLib\Document\PdfDocument();
        $page = new \PdfLib\Page\Page(\PdfLib\Page\PageSize::a4());

        $page->addText('Image Scaling Test', 50, 800);

        // Original size
        $page->addText('Original (300x100):', 50, 750);
        $page->drawImage($image, 50, 640, 300, 100);

        // Scaled down maintaining aspect
        $page->addText('Scaled (150x50):', 50, 620);
        $page->drawImage($image, 50, 560, 150, 50);

        // Stretched
        $page->addText('Stretched (200x200):', 50, 530);
        $page->drawImage($image, 50, 320, 200, 200);

        $doc->addPageObject($page);

        $outputPath = $targetDir . '/image_scaling.pdf';
        $doc->save($outputPath);

        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    // ===== PNG conversion =====

    /**
     * @dataProvider providePngFormats
     */
    public function testPngFormats(
        string $png,
        string $colorSpace,
        int $bits,
        string $colors,
        ?string $alpha,
        int $alphaBits = 8,
    ): void {
        $image = Image::fromPngData($png);

        $this->assertSame($colorSpace, $image->getColorSpace());
        $this->assertSame($bits, $image->getBitsPerComponent());
        $this->assertSame(bin2hex($colors), bin2hex((string) gzuncompress($image->getData())));
        $mask = $image->getSoftMaskData();
        $this->assertSame($alpha === null, $mask === null);
        if ($mask !== null) {
            $this->assertSame(bin2hex((string) $alpha), bin2hex((string) gzuncompress($mask)));
            $this->assertSame($alphaBits, $image->createSoftMaskStream()?->get('BitsPerComponent')?->getValue());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: string, 4: string|null, 5?: int}>
     */
    public static function providePngFormats(): iterable
    {
        $gray = Image::COLORSPACE_GRAY;
        $rgb = Image::COLORSPACE_RGB;
        $red = "\xFF\0\0";
        $green = "\0\xFF\0";
        $palette = self::pngChunk('PLTE', $red . $green);

        yield 'palette, 1 bit' => [
            self::png(10, 1, 1, 3, "\0\x55\x40", $palette), $rgb, 8, str_repeat($red . $green, 5), null,
        ];
        yield 'palette, 2 bits' => [self::png(3, 1, 2, 3, "\0\x14", $palette), $rgb, 8, $red . $green . $green, null];
        yield 'palette, 4 bits' => [self::png(3, 1, 4, 3, "\0\x01\x10", $palette), $rgb, 8, $red . $green . $green, null];
        yield 'palette, index out of range' => [self::png(2, 1, 8, 3, "\0\x01\xFF", $palette), $rgb, 8, "$green\0\0\0", null];
        yield 'palette with transparency' => [
            self::png(2, 1, 8, 3, "\0\0\x01", $palette . self::pngChunk('tRNS', "\x40")), $rgb, 8, $red . $green, "\x40\xFF",
        ];
        yield 'gray, 1 bit' => [self::png(10, 2, 1, 0, "\0\x55\x40\0\xAA\x80"), $gray, 1, "\x55\x40\xAA\x80", null];
        yield 'gray, 4 bits, transparent color' => [
            self::png(3, 1, 4, 0, "\0\x12\x10", self::pngChunk('tRNS', "\0\x01")), $gray, 4, "\x12\x10", "\0\xFF\0",
        ];
        yield 'RGB, transparent color' => [
            self::png(2, 1, 8, 2, "\0\x01\x02\x03\x01\x02\x04", self::pngChunk('tRNS', "\0\x01\0\x02\0\x03")),
            $rgb, 8, "\x01\x02\x03\x01\x02\x04", "\0\xFF",
        ];
        yield 'gray and alpha, 8 bits' => [self::png(2, 1, 8, 4, "\0\x10\x20\x30\x40"), $gray, 8, "\x10\x30", "\x20\x40"];
        yield 'RGB and alpha, 8 bits' => [
            self::png(2, 1, 8, 6, "\0\x01\x02\x03\x04\x05\x06\x07\x08"), $rgb, 8, "\x01\x02\x03\x05\x06\x07", "\x04\x08",
        ];
        yield 'RGB and alpha, 16 bits' => [
            self::png(1, 1, 16, 6, "\0\x11\x12\x21\x22\x31\x32\x41\x42"),
            $rgb, 16, "\x11\x12\x21\x22\x31\x32", "\x41\x42", 16,
        ];
        yield 'Paeth filter with three channels' => [
            self::png(2, 4, 8, 2, "\0\x0A\x14\x1E\x28\x32\x3C" . "\x04\x01\x01\x01\x01\x01\x01"
                . "\x04\x64\x64\x64\x01\x01\x01" . "\x04\xFF\xFF\xFF\x01\x01\x01"),
            $rgb, 8, "\x0A\x14\x1E\x28\x32\x3C" . "\x0B\x15\x1F\x29\x33\x3D"
                . "\x6F\x79\x83\x70\x7A\x84" . "\x6E\x78\x82\x70\x7A\x84", null,
        ];
        yield 'all filters' => [
            self::png(2, 6, 8, 0, "\0\x0A\x14\x01\x0A\x0A\x02\x01\x01\x03\x05\x05\x04\x01\x01\x00\xFF\x01"),
            $gray, 8, "\x0A\x14\x0A\x14\x0B\x15\x0A\x14\x0B\x15\xFF\x01", null,
        ];
    }

    /**
     * @dataProvider provideBrokenPngs
     */
    public function testRejectsBrokenPngs(string $png, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Image::fromPngData($png);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBrokenPngs(): iterable
    {
        $valid = self::png(1, 1, 8, 0, "\0\0");

        yield 'no data' => ['', 'Invalid PNG'];
        yield 'signature only' => [substr($valid, 0, 8), 'truncated'];
        yield 'no end' => [substr($valid, 0, -12), 'truncated'];
        yield 'huge chunk' => [substr($valid, 0, 8) . "\xFF\xFF\xFF\xFFIHDR" . str_repeat("\0", 20), 'truncated'];
        yield 'short header' => [substr($valid, 0, 8) . self::pngChunk('IHDR', 'abc'), 'header'];
        yield 'no header' => [substr($valid, 0, 8) . self::pngChunk('IDAT', 'abc'), 'header'];
        yield 'huge width' => [self::png(0x7FFFFFFF, 1, 8, 2, "\0\0"), 'too large'];
        yield 'huge height' => [self::png(1, 20_000_000, 8, 0, "\0\0"), 'too large'];
        yield 'huge area' => [self::png(65535, 65535, 1, 0, "\0\0"), 'too large'];
        yield 'huge rows' => [self::png(9000, 9000, 16, 6, "\0\0"), 'too large'];
        yield 'no pixels declared' => [self::png(0, 1, 8, 0, "\0"), 'Invalid image dimensions'];
        yield 'color type' => [self::png(1, 1, 8, 5, "\0\0"), 'color type'];
        yield 'bit depth' => [self::png(1, 1, 3, 0, "\0\0"), 'bit depth'];
        yield 'bit depth of RGB' => [self::png(1, 1, 4, 2, "\0\0\0"), 'bit depth'];
        yield 'missing row' => [self::png(1, 3, 8, 0, "\0\0\0\0"), 'fewer pixels'];
        yield 'short row' => [self::png(2, 1, 8, 0, "\0\0"), 'fewer pixels'];
        yield 'additional row' => [self::png(1, 1, 8, 0, "\0\0\0"), 'more pixels'];
        yield 'filter type' => [self::png(1, 1, 8, 0, "\x05\0"), 'filter type'];
        yield 'no palette' => [self::png(1, 1, 8, 3, "\0\0"), 'palette'];
        yield 'short palette' => [self::png(1, 1, 8, 3, "\0\0", self::pngChunk('PLTE', 'ab')), 'palette'];
        yield 'transparency' => [self::png(1, 1, 8, 2, "\0\0\0\0", self::pngChunk('tRNS', 'a')), 'transparency'];
        yield 'unknown critical chunk' => [self::png(1, 1, 8, 0, "\0\0", self::pngChunk('ABCD', '')), 'critical'];
        yield 'damaged compression' => [
            substr($valid, 0, 33) . self::pngChunk('IDAT', 'garbage') . self::pngChunk('IEND', ''), 'decompress',
        ];
    }

    /**
     * 300 MB of data behind a header that declares a single pixel.
     */
    public function testPngBombUsesLittleMemory(): void
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        $this->assertNotFalse($deflate);
        $data = '';
        $zeros = str_repeat("\0", 1 << 20);
        for ($i = 0; $i < 300; $i++) {
            $data .= deflate_add($deflate, $zeros, ZLIB_NO_FLUSH);
        }
        $data .= deflate_add($deflate, '', ZLIB_FINISH);
        $valid = self::png(1, 1, 8, 0, "\0\0");
        $bomb = substr($valid, 0, 33) . self::pngChunk('IDAT', $data) . self::pngChunk('IEND', '');

        $before = memory_get_usage();
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        try {
            Image::fromPngData($bomb);
            $this->fail('The image was accepted');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('more pixels', $exception->getMessage());
        }
        if (function_exists('memory_reset_peak_usage')) {
            $this->assertLessThan(32 << 20, memory_get_peak_usage() - $before);
        }
    }

    // ===== JPEG header =====

    public function testJpegHeaderVariants(): void
    {
        $fillBytes = "\xFF\xD8\xFF\xE0\0\x04aa\xFF\xFF\xFF" . substr(self::jpegFrame(3, 7, 1), 1);
        $image = ImageFactory::fromString($fillBytes);
        $this->assertSame([3, 7, 'DeviceGray'], [$image->getWidth(), $image->getHeight(), $image->getColorSpace()]);

        // Only files of Adobe applications store inverted CMYK values.
        $plain = Image::fromJpegData("\xFF\xD8" . self::jpegFrame(1, 1, 4));
        $this->assertNull($plain->toPdfStream()->get('Decode'));
        $adobe = Image::fromJpegData("\xFF\xD8\xFF\xEE\0\x0EAdobe\0\x64\0\0\0\0\0" . self::jpegFrame(1, 1, 4));
        $this->assertNotNull($adobe->toPdfStream()->get('Decode'));
    }

    /**
     * @dataProvider provideBrokenJpegs
     */
    public function testRejectsBrokenJpegs(string $jpeg, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Image::fromJpegData($jpeg);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBrokenJpegs(): iterable
    {
        yield 'start only' => ["\xFF\xD8", 'header'];
        yield 'marker only' => ["\xFF\xD8\xFF", 'header'];
        yield 'fill bytes only' => ["\xFF\xD8" . str_repeat("\xFF", 50), 'header'];
        yield 'zero dimensions' => ["\xFF\xD8" . self::jpegFrame(0, 0, 1), 'dimensions'];
        yield 'segment too long' => ["\xFF\xD8\xFF\xE0\xFF\xFFabc", 'exceeds'];
        yield 'segment too short' => ["\xFF\xD8\xFF\xE0\0\0abc", 'exceeds'];
        yield 'truncated frame' => ["\xFF\xD8\xFF\xC0\0\x05\x08\0\x01", 'truncated'];
        yield 'missing components' => ["\xFF\xD8\xFF\xC0\0\x08\x08\0\x01\0\x01\x03", 'truncated'];
        yield 'two components' => ["\xFF\xD8" . self::jpegFrame(1, 1, 2), 'components'];
        yield '12 bits' => ["\xFF\xD8" . self::jpegFrame(1, 1, 1, "\x0C"), 'precision'];
        yield 'lossless' => ["\xFF\xD8" . self::jpegFrame(1, 1, 1, "\x08", "\xC3"), 'Lossless'];
        yield 'no marker' => ["\xFF\xD8abcdef", 'marker'];
        yield 'pixels before the frame' => ["\xFF\xD8\xFF\xDA\0\x02" . self::jpegFrame(1, 1, 1), 'header'];
    }

    // ===== Raw data and sources =====

    public function testRawDataMustMatchTheDimensions(): void
    {
        $this->assertSame(10, Image::fromRawData("\0\0\0\0", 10, 2, Image::COLORSPACE_GRAY, 1)->getWidth());

        $invalid = [
            ["\0", 2, 1, Image::COLORSPACE_GRAY, 8],
            ['', 0, 0, Image::COLORSPACE_GRAY, 8],
            ['', -1, -1, Image::COLORSPACE_GRAY, 8],
            ["\0", 1, 1, 'Nonsense', 8],
            ["\0", 1, 1, Image::COLORSPACE_GRAY, 7],
        ];
        foreach ($invalid as $arguments) {
            try {
                Image::fromRawData(...$arguments);
                $this->fail('Data was accepted');
            } catch (\InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testPlaceholderChecksTheSizeFirst(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ImageFactory::placeholder(1_000_000, 1_000_000);
    }

    public function testFilesCannotBeStreamWrappers(): void
    {
        $data = 'data:image/png;base64,' . base64_encode(self::png(1, 1, 8, 0, "\0\0"));
        foreach ([$data, 'http://127.0.0.1:9/x.png', 'php://stdin', 'file:///etc/hosts', __DIR__] as $path) {
            $this->assertFalse(ImageFactory::isSupported($path));
            foreach ([ImageFactory::fromFile(...), ImageFactory::png(...), ImageFactory::jpeg(...)] as $load) {
                try {
                    $load($path);
                    $this->fail("Path was accepted: $path");
                } catch (\InvalidArgumentException $exception) {
                    $this->assertStringContainsString('not found', $exception->getMessage());
                }
            }
        }
    }

    /**
     * @dataProvider provideForbiddenUrls
     */
    public function testForbiddenUrlsAreNotRequested(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/must be|public|credentials/');

        ImageFactory::fromUrl($url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideForbiddenUrls(): iterable
    {
        $urls = [
            'file:///etc/hosts', '/etc/hosts', 'data:;base64,AAAA', 'php://filter/resource=/etc/hosts',
            'ftp://example.com/a.png', 'http:///a.png', "http://example.com/\r\nX: y", 'http://user:pass@example.com/a.png',
            'http://127.0.0.1/a.png', 'http://10.1.2.3/a.png', 'http://192.168.1.1/a.png', 'http://172.20.0.1/a.png',
            'http://169.254.169.254/latest/meta-data/', 'http://0.0.0.0/a.png', 'http://100.64.0.1/a.png',
            'https://[::1]/a.png', 'http://[::ffff:127.0.0.1]/a.png', 'http://[fe80::1]/a.png', 'http://[fd00::1]/a.png',
            'http://[2002:7f00:1::]/a.png',
        ];
        foreach ($urls as $url) {
            yield addcslashes($url, "\r\n") => [$url];
        }
    }

    public function testPublicAddresses(): void
    {
        $this->assertTrue(ImageDownloader::isPublicAddress('93.184.216.34'));
        $this->assertTrue(ImageDownloader::isPublicAddress('172.32.0.1'));
        $this->assertTrue(ImageDownloader::isPublicAddress('2606:2800:220:1::1'));
        $this->assertFalse(ImageDownloader::isPublicAddress('localhost'));
    }

    private static function png(int $width, int $height, int $bits, int $type, string $rows, string $chunks = ''): string
    {
        return "\x89PNG\r\n\x1A\n"
            . self::pngChunk('IHDR', pack('NNCCCCC', $width, $height, $bits, $type, 0, 0, 0))
            . $chunks
            . self::pngChunk('IDAT', (string) gzcompress($rows))
            . self::pngChunk('IEND', '');
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private static function jpegFrame(
        int $width,
        int $height,
        int $components,
        string $precision = "\x08",
        string $marker = "\xC0",
    ): string {
        return "\xFF" . $marker . pack('n', 8 + 3 * $components) . $precision
            . pack('nnC', $height, $width, $components) . str_repeat("\x01\x11\0", $components);
    }
}
