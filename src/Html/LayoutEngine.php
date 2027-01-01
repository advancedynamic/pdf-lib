<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Content\Image\Image;
use PdfLib\Page\PageSize;

/**
 * Calculates element positions and handles page breaks.
 *
 * Blocks are placed below each other and text is wrapped with the widths of the
 * fonts. Blocks with "display: inline-block" are placed in lines like words.
 * Lines flow around floats. Blocks with "position: absolute" are drawn over the
 * content, and with "position: fixed" on each page. Flexbox and grid are not
 * supported: their content is laid out as normal blocks.
 *
 * @phpstan-type TableCells array<int, list<array{column: int, columns: int, rows: int, style: ComputedStyle,
 *     children: list<HtmlElement>, background: array{0: float, 1: float, 2: float, 3?: float}|null,
 *     borders: array<string, array{0: float, 1: array{0: float, 1: float, 2: float, 3?: float}, 2?: string}>,
 *     padding: array<string, float>, align: string, width: string, height: float,
 *     radii: list<array{float, bool}>, isPositioned: bool}>>
 * @phpstan-type TableSpacing array{separate: bool, horizontal: float, vertical: float, top: float, right: float, bottom: float, left: float}
 * @phpstan-type TableGrid array{TableCells, list<float>, int, TableSpacing, int}
 */
class LayoutEngine
{
    private const MAX_COLUMNS = 1000;
    private const MAX_NESTED_TABLES = 20;
    private const MINIMUM_WIDTH = 24.0;
    private const MAX_REPEATED = 500_000;
    private const MAX_SHARED_BORDERS = 200_000;

    private PageSize $pageSize;
    private float $marginTop;
    private float $marginLeft;
    private float $contentWidth;
    private float $contentHeight;

    private string $defaultFontFamily = 'Helvetica';
    private float $defaultFontSize = 12;
    private int $maxPages = 2000;

    /** @var array<string, array<string, string>> */
    private array $defaultStyles = [];

    /** @var array<string, string> */
    private array $rootStyles = [];

    /** @var (\Closure(string): ?Image)|null */
    private ?\Closure $imageLoader = null;

    private FontResolver $fonts;
    private LineBreaker $breaker;
    private Canvas $canvas;

    // Current position, downwards from the top of the canvas
    private float $y = 0.0;
    private float $pendingMargin = 0.0;

    /** Start of the content that has to stay with the next line */
    private ?float $keepFrom = null;

    /** @var list<array{TextRun, float}> List markers waiting for the next line, with their right edge */
    private array $markers = [];

    private int $tableDepth = 0;

    /** @var array<int, array{HtmlElement, ComputedStyle, float}> Elements for each page, with the style around them and their place, by object ID */
    private array $fixed = [];

    /**
     * Elements with "position: absolute" by the block that they refer to, from the page to the innermost block,
     * with the style around them and their place.
     *
     * @var non-empty-list<array<int, array{HtmlElement, ComputedStyle, float, float}>>
     */
    private array $absolute = [[]];

    private FloatArea $floats;

    /** Left end of the current lines */
    private float $lineStart = 0.0;

    /** @var array{float, float}|null Place of the box on the canvas around it, while a box has its own canvas */
    private ?array $outerPlace = null;

    /** Where the content of the current block starts, null before its first margin */
    private ?float $contentTop = null;

    /** Whether the current box has a canvas of its own */
    private bool $isSeparate = false;

    /** Object ID of the element out of the normal flow that is placed right now */
    private ?int $placed = null;

    /** Numbers for page counters, null if they are not known */
    private ?int $pageNumber = null;
    private int $pageCount = 0;
    private bool $hasLostCounter = false;

    /** Baselines of the first and the last line, to align a box with the text around it */
    private ?float $firstBaseline = null;
    private ?float $lastBaseline = null;

    /** @var array<int, array<string, string>> Declarations by object ID of the element */
    private array $cssCache = [];

    /** @var array<int, bool> */
    private array $blockCache = [];

    /** @var array<string, array{float, float}> */
    private array $measureCache = [];

    /** @var array<int, list<HtmlElement>> Children with complete tables, by object ID of the parent */
    private array $childrenCache = [];

    public function __construct(
        PageSize $pageSize,
        float $marginTop = 50,
        float $marginRight = 50,
        float $marginBottom = 50,
        float $marginLeft = 50,
    ) {
        $this->pageSize = $pageSize;
        $this->marginTop = $marginTop;
        $this->marginLeft = $marginLeft;
        $this->contentWidth = $pageSize->getWidth() - $marginLeft - $marginRight;
        $this->contentHeight = $pageSize->getHeight() - $marginTop - $marginBottom;
        $this->fonts = new FontResolver();
        $this->breaker = new LineBreaker();
        $this->canvas = new Canvas();
        $this->floats = new FloatArea();

        if (!($this->contentWidth >= self::MINIMUM_WIDTH && $this->contentHeight >= self::MINIMUM_WIDTH)) {
            throw new \InvalidArgumentException('The margins leave no space for content');
        }
    }

    /**
     * Set default font.
     */
    public function setDefaultFont(string $family, float $size): self
    {
        $this->defaultFontFamily = $family;
        $this->defaultFontSize = $size;

        return $this;
    }

    /**
     * Set default styles by tag name.
     *
     * @param array<string, array<string, mixed>> $styles
     */
    public function setDefaultStyles(array $styles): self
    {
        $this->defaultStyles = [];
        foreach ($styles as $tag => $declarations) {
            $declarations = array_map(
                static fn(mixed $value): string => is_scalar($value) ? (string) $value : '',
                $declarations,
            );
            $this->defaultStyles[$tag] = Css::expand($declarations);
        }

        return $this;
    }

    /**
     * Set styles of the document, which all elements inherit.
     *
     * @param array<string, string> $styles
     */
    public function setRootStyles(array $styles): self
    {
        $this->rootStyles = Css::expand($styles);

        return $this;
    }

    /**
     * Set the fonts to use.
     */
    public function setFontResolver(FontResolver $fonts): self
    {
        $this->fonts = $fonts;

        return $this;
    }

    /**
     * Set the function that loads images. Without it, or if it returns null, the
     * alternative text is shown instead of an image.
     *
     * @param (\Closure(string): ?Image)|null $loader
     */
    public function setImageLoader(?\Closure $loader): self
    {
        $this->imageLoader = $loader;

        return $this;
    }

    /**
     * Set the number of pages after which layout stops with an exception.
     */
    public function setMaxPages(int $pages): self
    {
        $this->maxPages = $pages;

        return $this;
    }

    /**
     * Layout HTML elements and return pages.
     *
     * @param array<HtmlElement> $elements
     * @return array<LayoutPage>
     * @throws ConversionException If the document exceeds a limit
     */
    public function layout(array $elements): array
    {
        $this->canvas = new Canvas();
        $this->breaker = new LineBreaker();
        $this->y = $this->pendingMargin = 0.0;
        $this->keepFrom = null;
        $this->markers = [];
        $this->tableDepth = 0;
        $this->cssCache = $this->blockCache = $this->measureCache = $this->childrenCache = $this->fixed = [];
        $this->placed = $this->pageNumber = $this->outerPlace = $this->contentTop = null;
        $this->hasLostCounter = false;
        $this->absolute = [[]];
        $this->floats = new FloatArea();

        $style = new ComputedStyle();
        $style->fontFamily = $this->defaultFontFamily;
        $style->fontSize = $style->rootSize = $this->defaultFontSize;
        $css = array_replace($this->defaultStyles['body'] ?? [], $this->rootStyles);
        $style = $style->derive('body', $css, null, $this->getMaxFontSize());

        $left = self::getSpace($css, $style, ['margin-left', 'padding-left'], $this->contentWidth);
        $right = self::getSpace($css, $style, ['margin-right', 'padding-right'], $this->contentWidth);
        if ($this->contentWidth - $left - $right < self::MINIMUM_WIDTH) {
            $left = $right = 0.0;
        }

        // The space around the body is on every page, so that text keeps its distance from headers and footers.
        $height = $this->contentHeight;
        $padding = self::getSpace($css, $style, ['padding-top'], $this->contentWidth);
        $top = min($height / 2, $padding + self::getSpace($css, $style, ['margin-top'], $this->contentWidth));
        $bottom = min($height / 2 - $top / 2, self::getSpace($css, $style, ['margin-bottom', 'padding-bottom'], $this->contentWidth));
        if ($height - $top - $bottom < self::MINIMUM_WIDTH) {
            $top = $bottom = 0.0;
        }
        $this->contentHeight = $height - $top - $bottom;
        if ($padding <= 0) {
            // The margin is shared with the one of the first block.
            $this->y = -$top;
            $this->pendingMargin = $top;
        }

        $this->layoutChildren(
            $this->completeTables(array_values($elements)),
            $style,
            $left,
            $this->contentWidth - $left - $right,
        );

        $pageTop = $this->pageSize->getHeight() - $this->marginTop;
        $bodyHeight = $this->contentHeight;
        $this->contentHeight = $height;
        $this->placeAbsoluteElements(0.0, null, $this->contentWidth, $height);
        $pages = $this->canvas->paginate(
            $this->pageSize->getWidth(),
            $this->pageSize->getHeight(),
            $this->marginLeft,
            $pageTop - $top,
            $bodyHeight,
            $this->maxPages,
            $pageTop,
        );
        $this->addFixedElements($pages, $left, $top);
        $this->cssCache = $this->blockCache = $this->measureCache = $this->childrenCache = $this->fixed = [];

        return $pages;
    }

    /**
     * Get messages about parts of the last document that could not be shown.
     *
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->hasLostCounter ? ['CSS without effect: counter(page) outside of "position: fixed"'] : [];
    }

    /**
     * Draw the elements with "position: fixed" on all pages.
     *
     * @param list<LayoutPage> $pages
     */
    private function addFixedElements(array $pages, float $left, float $top): void
    {
        $this->pageCount = count($pages);
        $contentHeight = $this->contentHeight;
        $count = 0;
        // More can be found inside of the ones that are placed.
        for ($index = 0; $index < count($this->fixed); $index++) {
            [$element, $style, $place] = array_values($this->fixed)[$index];
            $hasCounter = self::hasCounter($element);
            $isBehind = (int) ($this->getCss($element)['z-index'] ?? 0) < 0;
            $drawn = null;

            foreach ($pages as $page) {
                if ($drawn === null || $hasCounter) {
                    $this->pageNumber = $page->getPageNumber();
                    // The space for page numbers depends on their digits.
                    $this->measureCache = [];
                    $this->contentHeight = $this->pageSize->getHeight();
                    [$canvas, $x, $y] = $this->layoutPositioned($element, $style, $left, $top + $place, $this->contentWidth, $contentHeight);
                    $drawn = $canvas->getElements($this->marginLeft + $x, $this->pageSize->getHeight() - $this->marginTop - $y);
                    $this->contentHeight = $contentHeight;
                }
                $count += count($drawn);
                if ($count > self::MAX_REPEATED) {
                    throw new ConversionException('The elements with "position: fixed" are repeated too often');
                }
                if ($isBehind) {
                    $page->addElementsBehind($drawn);
                } else {
                    array_map($page->addElement(...), $drawn);
                }
            }
        }
        $this->pageNumber = null;
    }

