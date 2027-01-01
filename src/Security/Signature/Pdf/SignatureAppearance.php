<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Pdf;

use PdfLib\Content\Image\ImageFactory;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Font\Type1Font;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Security\Signature\SignatureException;
use PdfLib\Security\Signature\SignatureField;
use PdfLib\Writer\IncrementalWriter;

/**
 * Draws the visible part of a signature.
 *
 * Shows the signer, date, reason and location in the largest size that fits,
 * on top of the background image, or the custom content stream if there is one.
 *
 * @internal
 */
final class SignatureAppearance
{
    private const FONT = 'Helv';
    private const IMAGE = 'Img';
    private const MAX_FONT_SIZE = 12.0;
    private const MIN_FONT_SIZE = 4.0;
    private const LINE_HEIGHT = 1.2;
    private const PADDING = 2.0;

    /**
     * Build the form XObject.
     *
     * @param string $signerName UTF-8
     * @param bool $mustEmbedFont Whether the document declares to conform to PDF/A
     *
     * @throws SignatureException if the font cannot show the text or has to be embedded
     */
    public static function build(
        IncrementalWriter $writer,
        SignatureField $field,
        float $width,
        float $height,
        string $signerName,
        \DateTimeInterface $date,
        bool $mustEmbedFont = false,
    ): PdfStream {
        $dictionary = new PdfDictionary();
        $dictionary->set('Type', PdfName::create('XObject'));
        $dictionary->set('Subtype', PdfName::create('Form'));
        $dictionary->set('FormType', PdfNumber::int(1));
        $dictionary->set('BBox', self::numbers(0, 0, $width, $height));
        $resources = new PdfDictionary();
        $dictionary->set('Resources', $resources);

        if ($width <= 0 || $height <= 0) {
            return PdfStream::fromData('', $dictionary);
        }

        $font = $field->getFont();
        $custom = $field->getCustomAppearance();
        $fontReference = null;
        if ($custom === null || $font !== null || preg_match('/\bTf\b/', $custom) === 1) {
            if ($font === null && $mustEmbedFont) {
                throw new SignatureException(
                    'The document conforms to PDF/A, which needs embedded fonts. '
                    . 'Use SignatureField::setFont(), or make the signature invisible.',
                );
            }
            $fontReference = $writer->reserveObject();
            $resources->set('Font', new PdfDictionary([self::FONT => $fontReference]));
        }

        $content = '';
        $imagePath = $field->getBackgroundImage();
        if ($imagePath !== null) {
            [$image, $imageWidth, $imageHeight] = self::addImage($writer, $imagePath);
            $objects = new PdfDictionary();
            $objects->set(self::IMAGE, $image);
            $resources->set('XObject', $objects);

            $scale = min($width / $imageWidth, $height / $imageHeight);
            $content = 'q ' . self::format(
                $imageWidth * $scale,
                0,
                0,
                $imageHeight * $scale,
                ($width - $imageWidth * $scale) / 2,
                ($height - $imageHeight * $scale) / 2,
            ) . ' cm /' . self::IMAGE . " Do Q\n";
        }

        if ($custom === null) {
            $textFont = $font ?? Type1Font::helvetica();
            $paragraphs = self::getText($field, $signerName, $date, $textFont);
            $custom = $content . self::drawText($textFont, $paragraphs, $width, $height);
        }
        $content = $custom;

        if ($fontReference !== null) {
            if ($font === null) {
                $writer->updateObject($fontReference, self::createFont());
            } else {
                $writer->setFont($fontReference, $font);
            }
        }

        return PdfStream::fromData($content, $dictionary);
    }

