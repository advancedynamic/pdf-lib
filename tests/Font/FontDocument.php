<?php

declare(strict_types=1);

namespace PdfLib\Tests\Font;

use PdfLib\Content\ContentStream;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Font\Font;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Writer\PdfWriter;

/**
 * Writes content streams to a minimal PDF, independently of PdfDocument.
 */
final class FontDocument
{
    public static function render(ContentStream ...$contents): string
    {
        $writer = new PdfWriter();
        $pages = $writer->reserveObject();
        /** @var \SplObjectStorage<Font, PdfReference> $references */
        $references = new \SplObjectStorage();
        $kids = new PdfArray();
        foreach ($contents as $content) {
            $fonts = new PdfDictionary();
            foreach ($content->getFonts() as $name => $font) {
                if (!isset($references[$font])) {
                    $references[$font] = $font instanceof EmbeddableFont
                        ? $font->writeTo($writer)
                        : $writer->addObject($font->toDictionary());
                }
                $fonts->set($name, $references[$font]);
            }
            $kids->push($writer->addObject(new PdfDictionary([
                'Type' => PdfName::create('Page'),
                'Parent' => $pages,
                'MediaBox' => PdfArray::fromValues([0, 0, 595, 842]),
                'Resources' => new PdfDictionary(['Font' => $fonts]),
                'Contents' => $writer->addObject(
                    $writer->getStreamWriter()->createContentStream($content->toString()),
                ),
            ])));
        }
        $writer->setObject($pages, new PdfDictionary([
            'Type' => PdfName::create('Pages'),
            'Kids' => $kids,
            'Count' => PdfNumber::int(count($contents)),
        ]));
        $writer->setCatalog(new PdfDictionary(['Type' => PdfName::create('Catalog'), 'Pages' => $pages]));

        return $writer->write();
    }
}