    /**
     * Place the elements with "position: absolute" that refer to the innermost block.
     *
     * @param float|null $top Upper end of the block, null for the page on which an element would be
     */
    private function placeAbsoluteElements(float $left, ?float $top, float $width, float $height): void
    {
        $last = count($this->absolute) - 1;
        // More can be found inside of the ones that are placed.
        while (($key = array_key_first($this->absolute[$last])) !== null) {
            [$element, $style, $x, $y] = $this->absolute[$last][$key];
            unset($this->absolute[$last][$key]);
            [$canvas, $boxX, $boxY] = $this->layoutPositioned($element, $style, $x - $left, $y - ($top ?? 0.0), $width, $height);

            $css = $this->getCss($element);
            $isOnPage = false;
            foreach ($top === null ? ['top', 'bottom'] : [] as $side) {
                $isOnPage = $isOnPage || !in_array(strtolower(trim($css[$side] ?? 'auto')), ['auto', ''], true);
            }
            $place = $top === null ? $y : max($top, min($top + $boxY, $top + $height));
            $this->canvas->addLayer($canvas, $left + $boxX, ($top ?? 0.0) + $boxY, $place, $isOnPage, (int) ($css['z-index'] ?? 0));
        }
    }

    /**
     * Layout an element with "position: fixed" or "absolute".
     *
     * @param float $left Place if the element has no "left" or "right"
     * @param float $top Place if the element has no "top" or "bottom"
     * @param float $width Width of the area that positions refer to
     * @param float $height Height of the area that positions refer to
     * @return array{Canvas, float, float} Content and its place in the area
     */
    private function layoutPositioned(
        HtmlElement $element,
        ComputedStyle $parent,
        float $left,
        float $top,
        float $width,
        float $height,
    ): array {
        $placed = $this->placed;
        $id = $this->placed = spl_object_id($element);
        unset($this->blockCache[$id]);
        $css = $this->getCss($element);
        $style = $parent->derive($element->getTagName(), $css, $this->getHref($element), $this->getMaxFontSize());
        $position = static fn(string $side, float $percentOf): ?float => Css::length(
            $css[$side] ?? '',
            $style->fontSize,
            $style->rootSize,
            $percentOf,
        );
        $sides = [
            'left' => $position('left', $width),
            'right' => $position('right', $width),
            'top' => $position('top', $height),
            'bottom' => $position('bottom', $height),
        ];

        [$minimum, $maximum] = $this->measureBlock($element, $parent, $width);
        $margins = self::getSpace($css, $style, ['margin-left', 'margin-right'], $width);
        $room = $width - ($sides['left'] ?? 0.0) - ($sides['right'] ?? 0.0);
        $wanted = $element->isImage() ? null : $this->getGivenWidth($element, $css, $style, $width);
        $outer = match (true) {
            $wanted !== null => $wanted + $margins,
            $element->isImage() => $maximum + $margins,
            $sides['left'] !== null && $sides['right'] !== null => $room,
            default => min(max($minimum, $room), $maximum + 0.01),
        };
        // Text that is not broken may be longer than the page is wide, for example if it is rotated.
        $limit = $this->pageSize->getWidth() + ($style->whiteSpace === 'nowrap' ? $this->pageSize->getHeight() : 0.0);
        $outer = max(1.0, min($outer, $limit));

        // Percentages refer to the page here, not to the box around the element.
        if ($element->isImage()) {
            $this->cssCache[$id]['width'] = "{$maximum}pt";
        }
        $given = Css::length($css['height'] ?? '', $style->fontSize, $style->rootSize, $height);
        if ($given !== null) {
            if (strtolower($css['position'] ?? '') === 'absolute' && strtolower(trim($css['box-sizing'] ?? '')) !== 'border-box') {
                $borders = $this->getBorders($css, $style);
                $given += self::getSpace($css, $style, ['padding-top', 'padding-bottom'], $width)
                    + ($borders['top'][0] ?? 0.0) + ($borders['bottom'][0] ?? 0.0);
            }
            $this->cssCache[$id]['height'] = "{$given}pt";
        } elseif (!$element->isImage() && $sides['top'] !== null && $sides['bottom'] !== null) {
            $space = $height - $sides['top'] - $sides['bottom'] - self::getSpace($css, $style, ['margin-top', 'margin-bottom'], $width);
            $this->cssCache[$id]['height'] = max(0.0, $space) . 'pt';
        }

        $box = $this->layoutSeparately($element, $parent, $outer, $outer - $margins);
        $this->cssCache[$id] = $css;
        $this->placed = $placed;
        $x = match (true) {
            $sides['left'] !== null && $sides['right'] !== null
                && strtolower($css['margin-left'] ?? '') === 'auto' && strtolower($css['margin-right'] ?? '') === 'auto'
                => $sides['left'] + ($room - $outer) / 2,
            $sides['left'] !== null => $sides['left'],
            $sides['right'] !== null => $width - $sides['right'] - $outer,
            default => $left,
        };
        $y = match (true) {
            $sides['top'] !== null => $sides['top'],
            $sides['bottom'] !== null => $height - $sides['bottom'] - $box[1],
            default => $top,
        };

        return [$box[0], $x, $y];
    }

