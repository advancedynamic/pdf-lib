<?php

declare(strict_types=1);

namespace PdfLib\Import\Pptx;

use DOMElement;
use PdfLib\Content\Image\Image;
use PdfLib\Html\ConversionException;
use PdfLib\Html\CssColor;
use PdfLib\Html\FontResolver;
use PdfLib\Html\LayoutEngine;
use PdfLib\Html\TextRun;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\OfficePackage;

/**
 * Reads the slides of a PPTX file.
 *
 * Positions and formats that a slide does not set come from its layout, then
 * from the slide master.
 *
 * @internal
 */
final class PptxReader
{
    private const EMU = 12700.0;
    private const MAX_SIZE = 14400.0;
    private const MAX_SHAPES = 100_000;
    private const MAX_TABLE_COLUMNS = 1000;

    private const COLOR_MAP = [
        'bg1' => 'lt1', 'tx1' => 'dk1', 'bg2' => 'lt2', 'tx2' => 'dk2',
    ];

    private string $part;
    private DOMElement $presentation;
    private int $textBytes = 0;
    private int $shapeCount = 0;

    /** @var array<string, array<string, array<string, DOMElement>>> Placeholders by part and "idx", "type" or "kind" */
    private array $placeholders = [];

    /** @var array<string, ?DOMElement> Layouts, masters and themes by part name */
    private array $roots = [];

    /** @var array<string, array<string, array{float, float, float}>> Theme colors by master */
    private array $themes = [];

    /** Parts of the slide that is being read */
    private ?string $layoutPart = null;
    private ?string $masterPart = null;
    private int $slideNumber = 0;

    public function __construct(
        private readonly OfficePackage $package,
        private readonly OfficeLimits $limits,
        private readonly FontResolver $fonts,
        private readonly string $defaultFontFamily,
        private readonly float $defaultFontSize,
    ) {
        $this->part = $package->findTarget('', 'officeDocument') ?? 'ppt/presentation.xml';
        $root = $package->getDocument($this->part)?->documentElement;
        if ($root === null) {
            throw new ConversionException('Invalid PPTX file: missing presentation.xml');
        }
        $this->presentation = $root;
    }

    /**
     * Get the width and height of the slides in points.
     *
     * @return array{float, float}
     */
    public function getSlideSize(): array
    {
        $size = self::child($this->presentation, 'sldSz');
        $width = $size === null ? 0.0 : self::emu($size, 'cx');
        $height = $size === null ? 0.0 : self::emu($size, 'cy');

        return $width >= 1 && $height >= 1 ? [$width, $height] : [720.0, 540.0];
    }

    /**
     * Read slides in the order of the presentation.
     *
     * @param array<int> $numbers Slides to read, starting at 1, empty for all
     * @return \Generator<int, array{background: array{float, float, float}|null, shapes: list<PptxShape>}> By slide number
     */
    public function read(array $numbers): \Generator
    {
        $list = self::child($this->presentation, 'sldIdLst');
        $number = 0;

        foreach ($list === null ? [] : self::children($list, 'sldId') as $slide) {
            $number++;
            if ($numbers !== [] && !in_array($number, $numbers, true)) {
                continue;
            }

            // Only the relationship tells which file belongs to the slide
            $id = $slide->getAttributeNS(OfficePackage::RELATIONSHIPS, 'id');
            $part = $id === ''
                ? dirname($this->part) . "/slides/slide$number.xml"
                : $this->package->getTarget($this->part, $id);
            $root = $part === null ? null : $this->package->getDocument($part)?->documentElement;
            if ($part === null || $root === null) {
                throw new ConversionException("Slide $number not found in the file");
            }

            yield $number => $this->readSlide($part, $root, $number);
        }
    }