    /**
     * @return list<string> Paragraphs in UTF-8
     */
    private static function getText(
        SignatureField $field,
        string $signerName,
        \DateTimeInterface $date,
        EmbeddableFont|Type1Font $font,
    ): array {
        $paragraphs = ["Digitally signed by $signerName", 'Date: ' . $date->format('Y-m-d H:i:s P')];
        foreach (['Reason' => $field->getReason(), 'Location' => $field->getLocation()] as $label => $value) {
            if ($value !== null && $value !== '') {
                $paragraphs[] = "$label: $value";
            }
        }

        return array_map(static function (string $text) use ($font): string {
            if (!mb_check_encoding($text, 'UTF-8')) {
                throw new SignatureException('The signature text is not valid UTF-8');
            }
            $text = (string) preg_replace('/[\x00-\x20]+/', ' ', $text);
            foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
                if (!$font->hasCharacter($character)) {
                    throw new SignatureException(
                        "The signature text \"$text\" has characters that {$font->getName()} does not have. "
                        . 'Use SignatureField::setFont() or setCustomAppearance(), or make the signature invisible.',
                    );
                }
            }

            return $text;
        }, $paragraphs);
    }

    /**
     * @param list<string> $paragraphs
     */
    private static function drawText(
        EmbeddableFont|Type1Font $font,
        array $paragraphs,
        float $width,
        float $height,
    ): string {
        $availableWidth = max(1.0, $width - 2 * self::PADDING);
        $availableHeight = $height - 2 * self::PADDING;

        for ($size = self::MAX_FONT_SIZE; ; $size -= 0.5) {
            $lines = [];
            foreach ($paragraphs as $paragraph) {
                array_push($lines, ...self::wrap(
                    $paragraph,
                    static fn(string $text): float => $font->getTextWidth($text, $size),
                    $availableWidth,
                ));
            }
            // At the smallest size the rest is cut off by the bounding box.
            if (count($lines) * $size * self::LINE_HEIGHT <= $availableHeight || $size <= self::MIN_FONT_SIZE) {
                break;
            }
        }

        $content = 'q 0 g BT /' . self::FONT . ' ' . self::format($size) . ' Tf '
            . self::format($size * self::LINE_HEIGHT) . ' TL '
            . self::format(self::PADDING, $height - self::PADDING - $size) . " Td\n";
        foreach ($lines as $line) {
            $content .= '<' . bin2hex($font->encodeText($line)) . "> Tj T*\n";
        }

        return $content . 'ET Q';
    }

    /**
     * Break a paragraph at spaces, and inside words that are too long.
     *
     * @param \Closure(string): float $measure
     *
     * @return list<string>
     */
    private static function wrap(string $text, \Closure $measure, float $width): array
    {
        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            $candidate = $line === '' ? $word : "$line $word";
            if ($measure($candidate) <= $width) {
                $line = $candidate;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = '';
            foreach (mb_str_split($word, 1, 'UTF-8') as $character) {
                if ($line !== '' && $measure($line . $character) > $width) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $character;
            }
        }
        $lines[] = $line;

        return $lines;
    }

    private static function createFont(): PdfDictionary
    {
        $font = new PdfDictionary();
        $font->set('Type', PdfName::create('Font'));
        $font->set('Subtype', PdfName::create('Type1'));
        $font->set('BaseFont', PdfName::create('Helvetica'));
        $font->set('Encoding', PdfName::create('WinAnsiEncoding'));

        return $font;
    }

    /**
     * @return array{PdfReference, int, int} Reference, width and height
     */
    private static function addImage(IncrementalWriter $writer, string $path): array
    {
        $image = ImageFactory::fromFile($path);
        if ($image->getWidth() < 1 || $image->getHeight() < 1) {
            throw new SignatureException('The background image is empty');
        }

        $stream = $image->toPdfStream();
        $mask = $image->createSoftMaskStream();
        if ($mask !== null) {
            $stream->set('SMask', $writer->addObject($mask));
        }

        return [$writer->addObject($stream), $image->getWidth(), $image->getHeight()];
    }

    private static function numbers(float ...$values): PdfArray
    {
        return new PdfArray(array_map(PdfNumber::real(...), array_values($values)));
    }

    private static function format(float ...$values): string
    {
        return implode(' ', array_map(
            static fn(float $value): string => rtrim(rtrim(sprintf('%.4F', $value), '0'), '.'),
            $values,
        ));
    }
}
