<?php

declare(strict_types=1);

namespace PdfLib\Html;

use PdfLib\Content\Image\Image;
use PdfLib\Page\PageSize;

/**
 * Calculates element positions and handles page breaks.
 *
 * Blocks are placed below each other and text is wrapped with the widths of the
 * fonts. Floats, positioning, flexbox and grid are not supported: their content
 * is laid out as normal blocks.
 *
 * @phpstan-type TableCells array<int, list<array{column: int, columns: int, rows: int, style: ComputedStyle,
 *     children: list<HtmlElement>, background: array{float, float, float}|null,
 *     borders: array<string, array{float, array{float, float, float}}>,
 *     padding: array<string, float>, align: string, width: string}>>
 * @phpstan-type TableSpacing array{separate: bool, horizontal: float, vertical: float, top: float, right: float, bottom: float, left: float}
 * @phpstan-type TableGrid array{TableCells, list<float>, int, TableSpacing}
 */
class LayoutEngine
{
    private const MAX_COLUMNS = 1000;
    private const MAX_NESTED_TABLES = 20;
    private const MINIMUM_WIDTH = 24.0;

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

    /** @var array<int, array<string, string>> Declarations by object ID of the element */
    private array $cssCache = [];

    /** @var array<int, bool> */
    private array $blockCache = [];

    /** @var array<string, array{float, float}> */
    private array $measureCache = [];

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
        $this->cssCache = $this->blockCache = $this->measureCache = [];

        $style = new ComputedStyle();
        $style->fontFamily = $this->defaultFontFamily;
        $style->fontSize = $style->rootSize = $this->defaultFontSize;
        $style = $style->derive('body', array_replace($this->defaultStyles['body'] ?? [], $this->rootStyles), null, $this->getMaxFontSize());

        $this->layoutChildren(array_values($elements), $style, 0.0, $this->contentWidth);

        return $this->canvas->paginate(
            $this->pageSize->getWidth(),
            $this->pageSize->getHeight(),
            $this->marginLeft,
            $this->pageSize->getHeight() - $this->marginTop,
            $this->contentHeight,
            $this->maxPages,
        );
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
            if (!$this->isBlockLevel($child)) {
                $inline[] = $child;
                continue;
            }

            if ($inline !== []) {
                $this->layoutInline($inline, $style, $x, $width, $indent);
                $inline = [];
            }

