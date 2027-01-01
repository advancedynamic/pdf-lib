<?php

declare(strict_types=1);

namespace PdfLib\Import\Pptx;

use PdfLib\Document\PdfDocument;
use PdfLib\Color\RgbColor;
use PdfLib\Content\Graphics\Shape;
use PdfLib\Content\Text\TextStyle;
use PdfLib\Font\Font;
use PdfLib\Html\ConversionException;
use PdfLib\Html\FontResolver;
use PdfLib\Html\LayoutElement;
use PdfLib\Html\LayoutEngine;
use PdfLib\Html\LayoutRenderer;
use PdfLib\Html\LineBreaker;
use PdfLib\Html\TextLine;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\OfficePackage;
use PdfLib\Page\Page;
use PdfLib\Page\PageSize;

/**
 * PPTX to PDF Converter.
 *
 * Converts Microsoft PowerPoint PPTX files to PDF format using pure PHP.
 * PPTX files are ZIP archives containing XML files following the
 * PresentationML specification.
 *
 * Each slide is fitted into the page. Text, tables, JPEG and PNG pictures and
 * the colors of simple shapes are converted. Rotation, effects, charts, SmartArt
 * and the outline of other than rectangular and elliptic shapes are not. Files
 * that exceed OfficeLimits or contain a DOCTYPE are refused.
 */
class PptxToPdfConverter
{
    private PageSize $pageSize;
    private float $marginTop = 36;
    private float $marginRight = 36;
    private float $marginBottom = 36;
    private float $marginLeft = 36;
    private string $defaultFontFamily = 'Helvetica';
    private float $defaultFontSize = 12;

    /** @var array<int> Slides to convert (empty = all, 1-based) */
    private array $slides = [];

    /** @var int Slides per page for handout mode (0 = single slide per page) */
    private int $handoutMode = 0;

    /** @var bool Include slide numbers */
    private bool $includeSlideNumbers = true;

    private FontResolver $fonts;
    private OfficeLimits $limits;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct()
    {
        // Default to widescreen landscape (16:9 aspect ratio similar to slides)
        $this->pageSize = PageSize::letter()->landscape();
        $this->fonts = new FontResolver();
        $this->limits = new OfficeLimits();
    }

    /**
     * Create a new converter instance.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Convert PPTX file to PDF file.
     */
    public function convert(string $pptxPath, string $pdfPath): void
    {
        $pdf = $this->toPdfDocument($pptxPath);
        $pdf->save($pdfPath);
    }

    /**
     * Convert PPTX file to PDF and return as binary string.
     */
    public function convertToString(string $pptxPath): string
    {
        return $this->toPdfDocument($pptxPath)->render();
    }

    /**
     * Convert PPTX file to PdfDocument object.
     *
     * @throws ConversionException If the file is not valid or exceeds a limit
     */
    public function toPdfDocument(string $pptxPath): PdfDocument
    {
        $package = OfficePackage::open($pptxPath, 'PPTX', $this->limits);
        $reader = new PptxReader($package, $this->limits, $this->fonts, $this->defaultFontFamily, $this->defaultFontSize);
        [$slideWidth, $slideHeight] = $reader->getSlideSize();

        $contentWidth = $this->pageSize->getWidth() - $this->marginLeft - $this->marginRight;
        $contentHeight = $this->pageSize->getHeight() - $this->marginTop - $this->marginBottom;
        if ($contentWidth < 10 || $contentHeight < 10) {
            throw new \InvalidArgumentException('The margins leave no space for content');
        }

        [$columns, $rows] = $this->getHandoutGrid();
        $gap = $this->handoutMode > 0 ? 18.0 : 0.0;
        $cellWidth = ($contentWidth - ($columns - 1) * $gap) / $columns;
        $cellHeight = ($contentHeight - ($rows - 1) * $gap) / $rows;
        $scale = min($cellWidth / $slideWidth, $cellHeight / $slideHeight);

        $pdf = PdfDocument::create();
        $breaker = new LineBreaker();
        $page = null;
        $index = 0;

        foreach ($reader->read($this->slides) as $number => $slide) {
            $position = $index % ($columns * $rows);
            if ($page === null || $position === 0) {
                if ($pdf->getPageCount() >= $this->limits->maxPages) {
                    throw new ConversionException("The document has more than {$this->limits->maxPages} pages");
                }
                $page = new Page($this->pageSize);
                $pdf->addPageObject($page);
            }
            $index++;

            // Center the slide in its part of the page
            $x = $this->marginLeft + ($position % $columns) * ($cellWidth + $gap) + ($cellWidth - $slideWidth * $scale) / 2;
            $top = $this->pageSize->getHeight() - $this->marginTop - intdiv($position, $columns) * ($cellHeight + $gap);
            $y = $top - $cellHeight + ($cellHeight - $slideHeight * $scale) / 2;

            $stream = $page->getContentStream();
            $stream->saveState();
            $stream->transform($scale, 0, 0, $scale, $x, $y);
            $stream->rectangle(0, 0, $slideWidth, $slideHeight)->clip()->endPath();
            $page->addRectangle(0, 0, $slideWidth, $slideHeight, ['fill' => true, 'stroke' => false, 'fillColor' => $slide['background'] ?? [1, 1, 1]]);
            foreach ($slide['shapes'] as $shape) {
                $this->renderShape($page, $shape, $breaker, $slideWidth, $slideHeight);
            }
            $stream->restoreState();
            $page->addRectangle($x, $y, $slideWidth * $scale, $slideHeight * $scale, ['strokeColor' => [0.78, 0.78, 0.78], 'lineWidth' => 1]);

            if ($this->includeSlideNumbers) {
                $page->addText(
                    (string) $number,
                    $this->handoutMode > 0 ? $x : $this->pageSize->getWidth() - $this->marginRight - 20,
                    $this->handoutMode > 0 ? $y - 11 : $this->marginBottom - 15,
                    new TextStyle($this->fonts->resolve($this->defaultFontFamily), 10, new RgbColor(0.5, 0.5, 0.5)),
                );
            }
        }

        if ($index === 0) {
            if ($this->slides !== []) {
                throw new \InvalidArgumentException('The presentation has none of the selected slides');
            }
            $pdf->addPageObject(new Page($this->pageSize));
        }
        $this->warnings = [...$package->getWarnings(), ...FontResolver::describeMissing($breaker->getMissingCharacters())];

        return $pdf;
    }