    /**
     * @return array{background: array{float, float, float}|null, shapes: list<PptxShape>}
     */
    private function readSlide(string $part, DOMElement $slide, int $number): array
    {
        $this->slideNumber = $number;
        $this->layoutPart = $this->package->findTarget($part, 'slideLayout');
        $this->masterPart = $this->layoutPart === null ? null : $this->package->findTarget($this->layoutPart, 'slideMaster');
        $layout = $this->getRoot($this->layoutPart);
        $master = $this->getRoot($this->masterPart);

        $background = $backgroundPicture = null;
        $shapes = [];
        foreach ([[$master, $this->masterPart], [$layout, $this->layoutPart], [$slide, $part]] as [$root, $rootPart]) {
            if ($root === null || $rootPart === null) {
                continue;
            }
            $content = self::child($root, 'cSld');
            if ($content === null) {
                continue;
            }

            $fill = self::child($content, 'bg');
            if ($fill !== null) {
                $picture = null;
                foreach ($fill->childNodes as $node) {
                    if ($node instanceof DOMElement) {
                        $background = $this->readFill($node) ?? $this->readColor($node) ?? $background;
                        $picture = $this->readPicture($node, $rootPart) ?? $picture;
                    }
                }
                if ($picture !== null) {
                    [$width, $height] = $this->getSlideSize();
                    $shape = new PptxShape(0.0, 0.0, $width, $height);
                    $shape->image = $picture;
                    $backgroundPicture = $shape;
                }
            }

            $isHidden = ($root === $master && $layout?->getAttribute('showMasterSp') === '0')
                || ($root !== $slide && $slide->getAttribute('showMasterSp') === '0');
            $tree = self::child($content, 'spTree');
            if ($tree !== null && !$isHidden) {
                $this->readShapes($tree, $rootPart, [1.0, 0.0, 1.0, 0.0], $root === $slide, $shapes);
            }
        }

        return ['background' => $background, 'shapes' => $backgroundPicture === null ? $shapes : [$backgroundPicture, ...$shapes]];
    }