            if ($child->isListItem()) {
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
     */
    private function layoutBlock(HtmlElement $element, ComputedStyle $parent, float $x, float $width, int $itemNumber = 1): void
    {
        $tag = $element->getTagName();
        $css = $this->getCss($element);
        if (strtolower($css['display'] ?? '') === 'none') {
            return;
        }

        $style = $parent->derive($tag, $css, $this->getHref($element), $this->getMaxFontSize());

        if (self::isForcedBreak($css['break-before'] ?? '')) {
            $this->addPageBreak();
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

        $wanted = Css::length($css['width'] ?? self::pixels($element->getAttribute('width')), $style->fontSize, $style->rootSize, $width);
        $available = $width - $left - $right;
        $room = $available;
        $grid = $tag === 'table' ? $this->buildGrid($element, $style) : null;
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
        if ($room < min(self::MINIMUM_WIDTH, $width)) {
            // Too many nested margins: use all there is
            $left = $paddingLeft = $paddingRight = 0.0;
            $available = $width;
        }

        $this->pendingMargin = max($this->pendingMargin, $length('margin-top'));

        if ($grid !== null) {
            $this->layoutTable($element, $grid, $style, $x + $left, $available, $background, $borders);
        } else {
            $box = null;
            $paddingTop = $length('padding-top') + ($borders['top'][0] ?? 0.0);
            $paddingBottom = $length('padding-bottom') + ($borders['bottom'][0] ?? 0.0);
            $isDecorated = $background !== null || $borders !== [];
            $height = min($this->contentHeight, $length('height'));

            if ($isDecorated || $paddingTop > 0 || $height > 0) {
                $this->applyMargin();
            }
            $top = $this->y;
            if ($isDecorated) {
                $box = new BoxDecoration($x + $left, $top, $available, $background, $borders);
                $this->canvas->addDecoration($box);
                $this->keepFrom ??= $top;
            }
            $this->y += $paddingTop;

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

            if ($isDecorated || $paddingBottom > 0) {
                $this->applyMargin();
            }
            $this->y += $paddingBottom;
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

        $this->pendingMargin = max($this->pendingMargin, $length('margin-bottom'));

        if (self::isForcedBreak($css['break-after'] ?? '')) {
            $this->addPageBreak();
        }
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
        $this->collectRuns($elements, $style, $width, $runs, $space);
        $this->layoutRuns($runs, $style, $x, $width, $indent);
    }

    /**
     * @param list<TextRun> $runs
     */
    private function layoutRuns(array $runs, ComputedStyle $style, float $x, float $width, float $indent = 0.0): void
    {
        $lines = $this->breaker->break($runs, $width, $indent);
        if ($lines === []) {
            return;
        }
        $this->applyMargin();

        foreach ($lines as $line) {
            $top = $this->y;
            $baseline = $top + $line->ascent;
            $offset = $x + $line->getOffset($width, $style->align);
            $elements = [];

            foreach ($this->markers as [$run, $right]) {
                $elements[] = self::createText($run, $run->text, max(-$this->marginLeft, $right - $this->breaker->getWidth($run, $run->text)), $baseline);
            }
            $this->markers = [];

            foreach ($line->segments as $segment) {
                array_push($elements, ...self::createSegment($segment, $offset, $baseline));
            }
            $this->y += min($line->getHeight(), $this->contentHeight);
            $this->canvas->addAtom($top, $this->y, $elements);
            $this->keep();
        }
    }

    /**
     * Collect the text of inline elements, with spaces collapsed.
     *
     * @param list<HtmlElement> $elements
     * @param list<TextRun> $runs
     * @param bool $space Whether the text so far ends with a space
     */
    private function collectRuns(array $elements, ComputedStyle $style, float $width, array &$runs, bool &$space): void
    {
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

            if ($tag === 'br') {
                $runs[] = $this->createRun("\n", $style);
                $space = true;
                continue;
            }

            $css = $this->getCss($element);
            if (strtolower($css['display'] ?? '') === 'none') {
                continue;
            }
            $child = $style->derive($tag, $css, $this->getHref($element), $this->getMaxFontSize());
            $child->background = CssColor::parse($css['background-color'] ?? '') ?? $style->background;

            if ($tag === 'img') {
                $run = $this->createImageRun($element, $css, $child, $width);
                if ($run !== null) {
                    $runs[] = $run;
                    $space = false;
                }
                continue;
            }

            $this->collectRuns($this->getChildren($element, $child), $child, $width, $runs, $space);
        }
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

        $scale = min(1.0, $width / $imageWidth, $maxHeight / $imageHeight, ($size('max-width', $width) ?? $width) / $imageWidth);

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

    private function createRun(string $text, ComputedStyle $style): TextRun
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

        return $element;
    }

    /**
     * Layout a table.
     *
     * @param TableGrid $grid
     * @param array{float, float, float}|null $background
     * @param array<string, array{float, array{float, float, float}}> $borders
     */
    private function layoutTable(
        HtmlElement $element,
        array $grid,
        ComputedStyle $style,
        float $x,
        float $width,
        ?array $background,
        array $borders,
    ): void {
        if (++$this->tableDepth > self::MAX_NESTED_TABLES) {
            throw new ConversionException('More than ' . self::MAX_NESTED_TABLES . ' tables are nested');
        }

        foreach ($element->getChildren() as $child) {
            if ($child->getTagName() === 'caption') {
                $this->layoutBlock($child, $style, $x, $width);
            }
        }

        [$cells, $rows, , $spacing] = $grid;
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
            );
            $this->canvas->addDecoration($box);
        }
        $this->y += $spacing['top'] + $spacing['vertical'];

        /** @var array<int, list<array{float, float, string, BoxDecoration, array{int, int, int}, array{int, int, int}}>> $open Cells by the row they end in */
        $open = [];
        $markers = $this->markers;
        $this->markers = [];
        $keepFrom = $this->keepFrom;

        foreach ($rows as $index => $minimumHeight) {
            $top = $this->y;
            $bottom = $top + $minimumHeight;

            foreach ($cells[$index] ?? [] as $cell) {
                $cellX = $x + $offsets[$cell['column']];
                $cellWidth = $offsets[$cell['column'] + $cell['columns']] - $offsets[$cell['column']] - $gap;
                $left = $inset($cell['borders'], 'left');
                $decoration = new BoxDecoration(
                    $cellX + $left,
                    $top + $inset($cell['borders'], 'top'),
                    max(0.0, $cellWidth - $left - $inset($cell['borders'], 'right')),
                    $cell['background'],
                    $cell['borders'],
                );
                $this->canvas->addDecoration($decoration);

                $this->y = $top + $cell['padding']['top'];
                $this->pendingMargin = 0.0;
                $this->keepFrom = null;
                $from = $this->canvas->mark();
                $left = min($cell['padding']['left'], $cellWidth / 4);
                $right = min($cell['padding']['right'], $cellWidth / 4);
                $this->layoutChildren($cell['children'], $cell['style'], $cellX + $left, $cellWidth - $left - $right);
                $contentBottom = max($this->y, $top + $cell['padding']['top'] + $cell['style']->fontSize) + $cell['padding']['bottom'];
                $open[$index + $cell['rows'] - 1][] = [
                    $top, $contentBottom, $cell['align'], $decoration, $from, $this->canvas->mark(),
                ];
            }

            foreach ($open[$index] ?? [] as $cell) {
                $bottom = max($bottom, $cell[1]);
            }
            foreach ($open[$index] ?? [] as [, $contentBottom, $align, $decoration, $from, $to]) {
                $decoration->bottom = max($decoration->top, $bottom - $inset($decoration->borders, 'bottom'));
                $free = $bottom - $contentBottom;
                if ($free > 0 && $align !== 'top') {
                    $this->canvas->shift($from, $to, $align === 'middle' ? $free / 2 : $free);
                }
            }
            unset($open[$index]);

            $this->y = $bottom + $spacing['vertical'];
            if ($index === array_key_last($rows)) {
                $this->y += $spacing['bottom'];
            }
            // The frame of the table stays with its first and last row.
            $this->canvas->keepTogether(
                $index === 0 ? $keepFrom ?? $start : $top,
                $box !== null && $index === array_key_last($rows) ? $this->y : $bottom,
            );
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
     * Assign table cells to rows and columns.
     *
     * @return TableGrid Cells by row, minimum row heights, the number of columns, and the space around the cells
     */
    private function buildGrid(HtmlElement $table, ComputedStyle $tableStyle): array
    {
        $sections = ['thead' => [], 'tbody' => [], 'tfoot' => []];
        foreach ($table->getChildren() as $child) {
            $tag = $child->getTagName();
            if ($tag === 'tr') {
                $sections['tbody'][] = [$child, $tableStyle, null, 'middle'];
            } elseif (isset($sections[$tag])) {
                $css = $this->getCss($child);
                $style = $tableStyle->derive($tag, $css, null, $this->getMaxFontSize());
                foreach ($child->getChildren() as $row) {
                    if ($row->isTableRow()) {
                        $sections[$tag][] = [
                            $row, $style, CssColor::parse($css['background-color'] ?? ''), $css['vertical-align'] ?? 'middle',
                        ];
                    }
                }
            }
        }
        $rows = array_merge($sections['thead'], $sections['tbody'], $sections['tfoot']);

        $cells = $heights = [];
        /** @var array<int, int> $occupied Row in which a column is free again */
        $occupied = [];
        /** @var array<int, true> $starts Columns in which a cell starts */
        $starts = [];
        $tablePadding = $table->getAttribute('cellpadding');
        $spacing = $this->getTableSpacing($this->getCss($table), $tableStyle);

        // A row that fills the page has to fit together with the space around it.
        $largestHeight = $this->contentHeight - $spacing['top'] - $spacing['bottom'] - 2 * $spacing['vertical'];

        foreach ($rows as $index => [$row, $sectionStyle, $sectionBackground, $sectionAlign]) {
            $css = $this->getCss($row);
            $rowStyle = $sectionStyle->derive('tr', $css, null, $this->getMaxFontSize());
            $rowBackground = CssColor::parse($css['background-color'] ?? '') ?? $sectionBackground;
            $heights[] = max(0.0, min($largestHeight, Css::length($css['height'] ?? '', $rowStyle->fontSize, $rowStyle->rootSize) ?? 0.0));
            $rowAlign = $css['vertical-align'] ?? $sectionAlign;
            $column = 0;

            foreach ($row->getChildren() as $cell) {
                if (!$cell->isTableCell()) {
                    continue;
                }
                while (($occupied[$column] ?? 0) > $index) {
                    $column++;
                }
                $columns = $cell->getColspan();
                $rowspan = min($cell->getRowspan(), count($rows) - $index);
                if ($cell->getAttribute('rowspan') === '0') {
                    $rowspan = count($rows) - $index;
                }
                if ($rowspan > 1) {
                    for ($i = $column; $i < $column + $columns; $i++) {
                        $occupied[$i] = $index + $rowspan;
                    }
                }

                $css = $this->getCss($cell);
                $defaults = $this->defaultStyles[$cell->getTagName()] ?? [];
                $style = $rowStyle->derive($cell->getTagName(), $css, null, $this->getMaxFontSize());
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
                $align = strtolower($css['vertical-align'] ?? $rowAlign);

                $cells[$index][] = [
                    'column' => $column,
                    'columns' => $columns,
                    'rows' => $rowspan,
                    'style' => $style,
                    'children' => $this->getChildren($cell, $style),
                    'background' => CssColor::parse($css['background-color'] ?? '') ?? $rowBackground,
                    'borders' => $borders,
                    'padding' => $padding,
                    'align' => in_array($align, ['middle', 'bottom'], true) ? $align : 'top',
                    'width' => $css['width'] ?? self::pixels($cell->getAttribute('width')),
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

        return [$cells, $heights, count($starts), $spacing];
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

        foreach ($minimum as $column => $min) {
            $max = $maximum[$column];
            if ($minimumSum >= $width) {
                $result[] = $min * $width / $minimumSum;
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
                $this->collectRuns($inline, $style, $width, $runs, $space);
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
        } elseif ($element->getTagName() === 'table') {
            $grid = $this->buildGrid($element, $style);
            $unused = self::getUnusedWidth($grid);
            [$minimum] = $this->getColumnLimits($grid, max(1.0, $width - $unused), false);
            $narrowest = array_sum($minimum) + $unused;
            $result = [$narrowest, max($narrowest, $this->getNaturalWidth($grid, $width))];
        } else {
            $result = $this->measure($this->getChildren($element, $style), $style, $width);
            foreach (['margin-left', 'margin-right', 'padding-left', 'padding-right'] as $property) {
                $space = max(0.0, Css::length($css[$property] ?? '0', $style->fontSize, $style->rootSize, 0.0) ?? 0.0);
                $result[0] += $space;
                $result[1] += $space;
            }
        }

        // A percentage depends on the width that is looked for here.
        $given = trim($css['width'] ?? self::pixels($element->getAttribute('width')));
        $wanted = $element->isImage() || str_ends_with($given, '%')
            ? null
            : Css::length($given, $style->fontSize, $style->rootSize, $width);
        if ($wanted !== null && $wanted > 0) {
            $result = [max($result[0], min($width, $wanted)), max($result[0], min($width, $wanted))];
        }

        return $this->measureCache[$key] = $result;
    }

    /**
     * Get children, with the content of elements built without a text child.
     *
     * @return list<HtmlElement>
     */
    private function getChildren(HtmlElement $element, ComputedStyle $style): array
    {
        $children = array_values($element->getChildren());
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
            in_array($display, ['block', 'list-item', 'flex', 'grid', 'table', 'flow-root'], true) => true,
            str_starts_with($display, 'inline') && !$element->isTable() => false,
            default => $element->isBlock() || $element->isTable(),
        };
        foreach ($result || $tag === 'img' || $display === 'none' ? [] : $element->getChildren() as $child) {
            if ($this->isBlockLevel($child)) {
                $result = true;
                break;
            }
        }

        return $this->blockCache[$id] = $result;
    }

    /**
     * Get the declarations of an element, without shorthands.
     *
     * @return array<string, string>
     */
    private function getCss(HtmlElement $element): array
    {
        return $this->cssCache[spl_object_id($element)] ??= array_replace(
            $this->defaultStyles[$element->getTagName()] ?? [],
            Css::expand($element->getStyles()),
        );
    }

    /**
     * @param array<string, string> $css
     * @return array<string, array{float, array{float, float, float}}> Width and color by side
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
                $borders[$side] = [min($width, 100.0), $color];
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