    /**
     * Set page size.
     *
     * @param string|PageSize $size Page size name or PageSize object
     */
    public function setPageSize(string|PageSize $size): self
    {
        if (is_string($size)) {
            $this->pageSize = match (strtolower($size)) {
                'a3' => PageSize::a3()->landscape(),
                'a4' => PageSize::a4()->landscape(),
                'a5' => PageSize::a5()->landscape(),
                'letter' => PageSize::letter()->landscape(),
                'legal' => PageSize::legal()->landscape(),
                default => PageSize::letter()->landscape(),
            };
        } else {
            $this->pageSize = $size;
        }

        return $this;
    }

    /**
     * Set page margins.
     */
    public function setMargins(float $top, float $right, float $bottom, float $left): self
    {
        $this->marginTop = $top;
        $this->marginRight = $right;
        $this->marginBottom = $bottom;
        $this->marginLeft = $left;

        return $this;
    }

    /**
     * Set default font.
     */
    public function setDefaultFont(string $family, float $size = 12): self
    {
        $this->defaultFontFamily = $family;
        $this->defaultFontSize = $size;

        return $this;
    }

    /**
     * Set specific slides to convert.
     *
     * @param array<int> $slides Slide numbers (1-based)
     */
    public function setSlides(array $slides): self
    {
        $this->slides = $slides;

        return $this;
    }

    /**
     * Set handout mode (multiple slides per page).
     *
     * @param int $slidesPerPage 0 = disabled, 2/4/6/9 = handout layouts
     */
    public function setHandoutMode(int $slidesPerPage): self
    {
        $this->handoutMode = in_array($slidesPerPage, [0, 2, 4, 6, 9], true)
            ? $slidesPerPage
            : 0;

        return $this;
    }

    /**
     * Get handout mode value.
     */
    public function getHandoutMode(): int
    {
        return $this->handoutMode;
    }

    /**
     * Include or exclude slide numbers.
     */
    public function includeSlideNumbers(bool $include = true): self
    {
        $this->includeSlideNumbers = $include;

        return $this;
    }

    /**
     * Register a font for a family name used in the file.
     *
     * Other families are mapped to Helvetica, Times or Courier. These only have
     * the characters of Western European languages.
     */
    public function registerFont(
        string $family,
        Font $regular,
        ?Font $bold = null,
        ?Font $italic = null,
        ?Font $boldItalic = null,
    ): self {
        $this->fonts->register($family, $regular, $bold, $italic, $boldItalic);

        return $this;
    }

    /**
     * Set limits for the size of the file and the result.
     */
    public function setLimits(OfficeLimits $limits): self
    {
        $this->limits = $limits;

        return $this;
    }

    /**
     * Get messages about pictures and characters that are missing in the last document.
     *
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Get the number of columns and rows of slides on a page.
     *
     * @return array{int, int}
     */
    private function getHandoutGrid(): array
    {
        $isLandscape = $this->pageSize->getWidth() > $this->pageSize->getHeight();

        return match ($this->handoutMode) {
            2 => $isLandscape ? [2, 1] : [1, 2],
            4 => [2, 2],
            6 => $isLandscape ? [3, 2] : [2, 3],
            9 => [3, 3],
            default => [1, 1],
        };
    }