    private static function hasCounter(HtmlElement $element): bool
    {
        if ($element->getTagName() === HtmlParser::COUNTER) {
            return true;
        }
        foreach ($element->getChildren() as $child) {
            if (self::hasCounter($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if an element is taken out of the text and placed on each page or over the content.
     */
    private function isOutOfFlow(HtmlElement $element): bool
    {
        return in_array(strtolower($this->getCss($element)['position'] ?? ''), ['fixed', 'absolute'], true)
            && spl_object_id($element) !== $this->placed;
    }

    /**
     * Get the side on which an element floats.
     *
     * @return string|null "left", "right" or null
     */
    private function getFloat(HtmlElement $element): ?string
    {
        $css = $this->getCss($element);
        $side = strtolower($css['float'] ?? '');

        return ($side === 'left' || $side === 'right') && spl_object_id($element) !== $this->placed
            && !in_array(strtolower($css['position'] ?? ''), ['fixed', 'absolute'], true) ? $side : null;
    }

    /**
     * Check if floats inside and outside of a block do not affect each other.
     *
     * @param array<string, string> $css
     */
    private static function isFloatRoot(array $css): bool
    {
        return strtolower($css['display'] ?? '') === 'flow-root'
            || !in_array(strtolower(trim($css['overflow'] ?? 'visible')), ['visible', 'inherit', 'initial', 'clip'], true);
    }

    /**
     * Move down below the floats on a side.
     *
     * @param string $side Value of "clear"
     * @param float $margin Margin of the next block
     */
    private function clearFloats(string $side, float $margin = 0.0): void
    {
        $bottom = $this->floats->getBottom(strtolower(trim($side)));
        if ($this->y + max($this->pendingMargin, $margin) < $bottom) {
            $this->y = $bottom - $margin;
            $this->pendingMargin = 0.0;
        }
    }

    /**
     * Get the characters of the last document that the fonts can not show.
     *
     * @return list<string>
     */
    public function getMissingCharacters(): array
    {
        return $this->breaker->getMissingCharacters();
    }

    /**
     * Layout children: text and inline elements in lines, everything else as blocks.
     *
     * @param list<HtmlElement> $children
     */
    private function layoutChildren(array $children, ComputedStyle $style, float $x, float $width, float $indent = 0.0): void
    {
        $inline = [];
        $start = isset($children[0]) ? $children[0]->getParent()?->getAttribute('start') : null;
        $itemNumber = self::parseNumber($start) ?? 1;

        foreach ($children as $child) {
            $clear = $child->getTagName() === 'br' ? $this->getCss($child)['clear'] ?? null : null;
            if ($clear === null && !$this->isBlockLevel($child)) {
                $inline[] = $child;
                continue;
            }

            if ($inline !== []) {
                $this->layoutInline($inline, $style, $x, $width, $indent);
                $inline = [];
            }

            if ($clear !== null) {
                $this->clearFloats($clear);
            } elseif ($child->isListItem()) {
                $itemNumber = self::parseNumber($child->getAttribute('value')) ?? $itemNumber;
                $this->layoutBlock($child, $style, $x, $width, $itemNumber++);
            } else {
                $this->layoutBlock($child, $style, $x, $width);
            }
        }

        if ($inline !== []) {
            $this->layoutInline($inline, $style, $x, $width, $indent);
        }
    }

    /**
     * Layout a block with its margins, borders, padding and background.
     *
     * @param float|null $fixedWidth Width without margins, if it is already known
     */
    private function layoutBlock(
        HtmlElement $element,
        ComputedStyle $parent,
        float $x,
        float $width,
        int $itemNumber = 1,
        ?float $fixedWidth = null,
    ): void {
        $tag = $element->getTagName();
        $css = $this->getCss($element);
        if (strtolower($css['display'] ?? '') === 'none') {
            return;
        }

        $style = $parent->derive($tag, $css, $this->getHref($element), $this->getMaxFontSize());

        if (self::isForcedBreak($css['break-before'] ?? '')) {
            $this->addPageBreak();
        }

        $isFloatRoot = self::isFloatRoot($css);
        if (isset($css['clear'])) {
            $this->clearFloats($css['clear'], self::getSpace($css, $style, ['margin-top'], $width));
        }
        if (!$this->floats->isEmpty() && ($isFloatRoot || $this->isTable($element))) {
            [$x, $width, $fixedWidth] = $this->findPlaceNextToFloats($element, $css, $parent, $style, $x, $width, $fixedWidth);
        }

        $length = fn(string $property): float => max(
            0.0,
            Css::length($css[$property] ?? '0', $style->fontSize, $style->rootSize, $width) ?? 0.0,
        );
        $borders = $this->getBorders($css, $style);
        $background = CssColor::parse($css['background-color'] ?? '');
        $left = $length('margin-left');
        $right = $length('margin-right');
        $paddingLeft = $length('padding-left') + ($borders['left'][0] ?? 0.0);
        $paddingRight = $length('padding-right') + ($borders['right'][0] ?? 0.0);

        $wanted = $fixedWidth
            ?? Css::length($css['width'] ?? self::pixels($element->getAttribute('width')), $style->fontSize, $style->rootSize, $width);
        $available = $width - $left - $right;
        $room = $available;
        $grid = $this->isTable($element) ? $this->buildGrid($element, $style) : null;
        if ($grid !== null && ($wanted === null || $wanted <= 0)) {
            $wanted = $this->getNaturalWidth($grid, max(1.0, $available));
        }
        if ($wanted !== null && $wanted > 0 && $wanted < $available && $tag !== 'hr') {
            $free = $available - $wanted;
            $autoLeft = strtolower($css['margin-left'] ?? '') === 'auto';
            if ($autoLeft) {
                $left += strtolower($css['margin-right'] ?? '') === 'auto' ? $free / 2 : $free;
            }
            $available = $wanted;
        }
        // A table may be narrow because of its content.
        $room = $grid === null ? $available - $paddingLeft - $paddingRight : $room;
        if ($room < ($fixedWidth !== null ? 0.0 : min(self::MINIMUM_WIDTH, $width))) {
            // Too many nested margins: use all there is
            $left = $paddingLeft = $paddingRight = 0.0;
            $available = $width;
        }

        $this->pendingMargin = max($this->pendingMargin, $length('margin-top'));
        $opacity = self::parseOpacity($css['opacity'] ?? '');
        $isTransformed = !in_array(strtolower(trim($css['transform'] ?? 'none')), ['none', ''], true);
        if ($isTransformed) {
            $this->applyMargin();
        }
        $effectStart = $this->canvas->mark();
        $effectTop = $this->y;
        $radii = self::getRadii($css, $style);
        $isPositioned = $isTransformed || in_array(strtolower($css['position'] ?? ''), ['relative', 'absolute', 'fixed', 'sticky'], true);
        $outerTop = $this->contentTop;
        $outerPlace = $this->outerPlace;
        if ($isPositioned) {
            $this->absolute[] = [];
            $this->contentTop = $this->outerPlace = null;
        }

        if ($grid !== null) {
            $this->layoutTable($element, $grid, $style, $x + $left, $available, $background, $borders, $radii);
        } else {
            $box = null;
            $paddingTop = $length('padding-top') + ($borders['top'][0] ?? 0.0);
            $paddingBottom = $length('padding-bottom') + ($borders['bottom'][0] ?? 0.0);
            $isDecorated = $background !== null || $borders !== [];
            $height = min($this->contentHeight, max(0.0, Css::length($css['height'] ?? '', $style->fontSize, $style->rootSize) ?? 0.0));

            if ($isDecorated || $paddingTop > 0 || $height > 0) {
                $this->applyMargin();
            }
            $top = $this->y;
            if ($isDecorated) {
                $box = new BoxDecoration($x + $left, $top, $available, $background, $borders, $radii);
                $this->canvas->addDecoration($box);
                $this->keepFrom ??= $top;
            }
            $this->y += $paddingTop;
            $floats = $this->floats;
            if ($isFloatRoot) {
                $this->floats = new FloatArea();
            }

            if ($tag === 'img') {
                $this->layoutInline([$element], $style, $x + $left + $paddingLeft, $available - $paddingLeft - $paddingRight, 0.0);
            } elseif ($element->isListItem()) {
                $this->layoutListItem($element, $style, $x + $left + $paddingLeft, $available - $paddingLeft - $paddingRight, $itemNumber);
            } else {
                $indent = Css::length($css['text-indent'] ?? '0', $style->fontSize, $style->rootSize, $width) ?? 0.0;
                $this->layoutChildren(
                    $this->getChildren($element, $style),
                    $style,
                    $x + $left + $paddingLeft,
                    $available - $paddingLeft - $paddingRight,
                    $indent,
                );
            }

            if ($isFloatRoot) {
                $this->clearFloats('both');
                $this->floats = $floats;
            }
            if ($isDecorated || $paddingBottom > 0) {
                $this->applyMargin();
            }
            $this->y += $paddingBottom;
            if ($length('padding-bottom') > 0 && $this->tableDepth === 0 && !$this->isSeparate) {
                $this->canvas->reserve($top, $this->y, $length('padding-bottom'));
            }
            if ($height > 0 && $this->y < $top + $height) {
                $this->canvas->addAtom($top, $top + $height, []);
                $this->y = $top + $height;
            }
            if ($box !== null) {
                $box->bottom = $this->y;
                if ($this->keepFrom === $top) {
                    $this->keepFrom = null;
                }
            }
            if ($element->isHeading()) {
                $this->keepFrom = $top;
            }
        }

        if ($isPositioned) {
            $start = $this->contentTop ?? $this->y + $this->pendingMargin;
            $borderTop = $borders['top'][0] ?? 0.0;
            $this->placeAbsoluteElements(
                $x + $left + ($borders['left'][0] ?? 0.0),
                $start + $borderTop,
                max(0.0, $available - ($borders['left'][0] ?? 0.0) - ($borders['right'][0] ?? 0.0)),
                max(0.0, $this->y - $start - $borderTop - ($borders['bottom'][0] ?? 0.0)),
            );
            array_pop($this->absolute);
            $this->contentTop = $outerTop ?? $this->contentTop;
            $this->outerPlace = $outerPlace;
        }

        if ($isTransformed || $opacity < 1) {
            $boxHeight = $this->y - $effectTop;
            $matrix = $isTransformed
                ? Transform::parse($css['transform'] ?? '', $available, $boxHeight, $style->fontSize, $style->rootSize)
                : null;
            [$originX, $originY] = Transform::parseOrigin($css['transform-origin'] ?? '', $available, $boxHeight, $style->fontSize, $style->rootSize);
            $this->canvas->addEffect(
                $effectStart,
                $this->canvas->mark(),
                $opacity,
                $matrix,
                $x + $left + $originX,
                $effectTop + $originY,
            );
            if ($matrix !== null) {
                $this->canvas->keepTogether($effectTop, $this->y);
            }
        }

        $this->pendingMargin = max($this->pendingMargin, $length('margin-bottom'));

        if (self::isForcedBreak($css['break-after'] ?? '')) {
            $this->addPageBreak();
        }
    }

    /**
     * Find the place of a table, or of another block that lines do not flow through.
     *
     * @param array<string, string> $css
     * @return array{float, float, float|null} Left, available width, and the width of the box if it is known
     */
    private function findPlaceNextToFloats(
        HtmlElement $element,
        array $css,
        ComputedStyle $parent,
        ComputedStyle $style,
        float $x,
        float $width,
        ?float $fixedWidth,
    ): array {
        $margin = self::getSpace($css, $style, ['margin-top'], $width);
        $given = $this->getGivenWidth($element, $css, $style, $width);
        $needed = $given !== null
            ? $given + self::getSpace($css, $style, ['margin-left', 'margin-right'], $width)
            : $this->measureBlock($element, $parent, $width)[0];
        $needed = min($width, $needed);

        $y = $this->y + max($this->pendingMargin, $margin);
        [$left, $right] = $this->floats->getRoom($y, $x, $x + $width);
        while ($right - $left < $needed - 0.01 && ($next = $this->floats->getNext($y)) !== null) {
            $y = $next;
            $this->y = $y - $margin;
            $this->pendingMargin = 0.0;
            [$left, $right] = $this->floats->getRoom($y, $x, $x + $width);
        }

        return $right - $left < $width - 0.01 ? [$left, $right - $left, $fixedWidth ?? $given] : [$x, $width, $fixedWidth];
    }

    /**
     * Layout a list item. The marker is drawn next to the first line.
     */
    private function layoutListItem(HtmlElement $element, ComputedStyle $style, float $x, float $width, int $number): void
    {
        $parent = $element->getParent();
        $isOrdered = $parent !== null && $parent->getTagName() === 'ol';

        $marker = $element->getAttribute('marker')
            ?? self::formatMarker($style->listType ?? ($isOrdered ? 'decimal' : 'disc'), $number);
        $before = count($this->markers);
        if ($marker !== '') {
            $this->markers[] = [$this->createRun($marker, $style), $x - 5];
        }

        $this->layoutChildren($this->getChildren($element, $style), $style, $x, $width);

        if (count($this->markers) > $before) {
            $this->layoutRuns([$this->createRun("\n", $style)], $style, $x, $width);
        }
    }

    /**
     * Layout text and inline elements.
     *
     * @param list<HtmlElement> $elements
     */
    private function layoutInline(array $elements, ComputedStyle $style, float $x, float $width, float $indent): void
    {
        $runs = [];
        $space = true;
        $this->lineStart = $x;
        $this->collectRuns($elements, $style, $width, $runs, $space);
        $this->layoutRuns($runs, $style, $x, $width, $indent);
    }

    /**
     * @param list<TextRun> $runs
     */
    private function layoutRuns(array $runs, ComputedStyle $style, float $x, float $width, float $indent = 0.0): void
    {
        $hasFloats = !$this->floats->isEmpty();
        foreach ($hasFloats ? [] : $runs as $run) {
            $hasFloats = $hasFloats || $run->box?->float !== null;
        }
        $lines = $hasFloats
            ? $this->breaker->break($runs, $width, $indent, $this->floats, $x, $this->y + $this->pendingMargin)
            : $this->breaker->break($runs, $width, $indent);
        foreach ($hasFloats ? $this->breaker->getFloats() : [] as [$box, $left, $top]) {
            if ($box->canvas !== null) {
                $this->canvas->merge($box->canvas, $left, $top);
                $this->canvas->keepTogether($top, $top + $box->height);
            }
        }
        if ($lines === []) {
            return;
        }
        $this->applyMargin();

        foreach ($lines as $line) {
            $top = $this->y += $line->gap;
            $baseline = $top + $line->ascent;
            $this->firstBaseline ??= $baseline;
            $this->lastBaseline = $baseline;
            $offset = $x + $line->shift + $line->getOffset($line->room ?? $width, $style->align);
            $elements = [];

            foreach ($this->markers as [$run, $right]) {
                $elements[] = self::createText($run, $run->text, max(-$this->marginLeft, $right - $this->breaker->getWidth($run, $run->text)), $baseline);
            }
            $this->markers = [];

            foreach ($line->segments as $segment) {
                array_push($elements, ...self::createSegment($segment, $offset, $baseline));
                $run = $segment['run'];
                if ($run->box?->isText === true && $run->box->canvas !== null) {
                    // The box reaches over the edges of the line, but must not be cut from it at the end of a page.
                    $boxTop = $top + $line->getBoxTop($run, $run->box);
                    foreach ($run->box->canvas->getElements($offset + $segment['x'], 0.0) as $element) {
                        $elements[] = $element->setY($boxTop - $element->getY());
                    }
                }
            }
            $height = min($line->getHeight(), $this->contentHeight);
            $this->canvas->addAtom($top, $top + $height, $elements);
            $hasBoxes = false;
            foreach ($line->segments as ['run' => $run, 'x' => $start]) {
                if ($run->box?->canvas !== null && !$run->box->isText) {
                    $hasBoxes = true;
                    // A box that is higher than a page continues on the next one.
                    $height = $line->getHeight();
                    $this->canvas->merge($run->box->canvas, $offset + $start, $top + $line->getBoxTop($run, $run->box));
                }
            }
            $this->y += $height;
            if ($hasBoxes) {
                $this->canvas->keepTogether($top, $this->y);
            }
            $this->keep();
        }
    }

    /**
     * Collect the text of inline elements, with spaces collapsed.
     *
     * @param list<HtmlElement> $elements
     * @param list<TextRun> $runs
     * @param bool $space Whether the text so far ends with a space
     * @param bool $measure Whether only the width matters
     */
    private function collectRuns(
        array $elements,
        ComputedStyle $style,
        float $width,
        array &$runs,
        bool &$space,
        bool $measure = false,
    ): void {
        foreach ($elements as $element) {
            $tag = $element->getTagName();

            if ($tag === 'text') {
                $text = $element->getContent();
                if ($style->preservesSpaces()) {
                    $text = str_replace(["\r\n", "\r"], "\n", $text);
                    $space = false;
                } else {
                    if ($style->whiteSpace === 'pre-line') {
                        $text = preg_replace(['/[ \t\f]+/', '/ ?\r?\n ?/'], [' ', "\n"], $text) ?? '';
                    } else {
                        $text = preg_replace('/[ \t\r\n\f]+/', ' ', $text) ?? '';
                    }
                    if ($space && str_starts_with($text, ' ')) {
                        $text = substr($text, 1);
                    }
                    if ($text !== '') {
                        $space = str_ends_with($text, ' ') || str_ends_with($text, "\n");
                    }
                }
                if ($text !== '') {
                    $runs[] = $this->createRun($text, $style);
                }
                continue;
            }

            if ($tag === HtmlParser::COUNTER) {
                if ($this->pageNumber === null) {
                    $this->hasLostCounter = true;
                } else {
                    $runs[] = $this->createRun((string) ($element->getContent() === 'pages' ? $this->pageCount : $this->pageNumber), $style);
                    $space = false;
                }
                continue;
            }

            if ($tag === 'br') {
                $runs[] = $this->createRun("\n", $style);
                $space = true;
                continue;
            }

            $css = $this->getCss($element);
            if (strtolower($css['display'] ?? '') === 'none') {
                continue;
            }
            if ($this->isOutOfFlow($element)) {
                $y = $this->y + $this->pendingMargin;
                $outside = clone $style;
                $outside->background = null;
                if ($measure) {
                    continue;
                }
                if (strtolower($css['position'] ?? '') === 'absolute') {
                    $place = $this->outerPlace ?? [$this->lineStart, $y];
                    $this->absolute[count($this->absolute) - 1][spl_object_id($element)] = [$element, $outside, ...$place];
                } else {
                    $this->fixed[spl_object_id($element)] ??= [$element, $outside, $y < $this->contentHeight ? $y : 0.0];
                }
                continue;
            }
            $child = $style->derive($tag, $css, $this->getHref($element), $this->getMaxFontSize());
            $child->background = CssColor::over(CssColor::parse($css['background-color'] ?? ''), $style->background);

            $side = $this->getFloat($element);
            if ($side !== null) {
                $runs[] = $this->createFloatRun($element, $css, $style, $child, $width, $measure, $side);
                continue;
            }

            if ($tag === 'img') {
                $run = $this->createImageRun($element, $css, $child, $width);
                if ($run !== null) {
                    $runs[] = $run;
                    $space = false;
                }
                continue;
            }

            if ($this->isInlineBox($element)) {
                $runs[] = $this->createBoxRun($element, $css, $style, $child, $width, $measure);
                $space = false;
                continue;
            }

            $badge = $this->hasInlineFrame($css, $child) ? $this->createFramedRun($element, $css, $style, $child, $width, $measure) : null;
            if ($badge !== null) {
                $runs[] = $badge;
                $space = false;
                continue;
            }

            $this->collectRuns($this->getChildren($element, $child), $child, $width, $runs, $space, $measure);
        }
    }

    /**
     * Check if inline text needs a box around it.
     *
     * @param array<string, string> $css
     */
    private function hasInlineFrame(array $css, ComputedStyle $style): bool
    {
        $horizontal = self::getSpace($css, $style, ['margin-left', 'margin-right', 'padding-left', 'padding-right'], 0.0);
        $vertical = self::getSpace($css, $style, ['padding-top', 'padding-bottom'], 0.0);
        $hasBackground = CssColor::parse($css['background-color'] ?? '') !== null;

        return $horizontal > 0 || $this->getBorders($css, $style) !== []
            || ($hasBackground && ($vertical > 0 || self::getRadii($css, $style) !== []));
    }

    /**
     * Layout inline text with padding, borders or round corners, if it fits on one line.
     *
     * @param array<string, string> $css
     */
    private function createFramedRun(
        HtmlElement $element,
        array $css,
        ComputedStyle $parent,
        ComputedStyle $style,
        float $width,
        bool $measure,
    ): ?TextRun {
        [$minimum, $maximum] = $this->measureBlock($element, $parent, $width);
        if ($maximum + 0.01 > $width || $style->preservesSpaces() || self::hasLineBreak($element)) {
            return null;
        }
        if ($measure) {
            return $this->createRun('', $style, new InlineBox($minimum, $maximum));
        }

        // The box is as high as the letters. Neither it nor its padding make the line higher.
        $id = spl_object_id($element);
        $declarations = $this->getCss($element);
        $this->cssCache[$id] = array_replace($declarations, ['line-height' => '1.15', 'margin-top' => '0', 'margin-bottom' => '0']);
        $outside = clone $parent;
        $outside->background = null;
        $outside->rise -= $style->rise;
        $margins = self::getSpace($css, $style, ['margin-left', 'margin-right'], $width);
        $outer = $maximum + 0.01;
        [$canvas, $height, $baseline] = $this->layoutSeparately($element, $outside, $outer, max(0.0, $outer - $margins));
        $this->cssCache[$id] = $declarations;

        return $this->createRun('', $style, new InlineBox($minimum, $outer, $height, $baseline, '', $canvas, true));
    }

    /**
     * Layout a box next to which lines flow.
     *
     * @param array<string, string> $css
     */
    private function createFloatRun(
        HtmlElement $element,
        array $css,
        ComputedStyle $parent,
        ComputedStyle $style,
        float $width,
        bool $measure,
        string $side,
    ): TextRun {
        $placed = $this->placed;
        $id = $this->placed = spl_object_id($element);
        [$minimum, $maximum] = $this->measureBlock($element, $parent, $width);
        $margins = self::getSpace($css, $style, ['margin-left', 'margin-right'], $width);
        if ($element->isImage()) {
            // A percentage refers to the width around the image, not to the image.
            $this->cssCache[$id]['width'] = "{$maximum}pt";
            $minimum = $maximum += $margins;
        }
        if ($measure) {
            // The box is a little wider than its content, see below.
            $box = new InlineBox($minimum, $maximum + 0.02);
        } else {
            $wanted = $element->isImage() ? null : $this->getGivenWidth($element, $css, $style, $width);
            $outer = max(1.0, $wanted !== null ? $wanted + $margins : min(max($minimum, $width), $maximum + 0.01));
            $outside = clone $parent;
            $outside->background = null;
            [$canvas, $height] = $this->layoutSeparately($element, $outside, $outer, max(0.0, $outer - $margins));
            $box = new InlineBox($minimum, $outer, $height, canvas: $canvas, float: $side);
        }
        $this->cssCache[$id] = $css;
        $this->placed = $placed;

        return $this->createRun('', $style, $box);
    }

    private static function hasLineBreak(HtmlElement $element): bool
    {
        foreach ($element->getChildren() as $child) {
            if ($child->getTagName() === 'br' || self::hasLineBreak($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Layout a box that is placed in a line.
     *
     * @param array<string, string> $css
     */
    private function createBoxRun(
        HtmlElement $element,
        array $css,
        ComputedStyle $parent,
        ComputedStyle $style,
        float $width,
        bool $measure,
    ): TextRun {
        [$minimum, $maximum] = $this->measureBlock($element, $parent, $width);
        if ($measure) {
            return $this->createRun('', $style, new InlineBox($minimum, $maximum));
        }

        $margins = self::getSpace($css, $style, ['margin-left', 'margin-right'], $width);
        $wanted = $this->getGivenWidth($element, $css, $style, $width);
        // Without some room to spare, rounding could break a line.
        $outer = $wanted !== null ? $wanted + $margins : $maximum + 0.01;
        $outer = max(1.0, min($outer, $width));

        $outside = clone $parent;
        $outside->background = null;
        $outside->rise -= $style->rise;
        [$canvas, $height, $baseline] = $this->layoutSeparately($element, $outside, $outer, max(0.0, $outer - $margins));
        $align = strtolower(trim($css['vertical-align'] ?? ''));

        return $this->createRun('', $style, new InlineBox($minimum, $outer, $height, $baseline, $align, $canvas));
    }

    /**
     * Layout an element on a canvas of its own.
     *
     * @param float $outer Width with margins
     * @param float $width Width without margins
     * @return array{Canvas, float, float} Content, height, and the baseline of the text
     */
    private function layoutSeparately(HtmlElement $element, ComputedStyle $parent, float $outer, float $width): array
    {
        $state = [$this->canvas, $this->y, $this->pendingMargin, $this->keepFrom, $this->markers, $this->firstBaseline, $this->lastBaseline];
        $flow = [$this->floats, $this->outerPlace, $this->contentTop, $this->lineStart, $this->isSeparate];
        $this->outerPlace ??= [$this->lineStart, $this->y + $this->pendingMargin];
        $this->floats = new FloatArea();
        $this->contentTop = null;
        $this->isSeparate = true;
        $canvas = $this->canvas = new Canvas();
        $this->y = $this->pendingMargin = 0.0;
        $this->keepFrom = $this->firstBaseline = $this->lastBaseline = null;
        $this->markers = [];

        $this->layoutBlock($element, $parent, 0.0, $outer, 1, $width);
        $this->clearFloats('both');
        $this->applyMargin();
        $height = $this->y;
        $baseline = ($this->isTable($element) ? $this->firstBaseline : $this->lastBaseline) ?? $height;
        [$this->canvas, $this->y, $this->pendingMargin, $this->keepFrom, $this->markers, $this->firstBaseline, $this->lastBaseline] = $state;
        [$this->floats, $this->outerPlace, $this->contentTop, $this->lineStart, $this->isSeparate] = $flow;

        return [$canvas, $height, $baseline];
    }

    /**
     * Get the width that the document gives a box, without its margins.
     *
     * @param array<string, string> $css
     * @param float|null $percentOf Width that 100% stands for, null if it is not known
     */
    private function getGivenWidth(HtmlElement $element, array $css, ComputedStyle $style, ?float $percentOf): ?float
    {
        $width = Css::length($css['width'] ?? self::pixels($element->getAttribute('width')), $style->fontSize, $style->rootSize, $percentOf);
        if ($width === null || $width <= 0) {
            return null;
        }
        // Blocks and tables include their padding and borders in the width.
        $isContent = ($this->isInlineBox($element) || $this->getFloat($element) !== null || spl_object_id($element) === $this->placed) && !$this->isTable($element)
            && strtolower(trim($css['box-sizing'] ?? '')) !== 'border-box';

        return $isContent ? $width + $this->getFrameWidth($css, $style) : $width;
    }

    private static function parseOpacity(string $value): float
    {
        $value = trim($value);
        $number = str_ends_with($value, '%') ? substr($value, 0, -1) : $value;

        return is_numeric($number) ? max(0.0, min(1.0, (float) $number / ($number === $value ? 1 : 100))) : 1.0;
    }

    /**
     * @param array<string, string> $css
     * @return list<array{float, bool}> Radius by corner and whether it is a part of the size, empty without round corners
     */
    private static function getRadii(array $css, ComputedStyle $style): array
    {
        $radii = [];
        $isRound = false;
        foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left'] as $corner) {
            $value = explode(' ', trim($css["border-$corner-radius"] ?? '0'))[0];
            $isPart = str_ends_with($value, '%');
            $radius = max(0.0, Css::length($value, $style->fontSize, $style->rootSize, 1.0) ?? 0.0);
            $isRound = $isRound || $radius > 0;
            $radii[] = [$radius, $isPart];
        }

        return $isRound ? $radii : [];
    }

    /**
     * Get the width of the left and right padding and borders.
     *
     * @param array<string, string> $css
     */
    private function getFrameWidth(array $css, ComputedStyle $style): float
    {
        $borders = $this->getBorders($css, $style);

        return self::getSpace($css, $style, ['padding-left', 'padding-right'], 0.0)
            + ($borders['left'][0] ?? 0.0) + ($borders['right'][0] ?? 0.0);
    }

    /**
     * @param array<string, string> $css
     * @param list<string> $properties
     */
    private static function getSpace(array $css, ComputedStyle $style, array $properties, float $percentOf): float
    {
        $sum = 0.0;
        foreach ($properties as $property) {
            $sum += max(0.0, Css::length($css[$property] ?? '0', $style->fontSize, $style->rootSize, $percentOf) ?? 0.0);
        }

        return $sum;
    }

    /**
     * @param array<string, string> $css
     */
    private function createImageRun(HtmlElement $element, array $css, ComputedStyle $style, float $width): ?TextRun
    {
        $source = $element->getSrc() ?? $element->getContent();
        $image = $source !== '' && $this->imageLoader !== null ? ($this->imageLoader)($source) : null;
        if ($image === null || $image->getWidth() < 1 || $image->getHeight() < 1) {
            $alternative = trim($element->getAttribute('alt') ?? '');

            return $alternative === '' ? null : $this->createRun($alternative, $style);
        }

        $maxHeight = max(1.0, $this->contentHeight - $style->fontSize * $style->lineHeight);
        $size = function (string $property, float $percentOf) use ($element, $css, $style): ?float {
            $value = $css[$property] ?? null;
            if ($value === null) {
                $value = trim($element->getAttribute($property) ?? '');
                $value .= is_numeric($value) ? 'px' : '';
            }
            $length = Css::length($value, $style->fontSize, $style->rootSize, $percentOf);

            return $length !== null && $length > 0 ? $length : null;
        };

        $imageWidth = $size('width', $width);
        $imageHeight = $size('height', $maxHeight);
        $ratio = $image->getHeight() / $image->getWidth();
        if ($imageWidth === null) {
            $imageWidth = $imageHeight !== null ? $imageHeight / $ratio : $image->getWidth() * 0.75;
        }
        $imageHeight ??= $imageWidth * $ratio;

        $scale = min(
            1.0,
            $width / $imageWidth,
            $maxHeight / $imageHeight,
            ($size('max-width', $width) ?? $width) / $imageWidth,
            ($size('max-height', $maxHeight) ?? $maxHeight) / $imageHeight,
        );

        return new TextRun(
            '',
            $this->fonts->resolve($style->fontFamily),
            $style->fontFamily,
            $style->fontSize,
            href: $style->href,
            lineHeight: $style->lineHeight,
            image: $image,
            width: $imageWidth * $scale,
            height: $imageHeight * $scale,
        );
    }

    private function createRun(string $text, ComputedStyle $style, ?InlineBox $box = null): TextRun
    {
        $text = match ($style->transform) {
            'uppercase' => mb_strtoupper($text, 'UTF-8'),
            'lowercase' => mb_strtolower($text, 'UTF-8'),
            'capitalize' => preg_replace_callback(
                '/(?<![\p{L}\p{N}\x27\x{2019}])\p{L}/u',
                static fn(array $match): string => mb_strtoupper($match[0], 'UTF-8'),
                $text,
            ) ?? $text,
            default => $text,
        };

        return new TextRun(
            $text,
            $this->fonts->resolve($style->fontFamily, $style->bold, $style->italic),
            $style->fontFamily,
            $style->fontSize,
            $style->bold,
            $style->italic,
            $style->underline,
            $style->strike,
            $style->color,
            $style->background,
            $style->href,
            min($style->lineHeight, $this->contentHeight / $style->fontSize),
            $style->rise,
            $style->preservesSpaces(),
            box: $box,
            letterSpacing: $style->letterSpacing,
            isUnbroken: $style->whiteSpace === 'nowrap',
        );
    }

    /**
     * Create the elements that draw a part of a line.
     *
     * @internal Also used for presentations
     *
     * @param array{run: TextRun, text: string, x: float, width: float} $segment
     * @return list<LayoutElement>
     */
    public static function createSegment(array $segment, float $x, float $baseline): array
    {
        $run = $segment['run'];
        $x += $segment['x'];
        if ($run->box !== null) {
            return [];
        }

        if ($run->image !== null) {
            $image = LayoutElement::image('', $x, $baseline, $run->width, $run->height);
            $image->setExtra('image', $run->image);
            if ($run->href !== null) {
                $image->setExtra('href', $run->href);
            }

            return [$image];
        }

        $elements = [];
        if ($run->background !== null) {
            $elements[] = LayoutElement::rectangle($x, $baseline - $run->rise + $run->fontSize * 0.25, $segment['width'], $run->fontSize * 1.15)
                ->setBackgroundColor($run->background);
        }
        if (trim($segment['text']) !== '' || $run->underline || $run->strike) {
            $elements[] = self::createText($run, $segment['text'], $x, $baseline, $segment['width']);
        }

        return $elements;
    }

    private static function createText(TextRun $run, string $text, float $x, float $baseline, float $width = 0.0): LayoutElement
    {
        $element = LayoutElement::text($text, $x, $baseline - $run->rise)
            ->setWidth($width)
            ->setHeight($run->fontSize)
            ->setFontFamily($run->fontFamily)
            ->setFontSize($run->fontSize)
            ->setBold($run->bold)
            ->setItalic($run->italic)
            ->setUnderline($run->underline)
            ->setStrikethrough($run->strike)
            ->setColor($run->color);
        if ($run->href !== null) {
            $element->setExtra('href', $run->href);
        }
        if ($run->letterSpacing !== 0.0) {
            $element->setExtra('letterSpacing', $run->letterSpacing);
        }

        return $element;
    }

    /**
     * Layout a table.
     *
     * @param TableGrid $grid
     * @param array{0: float, 1: float, 2: float, 3?: float}|null $background
     * @param array<string, array{0: float, 1: array{0: float, 1: float, 2: float, 3?: float}, 2?: string}> $borders
     * @param list<array{float, bool}> $radii
     */
    private function layoutTable(
        HtmlElement $element,
        array $grid,
        ComputedStyle $style,
        float $x,
        float $width,
        ?array $background,
        array $borders,
        array $radii,
    ): void {
        if (++$this->tableDepth > self::MAX_NESTED_TABLES) {
            throw new ConversionException('More than ' . self::MAX_NESTED_TABLES . ' tables are nested');
        }

        foreach ($element->getChildren() as $child) {
            if ($this->getTableRole($child) === 'caption') {
                $this->layoutBlock($child, $style, $x, $width);
            }
        }

        [$cells, $rows, , $spacing, $headerCount] = $grid;
        if ($cells === []) {
            $this->tableDepth--;
            return;
        }

        $this->applyMargin();
        [$columns, $scale] = $this->getColumnWidths($grid, $width);
        $gap = $spacing['horizontal'] * $scale;
        $offsets = [$spacing['left'] * $scale + $gap];
        foreach ($columns as $column) {
            $offsets[] = end($offsets) + $column + $gap;
        }

        // Borders are drawn on the edge of a box. Separate ones belong inside of it.
        $isSeparate = $spacing['separate'];
        $inset = static fn(array $borders, string $side): float => $isSeparate ? ($borders[$side][0] ?? 0.0) / 2 : 0.0;
        if (!$isSeparate) {
            $borders = self::removeCoveredBorders($borders, $cells, count($rows), count($columns));
        }
        $start = $this->y;
        $tableWidth = (float) end($offsets) + $spacing['right'] * $scale;
        $box = null;
        if ($background !== null || $borders !== []) {
            $left = $inset($borders, 'left');
            $box = new BoxDecoration(
                $x + $left,
                $start + $inset($borders, 'top'),
                max(0.0, $tableWidth - $left - $inset($borders, 'right')),
                $background,
                $borders,
                $isSeparate ? $radii : [],
            );
            $box->alignsDashes = !$isSeparate;
            $this->canvas->addDecoration($box);
        }
        $this->y += $spacing['top'] + $spacing['vertical'];

        /** @var array<int, list<array{float, float, string, BoxDecoration, array{int, int, int, int, int}, array{int, int, int, int, int},
         *     array<int, array{HtmlElement, ComputedStyle, float, float}>, array{float, float}}>> $open Cells by the row they end in */
        $open = [];
        $markers = $this->markers;
        $this->markers = [];
        $keepFrom = $this->keepFrom;

        $headerStart = $headerEnd = $this->canvas->mark();
        $headerTop = $headerBottom = $lastBottom = $this->y;
        foreach ($cells as $index => $row) {
            foreach ($row as $cell) {
                if ($index < $headerCount && $index + $cell['rows'] > $headerCount) {
                    // The header is not complete without the rows below it.
                    $headerCount = 0;
                }
            }
        }

        $places = $isSeparate ? [] : self::getTransparentBorders($cells);
        foreach ($rows as $index => $minimumHeight) {
            $top = $this->y;
            if ($index === $headerCount) {
                $headerEnd = $this->canvas->mark();
                $headerBottom = $top;
            }
            $bottom = $top + $minimumHeight;

            foreach ($cells[$index] ?? [] as $cell) {
                $cellX = $x + $offsets[$cell['column']];
                $cellWidth = $offsets[$cell['column'] + $cell['columns']] - $offsets[$cell['column']] - $gap;
                $left = $inset($cell['borders'], 'left');
                $shared = $isSeparate ? [] : self::getSharedBorders($cell, $index, $places);
                $decoration = new BoxDecoration(
                    $cellX + $left,
                    $top + $inset($cell['borders'], 'top'),
                    max(0.0, $cellWidth - $left - $inset($cell['borders'], 'right')),
                    $cell['background'],
                    array_diff_key($cell['borders'], $shared),
                    $isSeparate ? $cell['radii'] : [],
                );
                $decoration->shared = $shared;
                $decoration->alignsDashes = !$isSeparate;
                $this->canvas->addDecoration($decoration);

                $this->y = $top + $cell['padding']['top'];
                $this->pendingMargin = 0.0;
                $this->keepFrom = null;
                $from = $this->canvas->mark();
                $left = min($cell['padding']['left'], $cellWidth / 4);
                $right = min($cell['padding']['right'], $cellWidth / 4);
                $floats = $this->floats;
                $outerPlace = $this->outerPlace;
                $this->floats = new FloatArea();
                if ($cell['isPositioned']) {
                    $this->absolute[] = [];
                    $this->outerPlace = null;
                }
                $this->layoutChildren($cell['children'], $cell['style'], $cellX + $left, $cellWidth - $left - $right);
                $this->clearFloats('both');
                $this->floats = $floats;
                $this->outerPlace = $outerPlace;
                $absolute = $cell['isPositioned'] ? array_pop($this->absolute) : [];
                $contentBottom = max($this->y, $top + $cell['padding']['top'] + $cell['style']->fontSize) + $cell['padding']['bottom'];
                $open[$index + $cell['rows'] - 1][] = [
                    $top, $contentBottom, $cell['align'], $decoration, $from, $this->canvas->mark(), $absolute, [$cellX, $cellWidth],
                ];
            }

            foreach ($cells[$index] ?? [] as $cell) {
                $bottom = max($bottom, $cell['rows'] === 1 ? $top + $cell['height'] : 0.0);
            }
            foreach ($open[$index] ?? [] as $cell) {
                $bottom = max($bottom, $cell[1]);
            }
            foreach ($open[$index] ?? [] as [$cellTop, $contentBottom, $align, $decoration, $from, $to, $absolute, [$cellX, $cellWidth]]) {
                $decoration->bottom = max($decoration->top, $bottom - $inset($decoration->borders, 'bottom'));
                $free = $bottom - $contentBottom;
                if ($free > 0 && $align !== 'top') {
                    $this->canvas->shift($from, $to, $align === 'middle' ? $free / 2 : $free);
                }
                if ($absolute !== []) {
                    $this->absolute[] = $absolute;
                    $this->placeAbsoluteElements($cellX, $cellTop, $cellWidth, $bottom - $cellTop);
                    array_pop($this->absolute);
                }
            }
            unset($open[$index]);

            $lastBottom = $bottom;
            $this->y = $bottom + $spacing['vertical'];
            if ($index === array_key_last($rows)) {
                $this->y += $spacing['bottom'];
            }
            // The frame of the table stays with its first and last row.
            $this->canvas->keepTogether(
                $index === 0 || $index === $headerCount ? $keepFrom ?? $start : $top,
                $box !== null && $index === array_key_last($rows) ? $this->y : $bottom,
            );
        }

        if ($headerCount > 0 && $headerCount < count($rows)) {
            $this->canvas->repeatHeader($headerStart, $headerEnd, $headerTop, $headerBottom, $lastBottom);
        }

        if ($box !== null) {
            $box->bottom = max($box->top, $this->y - $inset($borders, 'bottom'));
        }
        $this->markers = $markers;
        $this->pendingMargin = 0.0;
        $this->keepFrom = null;
        $this->tableDepth--;
    }

    /**
     * Get the rows of a table in the order in which they are shown, with their cells.
     *
     * Parts that are missing between "display: table" and its content are added.
     *
     * @return array{list<array{HtmlElement|null, list<array{HtmlElement|null, list<HtmlElement>}>, ComputedStyle,
     *     array{0: float, 1: float, 2: float, 3?: float}|null, string}>, int} Row, cells with the content of those that have no element,
     *     and the style, background and vertical alignment of the section; and the number of rows in the header
     */
    private function collectRows(HtmlElement $table, ComputedStyle $tableStyle): array
    {
        $sections = ['thead' => [], 'tbody' => [], 'tfoot' => []];
        $loose = [];
        $addLoose = function () use (&$loose, &$sections, $tableStyle): void {
            $cells = $this->collectCells($loose, true);
            if ($cells !== []) {
                $sections['tbody'][] = [null, $cells, $tableStyle, null, 'top'];
            }
            $loose = [];
        };

        foreach ($table->getChildren() as $child) {
            $role = $this->getTableRole($child);
            if ($role === 'row') {
                $addLoose();
                $sections['tbody'][] = [$child, $this->collectCells($child->getChildren(), !$child->isTableRow()), $tableStyle, null, 'middle'];
            } elseif (isset($sections[$role])) {
                $addLoose();
                $css = $this->getCss($child);
                $style = $tableStyle->derive($child->getTagName(), $css, $this->getHref($child), $this->getMaxFontSize());
                foreach ($child->getChildren() as $row) {
                    if ($this->getTableRole($row) === 'row') {
                        $sections[$role][] = [
                            $row,
                            $this->collectCells($row->getChildren(), !$row->isTableRow()),
                            $style,
                            CssColor::parse($css['background-color'] ?? ''),
                            $css['vertical-align'] ?? 'middle',
                        ];
                    }
                }
            } elseif ($role === 'cell' || ($role === 'other' && !$table->isTable())) {
                $loose[] = $child;
            }
        }
        $addLoose();

        return [array_merge($sections['thead'], $sections['tbody'], $sections['tfoot']), count($sections['thead'])];
    }

    /**
     * @param array<HtmlElement> $children
     * @param bool $wrap Whether to put other content into cells of its own
     * @return list<array{HtmlElement|null, list<HtmlElement>}>
     */
    private function collectCells(array $children, bool $wrap): array
    {
        $cells = $content = [];
        $isEmpty = true;
        foreach ([...$children, null] as $child) {
            $role = $child === null ? 'cell' : $this->getTableRole($child);
            if ($child !== null && $role === 'other') {
                $content[] = $child;
                $isEmpty = $isEmpty && $child->isText() && trim($child->getContent()) === '';
            } elseif ($role === 'cell') {
                if ($wrap && !$isEmpty) {
                    $cells[] = [null, $content];
                }
                $content = [];
                $isEmpty = true;
                if ($child !== null) {
                    $cells[] = [$child, []];
                }
            }
        }

        return $cells;
    }

    /**
     * Get the part that an element plays in a table.
     *
     * @return string row, cell, caption, thead, tbody, tfoot, none or other
     */
    private function getTableRole(HtmlElement $element): string
    {
        return match (strtolower($this->getCss($element)['display'] ?? '')) {
            'none', 'table-column', 'table-column-group' => 'none',
            'table-row' => 'row',
            'table-cell' => 'cell',
            'table-caption' => 'caption',
            'table-header-group' => 'thead',
            'table-row-group' => 'tbody',
            'table-footer-group' => 'tfoot',
            default => match ($element->getTagName()) {
                'tr' => 'row',
                'td', 'th' => 'cell',
                'thead', 'tbody', 'tfoot', 'caption' => $element->getTagName(),
                'col', 'colgroup' => 'none',
                default => 'other',
            },
        };
    }

    /**
     * Put rows and cells that are not in a table into one.
     *
     * @param list<HtmlElement> $children
     * @return list<HtmlElement>
     */
    private function completeTables(array $children): array
    {
        $isComplete = true;
        foreach ($children as $child) {
            if (str_starts_with(strtolower($this->getCss($child)['display'] ?? ''), 'table-')) {
                $isComplete = false;
                break;
            }
        }
        if ($isComplete) {
            return $children;
        }

        $result = $spaces = [];
        $table = null;
        foreach ($children as $child) {
            $display = strtolower($this->getCss($child)['display'] ?? '');
            if (str_starts_with($display, 'table-')) {
                if ($table === null) {
                    array_push($result, ...$spaces);
                    $result[] = $table = (new HtmlElement('div'))->setStyle('display', 'table');
                }
                $table->addChild($child);
                $spaces = [];
            } elseif ($child->isText() && trim($child->getContent()) === '') {
                $spaces[] = $child;
            } else {
                array_push($result, ...$spaces);
                $result[] = $child;
                $spaces = [];
                $table = null;
            }
        }

        return [...$result, ...$spaces];
    }

    /**
     * Assign table cells to rows and columns.
     *
     * @return TableGrid Cells by row, minimum row heights, the number of columns, the space around the cells,
     *     and the number of header rows
     */
    private function buildGrid(HtmlElement $table, ComputedStyle $tableStyle): array
    {
        [$rows, $headerCount] = $this->collectRows($table, $tableStyle);

        $cells = $heights = [];
        /** @var array<int, int> $occupied Row in which a column is free again */
        $occupied = [];
        /** @var array<int, true> $starts Columns in which a cell starts */
        $starts = [];
        $tablePadding = $table->getAttribute('cellpadding');
        $spacing = $this->getTableSpacing($this->getCss($table), $tableStyle);

        // A row that fills the page has to fit together with the space around it.
        $largestHeight = $this->contentHeight - $spacing['top'] - $spacing['bottom'] - 2 * $spacing['vertical'];

        foreach ($rows as $index => [$row, $rowCells, $sectionStyle, $sectionBackground, $sectionAlign]) {
            $css = $row === null ? [] : $this->getCss($row);
            $rowStyle = $sectionStyle->derive('tr', $css, $row === null ? null : $this->getHref($row), $this->getMaxFontSize());
            $rowBackground = CssColor::over(CssColor::parse($css['background-color'] ?? ''), $sectionBackground);
            $heights[] = max(0.0, min($largestHeight, Css::length($css['height'] ?? '', $rowStyle->fontSize, $rowStyle->rootSize) ?? 0.0));
            $rowAlign = $css['vertical-align'] ?? $sectionAlign;
            $column = 0;

            foreach ($rowCells as [$cell, $content]) {
                while (($occupied[$column] ?? 0) > $index) {
                    $column++;
                }
                $columns = $cell?->getColspan() ?? 1;
                $rowspan = min($cell?->getRowspan() ?? 1, count($rows) - $index);
                if ($cell?->getAttribute('rowspan') === '0') {
                    $rowspan = count($rows) - $index;
                }
                if ($rowspan > 1) {
                    for ($i = $column; $i < $column + $columns; $i++) {
                        $occupied[$i] = $index + $rowspan;
                    }
                }

                $css = $cell === null ? [] : $this->getCss($cell);
                $tag = $cell?->getTagName() ?? '';
                $defaults = $this->defaultStyles[$tag] ?? [];
                $style = $rowStyle->derive($tag, $css, $cell === null ? null : $this->getHref($cell), $this->getMaxFontSize());
                $padding = [];
                foreach (['top', 'right', 'bottom', 'left'] as $side) {
                    $value = $css["padding-$side"] ?? '0';
                    if ($tablePadding !== null && $value === ($defaults["padding-$side"] ?? '0')) {
                        $value = $tablePadding . 'px';
                    }
                    $padding[$side] = max(0.0, min(200.0, Css::length($value, $style->fontSize, $style->rootSize, 0.0) ?? 0.0));
                }
                $borders = $this->getBorders($css, $style);
                foreach ($spacing['separate'] ? $borders : [] as $side => [$borderWidth]) {
                    $padding[$side] += $borderWidth;
                }
                $align = strtolower($css['vertical-align'] ?? ($cell?->isTableCell() === true ? $rowAlign : 'top'));

                $cells[$index][] = [
                    'column' => $column,
                    'columns' => $columns,
                    'rows' => $rowspan,
                    'style' => $style,
                    'isPositioned' => strtolower($css['position'] ?? '') === 'relative',
                    'children' => $cell !== null ? $this->getChildren($cell, $style) : $this->completeTables($content),
                    'background' => CssColor::over(CssColor::parse($css['background-color'] ?? ''), $rowBackground),
                    'borders' => $borders,
                    'radii' => self::getRadii($css, $style),
                    'padding' => $padding,
                    'align' => in_array($align, ['middle', 'bottom'], true) ? $align : 'top',
                    'width' => $css['width'] ?? self::pixels($cell?->getAttribute('width')),
                    'height' => max(0.0, min($largestHeight, Css::length(
                        $css['height'] ?? self::pixels($cell?->getAttribute('height')),
                        $style->fontSize,
                        $style->rootSize,
                    ) ?? 0.0)),
                ];
                $starts[$column] = true;
                if (count($starts) > self::MAX_COLUMNS) {
                    throw new ConversionException('A table has more than ' . self::MAX_COLUMNS . ' columns');
                }
                $column += $columns;
            }
        }

        // A column in which no cell starts has no content. Merge it with the one before.
        ksort($starts);
        $starts = array_keys($starts);
        $numbers = array_flip($starts);
        foreach ($cells as $index => $row) {
            foreach ($row as $key => $cell) {
                $first = $last = $numbers[$cell['column']];
                while (isset($starts[$last]) && $starts[$last] < $cell['column'] + $cell['columns']) {
                    $last++;
                }
                $cells[$index][$key]['column'] = $first;
                $cells[$index][$key]['columns'] = $last - $first;
            }
        }

        return [$cells, $heights, count($starts), $spacing, $headerCount];
    }

    /**
     * Get the space between the cells of a table, and between them and its edges.
     *
     * @param array<string, string> $css
     * @return TableSpacing
     */
    private function getTableSpacing(array $css, ComputedStyle $style): array
    {
        $length = static fn(string $value): float => max(
            0.0,
            min(200.0, Css::length($value, $style->fontSize, $style->rootSize, 0.0) ?? 0.0),
        );
        $spacing = [
            'separate' => strtolower(trim($css['border-collapse'] ?? '')) !== 'collapse',
            'horizontal' => 0.0, 'vertical' => 0.0, 'top' => 0.0, 'right' => 0.0, 'bottom' => 0.0, 'left' => 0.0,
        ];
        if (!$spacing['separate']) {
            return $spacing;
        }

        $values = preg_split('/\s+/', trim($css['border-spacing'] ?? '0')) ?: ['0'];
        $spacing['horizontal'] = $length($values[0]);
        $spacing['vertical'] = $length($values[1] ?? $values[0]);
        $borders = $this->getBorders($css, $style);
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $spacing[$side] = $length($css["padding-$side"] ?? '0') + ($borders[$side][0] ?? 0.0);
        }

        return $spacing;
    }

    /**
     * Get the places where a cell starts with a transparent border on its left or upper side.
     *
     * @param TableCells $cells
     * @return array<string, array<string, true>> Sides by row and column, such as "2-0"
     */
    private static function getTransparentBorders(array $cells): array
    {
        $places = [];
        $count = 0;
        foreach ($cells as $index => $row) {
            foreach ($row as $cell) {
                // Cells can span any number of places. Without the list, both borders are drawn.
                $count += $cell['rows'] + $cell['columns'];
                if ($count > self::MAX_SHARED_BORDERS) {
                    return [];
                }
                if (isset($cell['borders']['left'][1][3])) {
                    for ($i = $index; $i < $index + $cell['rows']; $i++) {
                        $places["$i-{$cell['column']}"]['left'] = true;
                    }
                }
                if (isset($cell['borders']['top'][1][3])) {
                    for ($i = $cell['column']; $i < $cell['column'] + $cell['columns']; $i++) {
                        $places["$index-$i"]['top'] = true;
                    }
                }
            }
        }

        return $places;
    }

    /**
     * Remove transparent borders of a table where all cells along them have their own.
     *
     * @param array<string, array{0: float, 1: array{0: float, 1: float, 2: float, 3?: float}, 2?: string}> $borders
     * @param TableCells $cells
     * @return array<string, array{0: float, 1: array{0: float, 1: float, 2: float, 3?: float}, 2?: string}>
     */
    private static function removeCoveredBorders(array $borders, array $cells, int $rowCount, int $columnCount): array
    {
        $transparent = array_filter($borders, static fn(array $border): bool => isset($border[1][3]));
        if ($transparent === [] || $cells === []) {
            return $borders;
        }

        $open = [];
        foreach ($cells as $index => $row) {
            foreach ($row as $cell) {
                $edges = [
                    'top' => $index === 0,
                    'right' => $cell['column'] + $cell['columns'] >= $columnCount,
                    'bottom' => $index + $cell['rows'] >= $rowCount,
                    'left' => $cell['column'] === 0,
                ];
                foreach ($edges as $side => $isEdge) {
                    if ($isEdge && !isset($cell['borders'][$side])) {
                        $open[$side] = true;
                    }
                }
            }
        }

        return array_diff_key($borders, array_diff_key($transparent, $open));
    }

    /**
     * Get the transparent borders that the next cells draw too. Drawn twice, they would be darker.
     *
     * @param array{column: int, columns: int, rows: int, borders: array<string, array{0: float, 1: array{0: float, 1: float, 2: float, 3?: float}, 2?: string}>, ...} $cell
     * @param array<string, array<string, true>> $places Result of getTransparentBorders()
     * @return array<string, float> Widths by side
     */
    private static function getSharedBorders(array $cell, int $index, array $places): array
    {
        $shared = [];
        $column = $cell['column'] + $cell['columns'];
        $row = $index + $cell['rows'];
        $borders = $cell['borders'];

        for ($i = $index; isset($borders['right'][1][3], $places["$i-$column"]['left']); $i++) {
            if ($i === $row - 1) {
                $shared['right'] = $borders['right'][0];
                break;
            }
        }
        for ($i = $cell['column']; isset($borders['bottom'][1][3], $places["$row-$i"]['top']); $i++) {
            if ($i === $column - 1) {
                $shared['bottom'] = $borders['bottom'][0];
                break;
            }
        }

        return $shared;
    }

    /**
     * Get the width of a table that is not available to its columns.
     *
     * @param TableGrid $grid
     */
    private static function getUnusedWidth(array $grid): float
    {
        [, , $columnCount, $spacing] = $grid;

        return $spacing['left'] + $spacing['right'] + $spacing['horizontal'] * (max(1, $columnCount) + 1);
    }

    /**
     * Get the width of a table that does not have one: as wide as its content, if there is room.
     *
     * @param TableGrid $grid
     */
    private function getNaturalWidth(array $grid, float $width): float
    {
        $unused = self::getUnusedWidth($grid);
        $available = max(1.0, $width - $unused);
        [, $maximum, , $shares] = $this->getColumnLimits($grid, $available, false);
        // Without some room to spare, rounding could break a line.
        $wanted = array_sum($maximum) + 0.01;
        $rest = 0.0;
        foreach ($maximum as $column => $max) {
            if (isset($shares[$column])) {
                $wanted = max($wanted, $max / $shares[$column]);
            } else {
                $rest += $max;
            }
        }
        $free = 1.0 - array_sum($shares);
        if ($shares !== [] && $rest > 0) {
            $wanted = $free > 0.001 ? max($wanted, $rest / $free) : $available;
        }

        return min($width, $wanted + $unused);
    }

    /**
     * Get the narrowest and the preferred width of each column.
     *
     * @param TableGrid $grid
     * @param float $width Width that is available to the columns
     * @param bool $usePercentages Whether $width is the width of the table, so that percentages have a meaning
     *
     * @return array{non-empty-list<float>, non-empty-list<float>, array<int, float>, array<int, float>}
     *     Minimum, maximum, widths given by the document, and percentages from 0 to 1 that were not used
     */
    private function getColumnLimits(array $grid, float $width, bool $usePercentages): array
    {
        [$cells, , $columnCount, $spacing] = $grid;
        $count = max(1, $columnCount);
        $minimum = $maximum = array_fill(0, $count, 1.0);
        $fixed = $shares = [];
        $spanning = [];

        foreach ($cells as $row) {
            foreach ($row as $cell) {
                [$min, $max] = $this->measure($cell['children'], $cell['style'], $width);
                $padding = $cell['padding']['left'] + $cell['padding']['right'];
                $min += $padding;
                $max += $padding;
                if ($cell['columns'] > 1) {
                    $gaps = $spacing['horizontal'] * ($cell['columns'] - 1);
                    $spanning[] = [$cell['column'], $cell['columns'], $min - $gaps, $max - $gaps];
                    continue;
                }

                $column = $cell['column'];
                $minimum[$column] = max($minimum[$column], $min);
                $maximum[$column] = max($maximum[$column], $max);
                if (!$usePercentages && str_ends_with(trim($cell['width']), '%')) {
                    $share = (float) trim($cell['width']) / 100;
                    if ($share > 0) {
                        $shares[$column] = min(1.0, max($shares[$column] ?? 0.0, $share));
                    }
                    continue;
                }
                $wanted = Css::length($cell['width'], $cell['style']->fontSize, $cell['style']->rootSize, $width);
                if ($wanted !== null && $wanted > 0) {
                    $fixed[$column] = min($width, max($fixed[$column] ?? 0.0, $wanted));
                }
            }
        }

        foreach ($fixed as $column => $wanted) {
            $maximum[$column] = max($minimum[$column], $wanted);
        }
        foreach ($spanning as [$column, $columns, $min, $max]) {
            $missingMin = $min - array_sum(array_slice($minimum, $column, $columns));
            $missingMax = $max - array_sum(array_slice($maximum, $column, $columns));
            for ($i = $column; $i < $column + $columns; $i++) {
                $minimum[$i] += max(0.0, $missingMin / $columns);
                $maximum[$i] = max($minimum[$i], $maximum[$i] + max(0.0, $missingMax / $columns));
            }
        }

        return [array_values($minimum), array_values($maximum), $fixed, $shares];
    }

    /**
     * Distribute the width of a table over its columns.
     *
     * @param TableGrid $grid
     * @return array{non-empty-list<float>, float} Widths, and the part of the spacing that there is room for
     */
    private function getColumnWidths(array $grid, float $tableWidth): array
    {
        $unused = self::getUnusedWidth($grid);
        $width = max(1.0, $tableWidth - $unused);
        [$minimum, $maximum, $fixed] = $this->getColumnLimits($grid, $width, true);
        $count = count($minimum);
        $minimumSum = array_sum($minimum);
        // Rather give up the space between the cells than break words.
        $width = max($width, min($tableWidth, $minimumSum));
        $scale = $unused > 0 ? max(0.0, min(1.0, ($tableWidth - $width) / $unused)) : 1.0;
        $maximumSum = array_sum($maximum);
        $result = [];
        $limit = $minimumSum > $width ? self::getLimit($minimum, $width) : INF;

        foreach ($minimum as $column => $min) {
            $max = $maximum[$column];
            if ($minimumSum >= $width) {
                $result[] = min($min, $limit);
            } elseif ($maximumSum > $width) {
                $result[] = $min + ($width - $minimumSum) * ($max - $min) / ($maximumSum - $minimumSum);
            } elseif (count($fixed) < $count) {
                // Columns without a width of their own share the free space
                $flexible = $maximumSum - array_sum(array_intersect_key($maximum, $fixed));
                $result[] = isset($fixed[$column]) ? $max : $max + ($width - $maximumSum) * $max / $flexible;
            } else {
                $result[] = $max * $width / $maximumSum;
            }
        }

        return [$result, $scale];
    }

    /**
     * Get the largest width with which columns that are too wide fit next to the others.
     *
     * Only the columns with the longest words get less than they need.
     *
     * @param non-empty-list<float> $widths
     */
    private static function getLimit(array $widths, float $available): float
    {
        sort($widths);
        $count = count($widths);
        foreach ($widths as $index => $width) {
            if ($width * ($count - $index) >= $available) {
                return $available / ($count - $index);
            }
            $available -= $width;
        }

        return INF;
    }

    /**
     * Get the narrowest and the preferred width of content.
     *
     * @param list<HtmlElement> $children
     * @return array{float, float}
     */
    private function measure(array $children, ComputedStyle $style, float $width): array
    {
        $minimum = $maximum = 0.0;
        $inline = [];

        foreach ([...$children, null] as $child) {
            if ($child !== null && !$this->isBlockLevel($child)) {
                $inline[] = $child;
                continue;
            }
            if ($inline !== []) {
                $runs = [];
                $space = true;
                $this->collectRuns($inline, $style, $width, $runs, $space, true);
                [$min, $max] = $this->breaker->measure($runs);
                $minimum = max($minimum, $min);
                $maximum = max($maximum, $max);
                $inline = [];
            }
            if ($child === null) {
                continue;
            }

            [$min, $max] = $this->measureBlock($child, $style, $width);
            $minimum = max($minimum, $min);
            $maximum = max($maximum, $max);
        }

        return [$minimum, $maximum];
    }

    /**
     * @return array{float, float}
     */
    private function measureBlock(HtmlElement $element, ComputedStyle $parent, float $width): array
    {
        $key = spl_object_id($element) . '-' . round($width);
        if (isset($this->measureCache[$key])) {
            return $this->measureCache[$key];
        }

        $css = $this->getCss($element);
        if (strtolower($css['display'] ?? '') === 'none') {
            return [0.0, 0.0];
        }
        $style = $parent->derive($element->getTagName(), $css, null, $this->getMaxFontSize());

        if ($element->isImage()) {
            $runs = [];
            $space = true;
            $this->collectRuns([$element], $parent, $width, $runs, $space);
            $result = $this->breaker->measure($runs);
        } elseif ($this->isTable($element)) {
            $grid = $this->buildGrid($element, $style);
            $unused = self::getUnusedWidth($grid);
            [$minimum] = $this->getColumnLimits($grid, max(1.0, $width - $unused), false);
            $narrowest = array_sum($minimum) + $unused;
            $result = [$narrowest, max($narrowest, $this->getNaturalWidth($grid, $width))];
        } else {
            $result = $this->measure($this->getChildren($element, $style), $style, $width);
            $frame = $this->getFrameWidth($css, $style);
            $result = [$result[0] + $frame, $result[1] + $frame];
        }

        // A percentage depends on the width that is looked for here.
        $wanted = $element->isImage() ? null : $this->getGivenWidth($element, $css, $style, null);
        if ($wanted !== null) {
            $result = [max($result[0], min($width, $wanted)), max($result[0], min($width, $wanted))];
        }
        $narrowest = $element->isImage() ? null : Css::length($css['min-width'] ?? '', $style->fontSize, $style->rootSize, null);
        if ($narrowest !== null && $narrowest > 0) {
            if (!$this->isTable($element) && strtolower(trim($css['box-sizing'] ?? '')) !== 'border-box') {
                $narrowest += $this->getFrameWidth($css, $style);
            }
            $narrowest = min($width, $narrowest);
            $result = [max($result[0], $narrowest), max($result[1], $narrowest)];
        }
        $margins = $element->isImage() ? 0.0 : self::getSpace($css, $style, ['margin-left', 'margin-right'], 0.0);
        $result = [$result[0] + $margins, $result[1] + $margins];

        return $this->measureCache[$key] = $result;
    }

    /**
     * Get children, with the content of elements built without a text child.
     *
     * @return list<HtmlElement>
     */
    private function getChildren(HtmlElement $element, ComputedStyle $style): array
    {
        $children = $this->childrenCache[spl_object_id($element)] ??= $this->completeTables(array_values($element->getChildren()));
        if ($children === [] && $element->getContent() !== '') {
            return [new HtmlElement('text', $element->getContent())];
        }

        // The first line feed after <pre> is not part of the text
        if ($element->getTagName() === 'pre' && $style->preservesSpaces() && isset($children[0]) && $children[0]->isText()) {
            $text = preg_replace('/^\r?\n/', '', $children[0]->getContent()) ?? '';
            $children[0] = new HtmlElement('text', self::expandTabs($text));
        }

        return $children;
    }

    /**
     * Check if an element starts on a new line, or contains one that does.
     */
    private function isBlockLevel(HtmlElement $element): bool
    {
        $tag = $element->getTagName();
        if ($tag === 'text' || $tag === 'br') {
            return false;
        }

        $id = spl_object_id($element);
        if (isset($this->blockCache[$id])) {
            return $this->blockCache[$id];
        }

        $css = $this->getCss($element);
        $display = strtolower($css['display'] ?? '');
        $result = match (true) {
            $display === 'none' => false,
            $this->isOutOfFlow($element), $this->getFloat($element) !== null, $this->isInlineBox($element) => false,
            in_array($display, ['block', 'list-item', 'flex', 'grid', 'table', 'flow-root'], true) => true,
            str_starts_with($display, 'table-') => true,
            str_starts_with($display, 'inline') && !$element->isTable() => false,
            default => $element->isBlock() || $element->isTable(),
        };
        foreach ($result || $tag === 'img' || $display === 'none' || $this->isInlineBox($element) || $this->isOutOfFlow($element) || $this->getFloat($element) !== null ? [] : $element->getChildren() as $child) {
            if ($this->isBlockLevel($child)) {
                $result = true;
                break;
            }
        }

        return $this->blockCache[$id] = $result;
    }

    /**
     * Check if an element is laid out as a table, including "display: table".
     */
    private function isTable(HtmlElement $element): bool
    {
        return $element->isTable() || in_array(strtolower($this->getCss($element)['display'] ?? ''), ['table', 'inline-table'], true);
    }

    /**
     * Check if an element is a block that is placed in a line.
     */
    private function isInlineBox(HtmlElement $element): bool
    {
        return !$element->isImage() && in_array(
            strtolower($this->getCss($element)['display'] ?? ''),
            ['inline-block', 'inline-table', 'inline-flex', 'inline-grid'],
            true,
        );
    }

    /**
     * Get the declarations of an element, without shorthands.
     *
     * @return array<string, string>
     */
    private function getCss(HtmlElement $element): array
    {
        $id = spl_object_id($element);
        if (isset($this->cssCache[$id])) {
            return $this->cssCache[$id];
        }

        $css = array_replace($this->defaultStyles[$element->getTagName()] ?? [], Css::expand($element->getStyles()));
        $display = strtolower($css['display'] ?? '');
        if (
            str_starts_with($display, 'table-') && (in_array(strtolower($css['float'] ?? ''), ['left', 'right'], true)
                || in_array(strtolower($css['position'] ?? ''), ['fixed', 'absolute'], true))
        ) {
            $display = $css['display'] = 'block';
        }
        if (($element->isImage() || $element->getTagName() === 'br') && str_contains($display, 'table')) {
            // These have no content that could be a part of a table.
            $css['display'] = $display === 'table' ? 'block' : 'inline';
        }

        return $this->cssCache[$id] = $css;
    }

    /**
     * @param array<string, string> $css
     * @return array<string, array{0: float, 1: array{0: float, 1: float, 2: float, 3?: float}, 2?: string}> Width, color and "dashed" or "dotted" by side
     */
    private function getBorders(array $css, ComputedStyle $style): array
    {
        $borders = [];

        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $type = strtolower($css["border-$side-style"] ?? 'none');
            if ($type === 'none' || $type === 'hidden') {
                continue;
            }
            $value = strtolower($css["border-$side-width"] ?? 'medium');
            $width = match ($value) {
                'thin' => 0.75,
                'medium' => 2.25,
                'thick' => 3.75,
                default => Css::length($value, $style->fontSize, $style->rootSize) ?? 0.0,
            };
            $value = strtolower($css["border-$side-color"] ?? 'currentcolor');
            $color = $value === 'currentcolor' ? $style->color : CssColor::parse($value);
            if ($width > 0 && $color !== null) {
                $borders[$side] = $type === 'dashed' || $type === 'dotted'
                    ? [min($width, 100.0), $color, $type]
                    : [min($width, 100.0), $color];
            }
        }

        return $borders;
    }

    private function getHref(HtmlElement $element): ?string
    {
        $href = trim($element->getHref() ?? '');

        return $href === '' ? null : $href;
    }

    /**
     * Get the largest font size for which a line fits on a page.
     */
    private function getMaxFontSize(): float
    {
        return $this->contentHeight / 2;
    }

    private function applyMargin(): void
    {
        $this->y += $this->pendingMargin;
        $this->pendingMargin = 0.0;
        $this->contentTop ??= $this->y;
    }

    private function addPageBreak(): void
    {
        $this->applyMargin();
        $this->canvas->addPageBreak($this->y);
        // Content after the break starts below it, even if it has no height
        $this->y += 0.01;
        $this->keepFrom = null;
    }

    /**
     * Keep a heading or the start of a box on the same page as the line just added.
     */
    private function keep(): void
    {
        if ($this->keepFrom !== null) {
            $this->canvas->keepTogether($this->keepFrom, $this->y);
            $this->keepFrom = null;
        }
    }

    private static function isForcedBreak(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['always', 'page', 'left', 'right', 'recto', 'verso'], true);
    }

    private static function parseNumber(?string $value): ?int
    {
        return preg_match('/^-?\d{1,9}$/D', $value ?? '') === 1 ? (int) $value : null;
    }

    private static function pixels(?string $value): string
    {
        $value = trim($value ?? '');

        return is_numeric($value) ? $value . 'px' : $value;
    }

    private static function expandTabs(string $text): string
    {
        if (!str_contains($text, "\t")) {
            return $text;
        }

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $result = '';
            foreach (explode("\t", $line) as $index => $part) {
                if ($index > 0) {
                    $result .= str_repeat(' ', 8 - mb_strlen($result, 'UTF-8') % 8);
                }
                $result .= $part;
            }
            $lines[] = $result;
        }

        return implode("\n", $lines);
    }

    /**
     * Format the marker of a list item.
     *
     * @internal Also used for Office documents
     */
    public static function formatMarker(string $type, int $number): string
    {
        if (in_array($type, ['lower-alpha', 'upper-alpha', 'lower-latin', 'upper-latin'], true) && $number > 0) {
            $text = '';
            for ($i = $number; $i > 0; $i = intdiv($i - 1, 26)) {
                $text = chr(97 + ($i - 1) % 26) . $text;
            }

            return (str_starts_with($type, 'upper') ? strtoupper($text) : $text) . '.';
        }

        if (($type === 'lower-roman' || $type === 'upper-roman') && $number > 0 && $number < 4000) {
            $text = '';
            $rest = $number;
            $digits = [
                'm' => 1000, 'cm' => 900, 'd' => 500, 'cd' => 400, 'c' => 100, 'xc' => 90,
                'l' => 50, 'xl' => 40, 'x' => 10, 'ix' => 9, 'v' => 5, 'iv' => 4, 'i' => 1,
            ];
            foreach ($digits as $digit => $value) {
                $text .= str_repeat($digit, intdiv($rest, $value));
                $rest %= $value;
            }

            return ($type === 'upper-roman' ? strtoupper($text) : $text) . '.';
        }

        return match ($type) {
            'none' => '',
            'disc', 'circle', 'square' => "\u{2022}",
            default => $number . '.',
        };
    }
}
