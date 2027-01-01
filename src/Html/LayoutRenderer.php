<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Content\ContentStream;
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
        $transform = $element->getTransform();
        $clip = $element->getExtraValue('clip');
        if ($element->getOpacity() >= 1 && $transform === null && !is_array($clip)) {
            $this->drawElement($page, $element);
            return;
        }

        $stream = $page->getContentStream();
        $stream->saveState();
        if ($element->getOpacity() < 1) {
            $page->applyOpacity($element->getOpacity());
        }
        if ($transform !== null) {
            $stream->transform(...Transform::moveTo($transform, $element->getX(), $element->getY()));
        }
        if (is_array($clip)) {
            [$x, $y, $width, $height, $radii] = $clip;
            self::addRoundedPath($stream, $element->getX() + $x, $element->getY() + $y, $width, $height, $radii);
            $stream->clip()->endPath();
        }
        $this->drawElement($page, $element);
        $stream->restoreState();
    }

    /**
     * Add a rectangle with round corners to the current path.
     *
     * @param list<float> $radii Radii from the upper left corner, clockwise
     */
    private static function addRoundedPath(ContentStream $stream, float $x, float $y, float $width, float $height, array $radii): void
    {
        [$upperLeft, $upperRight, $lowerRight, $lowerLeft] = $radii;
        $right = $x + $width;
        $top = $y + $height;
        // Distance of the control points from a corner, for a curve close to a circle
        $k = 1 - 0.5523;

        $stream->moveTo($x + $upperLeft, $top)
            ->lineTo($right - $upperRight, $top)
            ->curveTo($right - $k * $upperRight, $top, $right, $top - $k * $upperRight, $right, $top - $upperRight)
            ->lineTo($right, $y + $lowerRight)
            ->curveTo($right, $y + $k * $lowerRight, $right - $k * $lowerRight, $y, $right - $lowerRight, $y)
            ->lineTo($x + $lowerLeft, $y)
            ->curveTo($x + $k * $lowerLeft, $y, $x, $y + $k * $lowerLeft, $x, $y + $lowerLeft)
            ->lineTo($x, $top - $upperLeft)
            ->curveTo($x, $top - $k * $upperLeft, $x + $k * $upperLeft, $top, $x + $upperLeft, $top)
            ->closePath();
    }

    private function drawElement(Page $page, LayoutElement $element): void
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
            [$x, $y, $width, $height] = self::getArea($element, $descent);
            if ($width > 0 && $height > 0) {
                $page->addLink($x, $y, $width, $height, $uri);
            }
        }
    }

    /**
     * Get the rectangle around an element after its transformations.
     *
     * @return array{float, float, float, float}
     */
    private static function getArea(LayoutElement $element, float $descent): array
    {
        $left = $element->getX();
        $bottom = $element->getY() - $descent;
        $right = $left + $element->getWidth();
        $top = $element->getY() + $element->getHeight();
        $corners = [[$left, $bottom], [$right, $bottom], [$right, $top], [$left, $top]];
        $transform = $element->getTransform();
        if ($transform !== null) {
            [$a, $b, $c, $d, $e, $f] = Transform::moveTo($transform, $element->getX(), $element->getY());
            foreach ($corners as $index => [$x, $y]) {
                $corners[$index] = [$a * $x + $c * $y + $e, $b * $x + $d * $y + $f];
            }
        }
        $xs = array_column($corners, 0);
        $ys = array_column($corners, 1);

        return [min($xs), min($ys), max($xs) - min($xs), max($ys) - min($ys)];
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

        $spacing = $element->getExtraValue('letterSpacing');
        if (is_float($spacing)) {
            $style = $style->withCharacterSpacing($spacing);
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

        $radii = $element->getExtraValue('radii');
        if (is_array($radii) && count($radii) === 4 && array_sum($radii) > 0) {
            /** @var list<float> $radii */
            $stream = $page->getContentStream()->saveState();
            self::addRoundedPath($stream, $element->getX(), $element->getY(), $element->getWidth(), $element->getHeight(), $radii);
            if ($background !== null) {
                $stream->setFillColor(new RgbColor(...$background))->fill();
            } else {
                $stream->setStrokeColor(new RgbColor(...$border))->setLineWidth($element->getLineWidth())->stroke();
            }
            $stream->restoreState();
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