    private function renderShape(Page $page, PptxShape $shape, LineBreaker $breaker, float $slideWidth, float $slideHeight): void
    {
        $bottom = $slideHeight - $shape->y - $shape->height;
        $fill = $shape->fill === null ? null : new RgbColor(...$shape->fill);
        $stroke = $shape->stroke === null ? null : new RgbColor(...$shape->stroke);

        if ($shape->geometry === PptxShape::LINE) {
            if ($stroke !== null) {
                $left = $shape->isRising ? $bottom : $bottom + $shape->height;
                $page->addLine($shape->x, $left, $shape->x + $shape->width, 2 * $bottom + $shape->height - $left, [
                    'color' => $stroke,
                    'lineWidth' => $shape->strokeWidth,
                ]);
            }
        } elseif (($fill !== null || $stroke !== null) && $shape->width > 0 && $shape->height > 0) {
            $outline = $shape->geometry === PptxShape::ELLIPSE
                ? Shape::ellipse($shape->x + $shape->width / 2, $bottom + $shape->height / 2, $shape->width / 2, $shape->height / 2)
                : Shape::rectangle($shape->x, $bottom, $shape->width, $shape->height);
            if ($fill !== null) {
                $outline->fill($fill);
            }
            if ($stroke !== null) {
                $outline->stroke($stroke, $shape->strokeWidth);
            }
            $page->drawShape($outline);
        }

        $renderer = new LayoutRenderer($this->fonts);
        if ($shape->image !== null) {
            $image = LayoutElement::image('', $shape->x, $bottom, $shape->width, $shape->height);
            $renderer->renderElement($page, $image->setExtra('image', $shape->image));
        }
        if ($shape->paragraphs !== []) {
            $this->renderText($page, $shape, $breaker, $renderer, $slideWidth, $slideHeight);
        }
    }

    private function renderText(
        Page $page,
        PptxShape $shape,
        LineBreaker $breaker,
        LayoutRenderer $renderer,
        float $slideWidth,
        float $slideHeight,
    ): void {
        [$left, $top, $right, $bottom] = $shape->insets;
        if ($shape->geometry === PptxShape::ELLIPSE) {
            // Text is placed in the largest rectangle inside the ellipse
            $side = (1 - M_SQRT1_2) / 2;
            $left += $shape->width * $side;
            $right += $shape->width * $side;
            $top += $shape->height * $side;
            $bottom += $shape->height * $side;
        }
        $width = $shape->width - $left - $right;
        if ($width < 10) {
            // No usable size: take the space up to the edge of the slide
            $width = max(10.0, $slideWidth - $shape->x - $left - $right);
        }

        /** @var list<array{TextLine, float, float}> $lines With horizontal offset and distance from the top of the text */
        $lines = [];
        $markers = [];
        $y = 0.0;
        foreach ($shape->paragraphs as $index => $paragraph) {
            $margin = min($paragraph->marginLeft, $width - 10);
            $available = $width - $margin;
            $y += $index > 0 ? $paragraph->spaceBefore : 0.0;
            $indent = $paragraph->marker === null ? max(0.0, $paragraph->indent) : 0.0;
            foreach ($breaker->break($paragraph->runs, $shape->wraps ? $available : 1e6, $indent) as $number => $line) {
                $offset = match ($paragraph->align) {
                    'center' => ($available - $line->width) / 2,
                    'right' => $available - $line->width,
                    default => 0.0,
                };
                $offset = $margin + ($shape->wraps ? max(0.0, $offset) : $offset);
                if ($number === 0 && $paragraph->marker !== null) {
                    $marker = $breaker->break([$paragraph->marker], 1e6)[0];
                    $distance = $paragraph->indent < 0 ? -$paragraph->indent : $marker->width + 4;
                    $markers[] = [$marker, $offset - $distance, $y + $line->ascent - $marker->ascent];
                }
                $lines[] = [$line, $offset, $y];
                $y += $line->getHeight();
            }
            $y += $paragraph->spaceAfter;
        }

        if ($shape->isCentered && $lines !== []) {
            $start = min(array_column($lines, 1));
            $end = max(array_map(static fn(array $line): float => $line[1] + $line[0]->width, $lines));
            $left += ($width - $end + $start) / 2 - $start;
        }

        $free = $shape->height - $top - $bottom - $y;
        $start = $shape->y + $top + match ($shape->anchor) {
            'ctr' => $free / 2,
            'b' => $free,
            default => 0.0,
        };
        if ($shape->height <= 0) {
            $start = $shape->y + $top;
        }

        foreach ([...$markers, ...$lines] as [$line, $offset, $distance]) {
            $baseline = $slideHeight - $start - $distance - $line->ascent;
            foreach ($line->segments as $segment) {
                foreach (LayoutEngine::createSegment($segment, $shape->x + $left + $offset, 0.0) as $element) {
                    $renderer->renderElement($page, $element->setY($baseline - $element->getY()));
                }
            }
        }
    }
}
