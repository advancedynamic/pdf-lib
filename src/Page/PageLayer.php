<?php

declare(strict_types=1);

namespace PdfLib\Page;

use PdfLib\Content\ContentStream;
use PdfLib\Content\Image\Image;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Font\Font;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;

/**
 * Content drawn on a page together with the resources that it uses.
 *
 * @internal
 */
final class PageLayer
{
    private ContentStream $stream;

    /**
     * Fonts that are not registered with the content stream itself.
     *
     * @var array<string, Font>
     */
    private array $fonts = [];

    /** @var array<string, PdfDictionary> */
    private array $graphicsStates = [];

    public function __construct()
    {
        $this->stream = new ContentStream();
    }

    public function getStream(): ContentStream
    {
        return $this->stream;
    }

    /**
     * Get the fonts by the resource names used in the content.
     *
     * @return array<string, Font>
     */
    public function getFonts(): array
    {
        return $this->stream->getFonts() + $this->fonts;
    }

    /**
     * Get the images by the resource names used in the content.
     *
     * @return array<string, Image>
     */
    public function getImages(): array
    {
        return array_filter(
            $this->stream->getImages(),
            static fn(mixed $image): bool => $image instanceof Image,
        );
    }

    /**
     * Get the graphics states by the resource names used in the content.
     *
     * @return array<string, PdfDictionary>
     */
    public function getGraphicsStates(): array
    {
        return $this->graphicsStates;
    }

    /**
     * Get the resource name of a graphics state with the given opacity.
     */
    public function registerOpacity(float $opacity): string
    {
        $name = 'GS' . (int) round($opacity * 1000);

        $this->graphicsStates[$name] ??= PdfDictionary::fromValues([
            'Type' => PdfName::create('ExtGState'),
            'ca' => PdfNumber::real(round($opacity, 3)),
            'CA' => PdfNumber::real(round($opacity, 3)),
        ]);

        return $name;
    }

    /**
     * Append content that uses resource names of its own.
     *
     * A canvas counts its fonts from F1 just like this layer, so its names are
     * replaced with names that are not used here.
     */
    public function append(ContentStream $content): void
    {
        $names = ['Font' => [], 'XObject' => []];

        foreach ($content->getFonts() as $name => $font) {
            $names['Font'][$name] = $this->registerForeignFont($font);
        }
        foreach ($content->getImages() as $name => $image) {
            $names['XObject'][$name] = $this->stream->registerImage($image);
        }

        $this->stream->raw(ContentScanner::isolate(ContentScanner::renameResources($content->toString(), $names)));
    }

    private function registerForeignFont(Font $font): string
    {
        foreach ($this->fonts as $name => $known) {
            $isInterchangeable = !$font instanceof EmbeddableFont && !$known instanceof EmbeddableFont
                && $known->getName() === $font->getName();
            if ($known === $font || $isInterchangeable) {
                return $name;
            }
        }

        $name = 'CF' . (count($this->fonts) + 1);
        $this->fonts[$name] = $font;

        return $name;
    }
}
