<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Color\RgbColor;
use PdfLib\Content\Image\Image;
use PdfLib\Content\Text\TextStyle;
use PdfLib\Document\PdfDocument;
use PdfLib\Page\Page;
use PdfLib\Page\PageSize;

/**
 * Draws laid out pages.
 *
 * @internal
 */
final class LayoutRenderer
{
    /**
     * @param string|null $baseUrl URL for relative links; without it they cannot be clicked
     */
    public function __construct(
        private readonly FontResolver $fonts,
        private readonly bool $addsLinks = false,
        private readonly ?string $baseUrl = null,
    ) {}

    /**
     * @param array<LayoutPage> $pages
     */
    public function render(array $pages, PageSize $pageSize): PdfDocument
    {
        $pdf = PdfDocument::create();

        foreach ($pages as $layoutPage) {
            $page = new Page($pageSize);
            foreach ($layoutPage->getElements() as $element) {
                $this->renderElement($page, $element);
                if ($this->addsLinks) {
                    $this->addLink($page, $element);
                }
            }
            $pdf->addPageObject($page);
        }

        return $pdf;
    }

    public function renderElement(Page $page, LayoutElement $element): void
    {
        switch ($element->getType()) {
            case 'text':
                $this->renderText($page, $element);
                break;

            case 'image':
                $image = $element->getExtraValue('image');
                if ($image instanceof Image && $element->getWidth() > 0 && $element->getHeight() > 0) {
                    $page->drawImage($image, $element->getX(), $element->getY(), $element->getWidth(), $element->getHeight());
                }
                break;

            case 'line':
                $page->addLine(
                    $element->getX(),
                    $element->getY(),
                    $element->getX() + $element->getWidth(),
                    $element->getY(),
                    ['color' => $element->getColor() ?? [0, 0, 0], 'lineWidth' => $element->getLineWidth()],
                );
                break;

            case 'rectangle':
                $this->renderRectangle($page, $element);
                break;
        }
    }

    /**
     * Make an element clickable, if it links to a page or an address.
     */
    private function addLink(Page $page, LayoutElement $element): void
    {
        $uri = $element->getExtraValue('href');
        if (!is_string($uri) || $element->getWidth() <= 0 || $element->getHeight() <= 0) {
            return;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $uri) !== 1) {
            if ($this->baseUrl === null || str_starts_with($uri, '#')) {
                return;
            }
            $uri = HttpFetcher::resolveUrl($this->baseUrl, $uri);
        }

        $uri = (string) preg_replace_callback(
            '/[^!-~]/',
            static fn(array $match): string => rawurlencode($match[0]),
            $uri,
        );
        // Documents may come from anywhere, so schemes that open files or run code are left out.
        if (preg_match('/^(?:https?|mailto|tel):./i', $uri) === 1) {
            $descent = $element->getType() === 'text' ? $element->getHeight() * 0.25 : 0.0;
            $page->addLink(
                $element->getX(),
                $element->getY() - $descent,
                $element->getWidth(),
                $element->getHeight() + $descent,
                $uri,
            );
        }
    }

    private function renderText(Page $page, LayoutElement $element): void
    {
        $font = $this->fonts->resolve($element->getFontFamily(), $element->isBold(), $element->isItalic());
        $style = new TextStyle($font, $element->getFontSize());

        $color = $element->getColor();
        if ($color !== null) {
            $color = new RgbColor($color[0], $color[1], $color[2]);
            $style = $style->withColor($color);
        }
        if ($element->isUnderline()) {
            $style = $style->withUnderline(true, $color);
        }
        if ($element->isStrikethrough()) {
            $style = $style->withStrikethrough(true, $color);
        }

        $page->addText($element->getContent(), $element->getX(), $element->getY(), $style);
    }

    private function renderRectangle(Page $page, LayoutElement $element): void
    {
        $background = $element->getBackgroundColor();
        $border = $element->getBorderColor();
        if ($background === null && $border === null) {
            return;
        }

        $options = ['fill' => $background !== null, 'stroke' => $border !== null, 'lineWidth' => $element->getLineWidth()];
        if ($background !== null) {
            $options['fillColor'] = $background;
        }
        if ($border !== null) {
            $options['strokeColor'] = $border;
        }

        $page->addRectangle($element->getX(), $element->getY(), $element->getWidth(), $element->getHeight(), $options);
    }
}