    /**
     * @param array{float, float, float, float} $transform Scale and offset for x, then for y
     * @param bool $isSlide False for layouts and masters, whose placeholders are not shown
     * @param list<PptxShape> $shapes
     */
    private function readShapes(DOMElement $parent, string $part, array $transform, bool $isSlide, array &$shapes): void
    {
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if (++$this->shapeCount > self::MAX_SHAPES) {
                throw self::createShapeLimitException();
            }
            switch ($node->localName) {
                case 'sp':
                case 'cxnSp':
                case 'pic':
                    $placeholder = self::descendant($node, ['*', 'nvPr', 'ph']);
                    if ($isSlide || $placeholder === null) {
                        $shape = $this->readShape($node, $placeholder, $part, $transform);
                        if ($shape !== null) {
                            $shapes[] = $shape;
                        }
                    }
                    break;

                case 'grpSp':
                    $xfrm = self::descendant($node, ['grpSpPr', 'xfrm']);
                    $this->readShapes($node, $part, self::combine($transform, $xfrm), $isSlide, $shapes);
                    break;

                case 'graphicFrame':
                    $table = self::descendant($node, ['graphic', 'graphicData', 'tbl']);
                    $xfrm = self::child($node, 'xfrm');
                    if ($table !== null && $xfrm !== null) {
                        array_push($shapes, ...$this->readTable($table, $xfrm, $transform));
                    }
                    break;

                case 'AlternateContent':
                    $choice = self::child($node, 'Choice') ?? self::child($node, 'Fallback');
                    if ($choice !== null) {
                        $this->readShapes($choice, $part, $transform, $isSlide, $shapes);
                    }
                    break;
            }
        }
    }

    /**
     * @param array{float, float, float, float} $transform
     */
    private function readShape(DOMElement $node, ?DOMElement $placeholder, string $part, array $transform): ?PptxShape
    {
        $parents = $placeholder === null ? [] : $this->findPlaceholders($placeholder);
        $sources = [$node, ...$parents];

        $xfrm = null;
        foreach ($sources as $source) {
            $xfrm ??= self::descendant($source, ['spPr', 'xfrm']);
        }
        $shape = self::createShape($xfrm, $transform);

        foreach ($sources as $source) {
            $properties = self::child($source, 'spPr');
            if ($properties === null) {
                continue;
            }
            $geometry = self::child($properties, 'prstGeom')?->getAttribute('prst') ?? '';
            if ($geometry === 'ellipse') {
                $shape->geometry = PptxShape::ELLIPSE;
            } elseif ($geometry === 'line' || str_contains($geometry, 'Connector')) {
                $shape->geometry = PptxShape::LINE;
                $shape->isRising = ($xfrm?->getAttribute('flipH') === '1') !== ($xfrm?->getAttribute('flipV') === '1');
            }

            $shape->fill ??= $this->readFill($properties);
            $line = self::child($properties, 'ln');
            if ($line !== null && $shape->stroke === null) {
                $shape->stroke = $this->readFill($line);
                $shape->strokeWidth = $line->hasAttribute('w') ? max(0.1, min(100.0, self::emu($line, 'w'))) : 0.75;
            }
        }

        $style = self::child($node, 'style');
        $properties = self::child($node, 'spPr');
        $color = null;
        if ($style !== null && $properties !== null) {
            $reference = self::child($style, 'fillRef');
            if ($reference !== null && $reference->getAttribute('idx') !== '0' && !self::hasFill($properties)) {
                $shape->fill = $this->readColor($reference);
            }
            $reference = self::child($style, 'lnRef');
            $line = self::child($properties, 'ln');
            if ($reference !== null && $reference->getAttribute('idx') !== '0' && ($line === null || !self::hasFill($line))) {
                $shape->stroke = $this->readColor($reference);
            }
            $reference = self::child($style, 'fontRef');
            $color = $reference === null ? null : $this->readColor($reference);
        }

        if ($node->localName === 'pic') {
            $shape->image = $this->readPicture($node, $part);
        }

        $body = self::child($node, 'txBody');
        if ($body !== null) {
            $this->readText($shape, $body, $placeholder, $parents, $color);
        }

        return $shape->paragraphs === [] && $shape->fill === null && $shape->stroke === null && $shape->image === null ? null : $shape;
    }

    /**
     * Find the placeholder a shape is based on, in the layout and in the master.
     *
     * @return list<DOMElement>
     */
    private function findPlaceholders(DOMElement $placeholder): array
    {
        $result = [];
        $type = $placeholder->getAttribute('type');
        $index = $placeholder->getAttribute('idx');

        foreach ([$this->layoutPart, $this->masterPart] as $level => $part) {
            $candidates = $part === null ? [] : $this->getPlaceholders($part);
            if ($level === 0) {
                // The index connects a slide with its layout
                $best = ($index === '' ? null : $candidates['idx']["#$index"] ?? null)
                    ?? ($index === '' || $type !== '' ? $candidates['type']["#$type"] ?? null : null);
            } else {
                $best = $candidates['type']["#$type"] ?? $candidates['kind']['#' . self::getPlaceholderKind($type)] ?? null;
            }
            if ($best !== null) {
                $result[] = $best;
                // The master knows only the types, and the layout can be more precise
                $type = self::descendant($best, ['*', 'nvPr', 'ph'])?->getAttribute('type') ?: $type;
            }
        }

        return $result;
    }

    /**
     * Get the placeholders of a layout or master. The first one of each type counts.
     *
     * @return array<string, array<string, DOMElement>>
     */
    private function getPlaceholders(string $part): array
    {
        if (!isset($this->placeholders[$part])) {
            $root = $this->getRoot($part);
            $tree = $root === null ? null : self::descendant($root, ['cSld', 'spTree']);
            $result = [];
            foreach ($tree === null ? [] : self::children($tree, 'sp') as $shape) {
                $placeholder = self::descendant($shape, ['*', 'nvPr', 'ph']);
                if ($placeholder !== null) {
                    $type = $placeholder->getAttribute('type');
                    $result['idx']['#' . $placeholder->getAttribute('idx')] ??= $shape;
                    $result['type']['#' . $type] ??= $shape;
                    $result['kind']['#' . self::getPlaceholderKind($type)] ??= $shape;
                }
            }
            $this->placeholders[$part] = $result;
        }

        return $this->placeholders[$part];
    }

    private static function createShapeLimitException(): ConversionException
    {
        return new ConversionException('The slides have more than ' . self::MAX_SHAPES . ' shapes');
    }

    private static function getPlaceholderKind(string $type): string
    {
        return match ($type) {
            'title', 'ctrTitle' => 'title',
            'dt', 'ftr', 'sldNum', 'hdr' => $type,
            default => 'body',
        };
    }

    /**
     * @param list<DOMElement> $parents
     * @param array{float, float, float}|null $color Text color from the style of the shape
     */
    private function readText(PptxShape $shape, DOMElement $body, ?DOMElement $placeholder, array $parents, ?array $color): void
    {
        $scale = 1.0;
        $bodies = [$body];
        foreach ($parents as $parent) {
            $parentBody = self::child($parent, 'txBody');
            if ($parentBody !== null) {
                $bodies[] = $parentBody;
            }
        }
        foreach (array_reverse($bodies) as $source) {
            $properties = self::child($source, 'bodyPr');
            if ($properties === null) {
                continue;
            }
            $shape->anchor = $properties->getAttribute('anchor') ?: $shape->anchor;
            if ($properties->hasAttribute('anchorCtr')) {
                $shape->isCentered = in_array($properties->getAttribute('anchorCtr'), ['1', 'true'], true);
            }
            if ($properties->hasAttribute('wrap')) {
                $shape->wraps = $properties->getAttribute('wrap') !== 'none';
            }
            foreach (['lIns', 'tIns', 'rIns', 'bIns'] as $index => $name) {
                if ($properties->hasAttribute($name)) {
                    $shape->insets[$index] = max(0.0, min(1000.0, self::emu($properties, $name)));
                }
            }
            $fit = self::child($properties, 'normAutofit');
            $scale = $fit !== null && $fit->hasAttribute('fontScale') ? self::percent($fit->getAttribute('fontScale')) : 1.0;
        }
        $scale = max(0.1, min(1.0, $scale));

        // Formats by level, the most general one first
        $lists = [];
        $defaults = self::child($this->presentation, 'defaultTextStyle');
        if ($defaults !== null) {
            $lists[] = $defaults;
        }
        $master = $this->getRoot($this->masterPart);
        $styles = $master === null ? null : self::child($master, 'txStyles');
        if ($styles !== null) {
            $kind = $placeholder === null ? 'other' : self::getPlaceholderKind($placeholder->getAttribute('type'));
            $list = self::child($styles, in_array($kind, ['title', 'body'], true) ? $kind . 'Style' : 'otherStyle');
            if ($list !== null) {
                $lists[] = $list;
            }
        }
        foreach (array_reverse($bodies) as $source) {
            $list = self::child($source, 'lstStyle');
            if ($list !== null) {
                $lists[] = $list;
            }
        }

        $counters = [];
        foreach (self::children($body, 'p') as $node) {
            $shape->paragraphs[] = $this->readParagraph($node, $lists, $color, $scale, $counters);
        }

        // An empty text has no height
        foreach ($shape->paragraphs as $paragraph) {
            foreach ($paragraph->runs as $run) {
                if (trim($run->text) !== '') {
                    return;
                }
            }
        }
        $shape->paragraphs = [];
    }

    /**
     * @param list<DOMElement> $lists
     * @param array{float, float, float}|null $color
     * @param array<int, int> $counters Numbers by level
     */
    private function readParagraph(DOMElement $node, array $lists, ?array $color, float $scale, array &$counters): PptxParagraph
    {
        $own = self::child($node, 'pPr');
        $level = max(0, min(8, (int) ($own?->getAttribute('lvl') ?? 0)));
        $sources = [];
        foreach ($lists as $list) {
            foreach (['defPPr', 'lvl' . ($level + 1) . 'pPr'] as $name) {
                $source = self::child($list, $name);
                if ($source !== null) {
                    $sources[] = $source;
                }
            }
        }
        if ($own !== null) {
            $sources[] = $own;
        }

        $paragraph = new PptxParagraph();
        $format = ['size' => $this->defaultFontSize, 'family' => $this->defaultFontFamily, 'color' => $color ?? [0.0, 0.0, 0.0],
            'bold' => false, 'italic' => false, 'underline' => false, 'strike' => false, 'rise' => 0.0, 'caps' => false];
        $bullet = null;
        $lineHeight = 1.2;
        $before = $after = [0.0, 0.0];

        foreach ($sources as $source) {
            $paragraph->align = match ($source->getAttribute('algn')) {
                'ctr' => 'center',
                'r' => 'right',
                '' => $paragraph->align,
                default => 'left',
            };
            if ($source->hasAttribute('marL')) {
                $paragraph->marginLeft = max(0.0, min(self::MAX_SIZE, self::emu($source, 'marL')));
            }
            if ($source->hasAttribute('indent')) {
                $paragraph->indent = self::emu($source, 'indent');
            }
            foreach ($source->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                switch ($child->localName) {
                    case 'buNone':
                    case 'buChar':
                    case 'buAutoNum':
                    case 'buBlip':
                        $bullet = $child;
                        break;
                    case 'lnSpc':
                        $percent = self::child($child, 'spcPct');
                        $lineHeight = $percent === null ? 1.2 : 1.2 * max(0.5, min(5.0, self::percent($percent->getAttribute('val'))));
                        break;
                    case 'spcBef':
                        $before = self::readSpacing($child);
                        break;
                    case 'spcAft':
                        $after = self::readSpacing($child);
                        break;
                    case 'defRPr':
                        $inherited = $format['color'];
                        $format = $this->readFormat($child, $format);
                        if ($color !== null) {
                            // The style of the shape is more specific than the general formats
                            $format['color'] = $inherited;
                        }
                        break;
                }
            }
        }

        $first = $format;
        $hasText = false;
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement || !in_array($child->localName, ['r', 'br', 'fld'], true)) {
                continue;
            }
            $properties = self::child($child, 'rPr');
            $runFormat = $properties === null ? $format : $this->readFormat($properties, $format);
            $text = $child->localName === 'br' ? "\n" : self::child($child, 't')?->textContent ?? '';
            if ($child->getAttribute('type') === 'slidenum') {
                $text = (string) $this->slideNumber;
            }
            $this->textBytes += strlen($text);
            if ($this->textBytes > $this->limits->maxTextBytes) {
                throw new ConversionException('The presentation has too much text, see OfficeLimits');
            }
            if ($text !== '') {
                if (!$hasText) {
                    $first = $runFormat;
                }
                $hasText = $hasText || $child->localName !== 'br';
                $paragraph->runs[] = $this->createRun($text, $runFormat, $scale, $lineHeight);
            }
        }
        if ($paragraph->runs === []) {
            $properties = self::child($node, 'endParaRPr');
            $paragraph->runs[] = $this->createRun("\n", $properties === null ? $format : $this->readFormat($properties, $format), $scale, $lineHeight);
        }

        $paragraph->spaceBefore = ($before[0] + $before[1] * $first['size']) * $scale;
        $paragraph->spaceAfter = ($after[0] + $after[1] * $first['size']) * $scale;

        foreach (array_keys($counters) as $key) {
            if ($key > $level || ($key === $level && $bullet?->localName !== 'buAutoNum')) {
                unset($counters[$key]);
            }
        }
        if ($hasText && $bullet !== null && $bullet->localName !== 'buNone') {
            $text = "\u{2022}";
            if ($bullet->localName === 'buAutoNum') {
                $start = max(1, min(32767, (int) ($bullet->getAttribute('startAt') ?: 1)));
                $counters[$level] = ($counters[$level] ?? $start - 1) + 1;
                $type = $bullet->getAttribute('type');
                $text = LayoutEngine::formatMarker(match (true) {
                    str_starts_with($type, 'alphaLc') => 'lower-alpha',
                    str_starts_with($type, 'alphaUc') => 'upper-alpha',
                    str_starts_with($type, 'romanLc') => 'lower-roman',
                    str_starts_with($type, 'romanUc') => 'upper-roman',
                    default => 'decimal',
                }, $counters[$level]);
                $text = match (true) {
                    str_ends_with($type, 'ParenBoth') => '(' . rtrim($text, '.') . ')',
                    str_ends_with($type, 'ParenR') => rtrim($text, '.') . ')',
                    default => $text,
                };
            }
            $paragraph->marker = $this->createRun($text, $first, $scale, $lineHeight);
        }

        return $paragraph;
    }

    /**
     * @param array{size: float, family: string, color: array{float, float, float}, bold: bool, italic: bool, underline: bool, strike: bool, rise: float, caps: bool} $format
     * @return array{size: float, family: string, color: array{float, float, float}, bold: bool, italic: bool, underline: bool, strike: bool, rise: float, caps: bool}
     */
    private function readFormat(DOMElement $properties, array $format): array
    {
        $size = $properties->getAttribute('sz');
        if (is_numeric($size) && (float) $size > 0) {
            // Hundredths of a point, up to the largest size PowerPoint allows
            $format['size'] = max(1.0, min(4000.0, (float) $size / 100));
        }
        foreach (['b' => 'bold', 'i' => 'italic'] as $name => $key) {
            if ($properties->hasAttribute($name)) {
                $format[$key] = in_array($properties->getAttribute($name), ['1', 'true'], true);
            }
        }
        if ($properties->hasAttribute('u')) {
            $format['underline'] = $properties->getAttribute('u') !== 'none';
        }
        if ($properties->hasAttribute('strike')) {
            $format['strike'] = $properties->getAttribute('strike') !== 'noStrike';
        }
        if ($properties->hasAttribute('cap')) {
            $format['caps'] = $properties->getAttribute('cap') === 'all';
        }
        if ($properties->hasAttribute('baseline')) {
            $format['rise'] = max(-1.0, min(1.0, self::percent($properties->getAttribute('baseline'))));
        }

        $font = self::child($properties, 'latin')?->getAttribute('typeface') ?? '';
        if ($font !== '' && $font[0] !== '+') {
            $format['family'] = $font;
        }
        $format['color'] = $this->readFill($properties) ?? $format['color'];

        return $format;
    }

    /**
     * @param array{size: float, family: string, color: array{float, float, float}, bold: bool, italic: bool, underline: bool, strike: bool, rise: float, caps: bool} $format
     */
    private function createRun(string $text, array $format, float $scale, float $lineHeight): TextRun
    {
        $size = $format['size'] * $scale;

        return new TextRun(
            $format['caps'] ? mb_strtoupper(mb_scrub($text, 'UTF-8'), 'UTF-8') : $text,
            $this->fonts->resolve($format['family'], $format['bold'], $format['italic']),
            $format['family'],
            $format['rise'] === 0.0 ? $size : $size * 0.67,
            $format['bold'],
            $format['italic'],
            $format['underline'],
            $format['strike'],
            $format['color'],
            lineHeight: $lineHeight,
            rise: $format['rise'] * $size,
            preserve: true,
        );
    }

    /**
     * @param array{float, float, float, float} $transform
     * @return list<PptxShape>
     */
    private function readTable(DOMElement $table, DOMElement $xfrm, array $transform): array
    {
        $frame = self::createShape($xfrm, $transform);
        $grid = self::child($table, 'tblGrid');
        $widths = [];
        foreach ($grid === null ? [] : self::children($grid, 'gridCol') as $column) {
            $widths[] = max(1.0, min(self::MAX_SIZE, self::emu($column, 'w') * $transform[0]));
            if (count($widths) > self::MAX_TABLE_COLUMNS) {
                throw new ConversionException('A table has more than ' . self::MAX_TABLE_COLUMNS . ' columns');
            }
        }
        $heights = [];
        $rows = iterator_to_array(self::children($table, 'tr'), false);
        foreach ($rows as $row) {
            $heights[] = max(1.0, min(self::MAX_SIZE, self::emu($row, 'h') * $transform[2]));
        }

        // Sums of the sizes before each column and row
        $columnOffsets = $rowOffsets = [0.0];
        foreach ($widths as $index => $width) {
            $columnOffsets[] = $columnOffsets[$index] + $width;
        }
        foreach ($heights as $index => $height) {
            $rowOffsets[] = $rowOffsets[$index] + $height;
        }

        $shapes = [];
        foreach ($rows as $index => $row) {
            $column = 0;
            foreach (self::children($row, 'tc') as $cell) {
                if (!isset($widths[$column])) {
                    break;
                }
                if (!in_array('1', [$cell->getAttribute('hMerge'), $cell->getAttribute('vMerge')], true)) {
                    if (++$this->shapeCount > self::MAX_SHAPES) {
                        throw self::createShapeLimitException();
                    }
                    $columns = max(1, min((int) $cell->getAttribute('gridSpan'), count($widths) - $column));
                    $span = max(1, min((int) $cell->getAttribute('rowSpan'), count($heights) - $index));
                    $shape = new PptxShape(
                        $frame->x + $columnOffsets[$column],
                        $frame->y + $rowOffsets[$index],
                        $columnOffsets[$column + $columns] - $columnOffsets[$column],
                        $rowOffsets[$index + $span] - $rowOffsets[$index],
                    );
                    // The colors of the table style are not evaluated
                    $shape->stroke = [0.6, 0.6, 0.6];
                    $shape->strokeWidth = 0.5;
                    $properties = self::child($cell, 'tcPr');
                    if ($properties !== null) {
                        $shape->fill = $this->readFill($properties);
                        $shape->anchor = $properties->getAttribute('anchor') ?: 't';
                    }
                    $body = self::child($cell, 'txBody');
                    if ($body !== null) {
                        $anchor = $shape->anchor;
                        $this->readText($shape, $body, null, [], null);
                        $shape->anchor = $anchor;
                    }
                    $shapes[] = $shape;
                }
                $column++;
            }
        }

        return $shapes;
    }

    private function readPicture(DOMElement $node, string $part): ?Image
    {
        $blip = self::descendant($node, ['blipFill', 'blip']);
        $id = $blip?->getAttributeNS(OfficePackage::RELATIONSHIPS, 'embed') ?? '';
        $target = $id === '' ? null : $this->package->getTarget($part, $id);

        return $target === null ? null : $this->package->getImage($target);
    }

    private static function hasFill(DOMElement $properties): bool
    {
        foreach (['solidFill', 'gradFill', 'noFill', 'blipFill', 'pattFill', 'grpFill'] as $name) {
            if (self::child($properties, $name) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the color of a solid fill, or the first color of a gradient.
     *
     * @return array{float, float, float}|null
     */
    private function readFill(DOMElement $properties): ?array
    {
        $fill = self::child($properties, 'solidFill')
            ?? self::descendant($properties, ['gradFill', 'gsLst', 'gs'])
            ?? self::descendant($properties, ['pattFill', 'fgClr']);

        return $fill === null ? null : $this->readColor($fill);
    }

    /**
     * @return array{float, float, float}|null
     */
    private function readColor(DOMElement $parent): ?array
    {
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $value = $node->getAttribute('val');
            $color = match ($node->localName) {
                'srgbClr' => CssColor::parseOpaque('#' . $value),
                'sysClr' => CssColor::parseOpaque('#' . $node->getAttribute('lastClr')),
                'prstClr' => CssColor::parseOpaque(str_replace(['dk', 'lt', 'med'], ['dark', 'light', 'medium'], $value)),
                'schemeClr' => $this->getThemeColor($value),
                default => null,
            };
            if ($color === null) {
                continue;
            }

            foreach ($node->childNodes as $change) {
                if (!$change instanceof DOMElement) {
                    continue;
                }
                $amount = max(0.0, min(10.0, self::percent($change->getAttribute('val'))));
                if ($change->localName === 'alpha' && $amount === 0.0) {
                    return null;
                }
                // Close to what Office does, which works on the luminance
                foreach ($color as $index => $part) {
                    $color[$index] = max(0.0, min(1.0, match ($change->localName) {
                        'lumMod', 'shade' => $part * $amount,
                        'lumOff' => $part + $amount,
                        'tint' => 1 - (1 - $part) * $amount,
                        default => $part,
                    }));
                }
            }

            return $color;
        }

        return null;
    }

    /**
     * @return array{float, float, float}|null
     */
    private function getThemeColor(string $name): ?array
    {
        $master = $this->masterPart ?? '';
        if (!isset($this->themes[$master])) {
            $theme = $this->getRoot($this->masterPart === null ? null : $this->package->findTarget($this->masterPart, 'theme'));
            $scheme = $theme === null ? null : self::descendant($theme, ['themeElements', 'clrScheme']);
            $colors = ['dk1' => [0.0, 0.0, 0.0], 'lt1' => [1.0, 1.0, 1.0]];
            foreach ($scheme?->childNodes ?? [] as $node) {
                if ($node instanceof DOMElement) {
                    $colors[(string) $node->localName] = $this->readColor($node) ?? [0.0, 0.0, 0.0];
                }
            }
            $this->themes[$master] = $colors;
        }

        $root = $this->getRoot($this->masterPart);
        $map = $root === null ? null : self::child($root, 'clrMap');
        $mapped = $map?->getAttribute($name) ?: self::COLOR_MAP[$name] ?? $name;

        return $this->themes[$master][$mapped] ?? null;
    }

    private function getRoot(?string $part): ?DOMElement
    {
        if ($part === null) {
            return null;
        }
        if (!array_key_exists($part, $this->roots)) {
            $this->roots[$part] = $this->package->getDocument($part)?->documentElement;
        }

        return $this->roots[$part];
    }

    /**
     * @param array{float, float, float, float} $transform
     */
    private static function createShape(?DOMElement $xfrm, array $transform): PptxShape
    {
        $offset = $xfrm === null ? null : self::child($xfrm, 'off');
        $size = $xfrm === null ? null : self::child($xfrm, 'ext');
        $limit = static fn(float $value): float => max(-self::MAX_SIZE, min(self::MAX_SIZE, $value));

        return new PptxShape(
            $limit(($offset === null ? 0.0 : self::emu($offset, 'x')) * $transform[0] + $transform[1]),
            $limit(($offset === null ? 0.0 : self::emu($offset, 'y')) * $transform[2] + $transform[3]),
            max(0.0, $limit(($size === null ? 0.0 : self::emu($size, 'cx')) * $transform[0])),
            max(0.0, $limit(($size === null ? 0.0 : self::emu($size, 'cy')) * $transform[2])),
        );
    }

    /**
     * Apply the transformation of a group.
     *
     * @param array{float, float, float, float} $transform
     * @return array{float, float, float, float}
     */
    private static function combine(array $transform, ?DOMElement $xfrm): array
    {
        $offset = $xfrm === null ? null : self::child($xfrm, 'off');
        $size = $xfrm === null ? null : self::child($xfrm, 'ext');
        $childOffset = $xfrm === null ? null : self::child($xfrm, 'chOff');
        $childSize = $xfrm === null ? null : self::child($xfrm, 'chExt');
        if ($offset === null || $size === null || $childOffset === null || $childSize === null) {
            return $transform;
        }

        $width = self::emu($childSize, 'cx');
        $height = self::emu($childSize, 'cy');
        $scaleX = $width > 0 ? max(0.001, min(1000.0, self::emu($size, 'cx') / $width)) : 1.0;
        $scaleY = $height > 0 ? max(0.001, min(1000.0, self::emu($size, 'cy') / $height)) : 1.0;

        return [
            $transform[0] * $scaleX,
            $transform[1] + $transform[0] * (self::emu($offset, 'x') - self::emu($childOffset, 'x') * $scaleX),
            $transform[2] * $scaleY,
            $transform[3] + $transform[2] * (self::emu($offset, 'y') - self::emu($childOffset, 'y') * $scaleY),
        ];
    }

    /**
     * @return array{float, float} Points, and a part of the font size
     */
    private static function readSpacing(DOMElement $node): array
    {
        $points = self::child($node, 'spcPts');
        if ($points !== null) {
            return [max(0.0, min(1000.0, (float) $points->getAttribute('val') / 100)), 0.0];
        }
        $percent = self::child($node, 'spcPct');

        return [0.0, $percent === null ? 0.0 : max(0.0, min(5.0, self::percent($percent->getAttribute('val'))))];
    }

    private static function percent(string $value): float
    {
        return str_ends_with($value, '%') ? (float) $value / 100 : (float) $value / 100000;
    }

    private static function emu(DOMElement $node, string $name): float
    {
        return max(-1e6, min(1e6, (float) $node->getAttribute($name) / self::EMU));
    }

    /**
     * @param list<string> $path Local names, "*" for any
     */
    private static function descendant(DOMElement $parent, array $path): ?DOMElement
    {
        $name = array_shift($path);
        if ($name === null) {
            return $parent;
        }
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && ($name === '*' || $node->localName === $name)) {
                $result = self::descendant($node, $path);
                if ($result !== null) {
                    return $result;
                }
            }
        }

        return null;
    }

    private static function child(DOMElement $parent, string $name): ?DOMElement
    {
        return self::descendant($parent, [$name]);
    }

    /**
     * @return \Generator<int, DOMElement>
     */
    private static function children(DOMElement $parent, string $name): \Generator
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                yield $node;
            }
        }
    }
}
