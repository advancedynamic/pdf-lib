<?php

declare(strict_types=1);

namespace PdfLib\Import\Docx;

use DOMElement;
use PdfLib\Content\Image\Image;
use PdfLib\Html\ConversionException;
use PdfLib\Html\HtmlElement;
use PdfLib\Html\LayoutEngine;
use PdfLib\Import\OfficeLimits;
use PdfLib\Import\OfficePackage;

/**
 * Turns a DOCX file into elements for the layout engine.
 *
 * @internal
 */
final class DocxReader
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
    private const MAX_STYLE_DEPTH = 20;

    private const HIGHLIGHTS = [
        'darkYellow' => '#808000', 'darkBlue' => '#00008b', 'darkCyan' => '#008b8b', 'darkGreen' => '#006400',
        'darkMagenta' => '#8b008b', 'darkRed' => '#8b0000', 'darkGray' => '#a9a9a9', 'lightGray' => '#d3d3d3',
        'green' => '#00ff00',
    ];

    private string $part;
    private int $textBytes = 0;

    /** @var array<string, DOMElement> */
    private array $styles = [];

    private ?string $defaultStyle = null;
    private ?DOMElement $defaults = null;

    /** @var array<string, array{run: array<string, string>, paragraph: array<string, string>, own: array<string, string>}> */
    private array $styleCache = [];

    /** @var array<string, array<int, array{format: string, text: string, start: int, left: float}>> Levels by numbering ID */
    private array $numbering = [];

    /** @var array<string, array<int, int>> */
    private array $counters = [];

    /** @var list<HtmlElement> Text boxes found in the current paragraph */
    private array $textBoxes = [];

    public function __construct(
        private readonly OfficePackage $package,
        private readonly OfficeLimits $limits,
    ) {
        $this->part = $package->findTarget('', 'officeDocument') ?? 'word/document.xml';
    }

    /**
     * @return list<HtmlElement>
     */
    public function read(): array
    {
        $document = $this->package->getDocument($this->part);
        if ($document === null) {
            throw new ConversionException('Invalid DOCX file: missing document.xml');
        }

        $this->readStyles();
        $this->readNumbering();

        $body = $document->getElementsByTagNameNS(self::W, 'body')->item(0);

        return $body === null ? [] : $this->readBlocks($body);
    }

    /**
     * Load a picture by its relationship ID.
     */
    public function loadImage(string $id): ?Image
    {
        $target = $this->package->getTarget($this->part, $id);

        return $target === null ? null : $this->package->getImage($target);
    }

    private function readStyles(): void
    {
        $target = $this->package->findTarget($this->part, 'styles') ?? dirname($this->part) . '/styles.xml';
        $root = $this->package->getDocument($target)?->documentElement;
        if ($root === null) {
            return;
        }

        $this->defaults = self::child($root, 'docDefaults');
        foreach (self::children($root, 'style') as $style) {
            $id = self::attribute($style, 'styleId');
            if ($id === '') {
                continue;
            }
            $this->styles[$id] = $style;
            if (self::attribute($style, 'type') === 'paragraph' && self::isOn(self::attribute($style, 'default'), false)) {
                $this->defaultStyle = $id;
            }
        }
    }

    private function readNumbering(): void
    {
        $target = $this->package->findTarget($this->part, 'numbering');
        $root = $target === null ? null : $this->package->getDocument($target)?->documentElement;
        if ($root === null) {
            return;
        }

        $abstract = [];
        foreach (self::children($root, 'abstractNum') as $node) {
            $levels = [];
            foreach (self::children($node, 'lvl') as $level) {
                $index = (int) self::attribute($level, 'ilvl');
                $indent = self::path($level, 'pPr', 'ind');
                $left = $indent === null ? '' : self::attribute($indent, 'left') . self::attribute($indent, 'start');
                $levels[$index] = [
                    'format' => self::value($level, 'numFmt') ?? 'decimal',
                    'text' => self::value($level, 'lvlText') ?? '',
                    'start' => self::readStart(self::value($level, 'start') ?? '1'),
                    'left' => $left === '' ? 36.0 * ($index + 1) : (float) $left / 20,
                ];
            }
            $abstract[self::attribute($node, 'abstractNumId')] = $levels;
        }

        foreach (self::children($root, 'num') as $node) {
            $levels = $abstract[self::value($node, 'abstractNumId') ?? ''] ?? [];
            foreach (self::children($node, 'lvlOverride') as $override) {
                $index = (int) self::attribute($override, 'ilvl');
                $start = self::value($override, 'startOverride');
                if (isset($levels[$index]) && $start !== null) {
                    $levels[$index]['start'] = self::readStart($start);
                }
            }
            $this->numbering[self::attribute($node, 'numId')] = $levels;
        }
    }

    /**
     * Read paragraphs and tables.
     *
     * @return list<HtmlElement>
     */
    private function readBlocks(DOMElement $parent): array
    {
        $blocks = [];

        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            switch ($node->localName) {
                case 'p':
                    array_push($blocks, ...$this->readParagraph($node));
                    break;

                case 'tbl':
                    $blocks[] = $this->readTable($node);
                    $blocks[] = self::spacer(6);
                    break;

                case 'AlternateContent':
                    $choice = self::choose($node);
                    array_push($blocks, ...($choice === null ? [] : $this->readBlocks($choice)));
                    break;

                case 'sdt':
                    $content = self::child($node, 'sdtContent');
                    array_push($blocks, ...($content === null ? [] : $this->readBlocks($content)));
                    break;

                case 'customXml':
                case 'ins':
                case 'moveTo':
                    array_push($blocks, ...$this->readBlocks($node));
                    break;
            }
        }

        return $blocks;
    }

    /**
     * Read a paragraph. A page break in the text splits it.
     *
     * @return list<HtmlElement>
     */
    private function readParagraph(DOMElement $node): array
    {
        $properties = self::child($node, 'pPr');
        $styleId = ($properties === null ? null : self::value($properties, 'pStyle')) ?? $this->defaultStyle ?? '';
        $style = $this->getStyle($styleId);
        $paragraphStyle = $properties === null ? $style['paragraph'] : self::readParagraphProperties($properties, $style['paragraph']);
        $runStyle = $style['run'];

        // Documents from simple writers use the built-in headings without defining them
        if (preg_match('/^Heading([1-9])$/iD', $styleId, $match) === 1) {
            $runStyle += ['font-size' => max(24 - ((int) $match[1] - 1) * 4, 12) . 'pt', 'font-weight' => 'bold'];
        }
        $paragraphStyle += ['margin-bottom' => '0.5em', 'line-height' => '1.4'];

        $outer = $this->textBoxes;
        $this->textBoxes = [];
        /** @var list<list<HtmlElement>> $parts Inline content between page breaks */
        $parts = [[]];
        $this->readInline($node, $runStyle, $parts);
        $textBoxes = $this->textBoxes;
        $this->textBoxes = $outer;

        $marker = $this->getMarker($paragraphStyle);
        $blocks = [];
        foreach ($parts as $index => $inline) {
            if ($index > 0) {
                $blocks[] = self::pageBreak();
            }
            if ($inline === [] && count($parts) > 1 && $marker === null) {
                continue;
            }

            $block = new HtmlElement($marker !== null && $index === 0 ? 'li' : 'p');
            if ($marker !== null && $index === 0) {
                $block->setAttribute('marker', $marker);
            }
            foreach (array_replace($runStyle, $paragraphStyle) as $property => $value) {
                // The background of the text is set for each run
                if ($property !== 'background-color' && !str_starts_with($property, '-')) {
                    $block->setStyle($property, $value);
                }
            }
            if (isset($paragraphStyle['-background'])) {
                $block->setStyle('background-color', $paragraphStyle['-background']);
            }
            $block->setStyle('white-space', 'pre-wrap');
            // Character formats apply to the runs only
            $block->setStyle('text-decoration', 'none');
            foreach ($inline === [] ? [new HtmlElement('text', "\n")] : $inline as $child) {
                $block->addChild($child);
            }
            $blocks[] = $block;
        }
        array_push($blocks, ...$textBoxes);

        $section = $properties === null ? null : self::child($properties, 'sectPr');
        if ($section !== null && self::value($section, 'type') !== 'continuous') {
            $blocks[] = self::pageBreak();
        }

        return $blocks;
    }

    /**
     * Read runs, in the order of the document.
     *
     * @param array<string, string> $base Character format of the paragraph
     * @param list<list<HtmlElement>> $parts
     */
    private function readInline(DOMElement $parent, array $base, array &$parts): void
    {
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            switch ($node->localName) {
                case 'r':
                    $this->readRun($node, $base, $parts);
                    break;

                case 'hyperlink':
                case 'ins':
                case 'moveTo':
                case 'smartTag':
                case 'customXml':
                case 'fldSimple':
                case 'dir':
                case 'bdo':
                case 'sdtContent':
                    $this->readInline($node, $base, $parts);
                    break;

                case 'sdt':
                    $content = self::child($node, 'sdtContent');
                    if ($content !== null) {
                        $this->readInline($content, $base, $parts);
                    }
                    break;

                case 'AlternateContent':
                    $choice = self::choose($node);
                    if ($choice !== null) {
                        $this->readInline($choice, $base, $parts);
                    }
                    break;

                case 'oMath':
                case 'oMathPara':
                    // Formulas are shown as plain text
                    foreach ($node->getElementsByTagNameNS('http://schemas.openxmlformats.org/officeDocument/2006/math', 't') as $text) {
                        $this->addText($text->textContent, $base, $parts);
                    }
                    break;
            }
        }
    }

    /**
     * @param array<string, string> $base
     * @param list<list<HtmlElement>> $parts
     */
    private function readRun(DOMElement $run, array $base, array &$parts): void
    {
        $properties = self::child($run, 'rPr');
        $style = $base;
        if ($properties !== null) {
            $styleId = self::value($properties, 'rStyle');
            if ($styleId !== null) {
                $style = array_replace($style, $this->getStyle($styleId)['own']);
            }
            $style = self::readRunProperties($properties, $style);
        }
        if (isset($style['-hidden'])) {
            return;
        }

        $this->readRunContent($run, $style, $parts);
    }

    /**
     * @param array<string, string> $style
     * @param list<list<HtmlElement>> $parts
     */
    private function readRunContent(DOMElement $parent, array $style, array &$parts): void
    {
        $text = '';
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            $text .= match ($node->localName) {
                't' => $node->textContent,
                'tab', 'ptab' => "\t",
                'cr' => "\n",
                'noBreakHyphen' => '-',
                'sym' => self::getSymbol($node),
                'br' => self::attribute($node, 'type') === 'page' ? '' : "\n",
                default => '',
            };

            if ($node->localName === 'br' && self::attribute($node, 'type') === 'page') {
                $this->addText($text, $style, $parts);
                $text = '';
                $parts[] = [];
            } elseif (in_array($node->localName, ['drawing', 'pict', 'object'], true)) {
                $this->addText($text, $style, $parts);
                $text = '';
                $this->readDrawing($node, $parts);
            } elseif ($node->localName === 'AlternateContent') {
                $this->addText($text, $style, $parts);
                $text = '';
                $choice = self::choose($node);
                if ($choice !== null) {
                    $this->readRunContent($choice, $style, $parts);
                }
            }
        }
        $this->addText($text, $style, $parts);
    }

    /**
     * @param list<list<HtmlElement>> $parts
     */
    private function readDrawing(DOMElement $drawing, array &$parts): void
    {
        foreach ($drawing->getElementsByTagNameNS(self::W, 'txbxContent') as $content) {
            array_push($this->textBoxes, ...$this->readBlocks($content));

            // Nested text boxes are part of the first one
            return;
        }

        $id = '';
        foreach ($drawing->getElementsByTagNameNS('*', 'blip') as $blip) {
            $id = $blip->getAttributeNS(OfficePackage::RELATIONSHIPS, 'embed');
            break;
        }
        foreach ($id === '' ? $drawing->getElementsByTagNameNS('*', 'imagedata') : [] as $data) {
            $id = $data->getAttributeNS(OfficePackage::RELATIONSHIPS, 'id');
            break;
        }
        if ($id === '') {
            return;
        }

        $image = new HtmlElement('img', $id);
        foreach ($drawing->getElementsByTagNameNS('*', 'extent') as $extent) {
            // 12700 EMU are one point
            $image->setStyle('width', sprintf('%.2Fpt', (float) $extent->getAttribute('cx') / 12700));
            $image->setStyle('height', sprintf('%.2Fpt', (float) $extent->getAttribute('cy') / 12700));
            break;
        }
        foreach ($drawing->getElementsByTagNameNS('*', 'docPr') as $description) {
            $image->setAttribute('alt', $description->getAttribute('descr'));
            break;
        }
        $parts[count($parts) - 1][] = $image;
    }

    /**
     * @param array<string, string> $style
     * @param list<list<HtmlElement>> $parts
     */
    private function addText(string $text, array $style, array &$parts): void
    {
        if ($text === '') {
            return;
        }
        $this->countText($text);

        $span = new HtmlElement('span');
        foreach ($style as $property => $value) {
            if (!str_starts_with($property, '-')) {
                $span->setStyle($property, $value);
            }
        }
        $parts[count($parts) - 1][] = $span->addChild(new HtmlElement('text', $text));
    }

    private function readTable(DOMElement $node): HtmlElement
    {
        $table = (new HtmlElement('table'))->setStyle('width', '100%')->setStyle('border-collapse', 'collapse');
        $tableProperties = self::child($node, 'tblPr');
        $widths = [];
        $grid = self::child($node, 'tblGrid');
        foreach ($grid === null ? [] : self::children($grid, 'gridCol') as $column) {
            $widths[] = (float) self::attribute($column, 'w') / 20;
        }

        // The style of the table decides about borders. It is not evaluated, so
        // they are drawn unless the table turns them off.
        $borders = $tableProperties === null ? null : self::child($tableProperties, 'tblBorders');
        $inside = $borders === null ? null : self::child($borders, 'insideH') ?? self::child($borders, 'top');
        $hasBorders = $inside === null || !in_array(self::attribute($inside, 'val'), ['nil', 'none'], true);

        $rows = [];
        foreach (self::unwrap($node, 'tr') as $row) {
            $cells = [];
            $rowProperties = self::child($row, 'trPr');
            $column = max(0, min(1000, (int) ($rowProperties === null ? 0 : self::value($rowProperties, 'gridBefore') ?? 0)));
            if ($column > 0) {
                $cells[] = ['column' => 0, 'span' => $column, 'merge' => '', 'rows' => 1, 'node' => null, 'properties' => null];
            }
            foreach (self::unwrap($row, 'tc') as $cell) {
                $properties = self::child($cell, 'tcPr');
                $span = max(1, min(1000, (int) ($properties === null ? 1 : self::value($properties, 'gridSpan') ?? 1)));
                $merge = $properties === null ? null : self::child($properties, 'vMerge');
                $cells[] = [
                    'column' => $column,
                    'span' => $span,
                    'merge' => match (true) {
                        $merge === null => '',
                        self::attribute($merge, 'val') === 'restart' => 'start',
                        default => 'continue',
                    },
                    'rows' => 1,
                    'node' => $cell,
                    'properties' => $properties,
                ];
                $column += $span;
            }
            $rows[] = $cells;
        }

        // Extend cells over the merged ones below
        $origins = [];
        foreach ($rows as $index => $cells) {
            foreach ($cells as $key => $cell) {
                if ($cell['merge'] === 'continue' && isset($origins[$cell['column']])) {
                    [$originRow, $originKey] = $origins[$cell['column']];
                    $rows[$originRow][$originKey]['rows']++;
                } else {
                    $origins[$cell['column']] = [$index, $key];
                    $rows[$index][$key]['merge'] = '';
                }
            }
        }

        foreach ($rows as $cells) {
            $row = new HtmlElement('tr');
            foreach ($cells as $cell) {
                if ($cell['merge'] !== '') {
                    continue;
                }
                $element = new HtmlElement('td');
                $element->setAttribute('colspan', (string) $cell['span'])->setAttribute('rowspan', (string) $cell['rows']);
                $element->setStyle('padding', '2pt 5pt');
                if ($hasBorders && $cell['node'] !== null) {
                    $element->setStyle('border', '0.5pt solid #000000');
                }
                $width = array_sum(array_slice($widths, $cell['column'], $cell['span']));
                if ($width > 0 && array_sum($widths) > 0) {
                    $element->setStyle('width', sprintf('%.3F%%', $width / array_sum($widths) * 100));
                }
                $shading = $cell['properties'] === null ? null : self::child($cell['properties'], 'shd');
                $fill = $shading === null ? null : self::color(self::attribute($shading, 'fill'));
                if ($fill !== null) {
                    $element->setStyle('background-color', $fill);
                }
                $align = $cell['properties'] === null ? null : self::value($cell['properties'], 'vAlign');
                $element->setStyle('vertical-align', match ($align) {
                    'center' => 'middle',
                    'bottom' => 'bottom',
                    default => 'top',
                });
                foreach ($cell['node'] === null ? [] : $this->readBlocks($cell['node']) as $block) {
                    $element->addChild($block);
                }
                $row->addChild($element);
            }
            $table->addChild($row);
        }

        return $table;
    }

    /**
     * Get the combined format of a style and the ones it is based on.
     *
     * @return array{run: array<string, string>, paragraph: array<string, string>, own: array<string, string>}
     *     "own" leaves out the defaults of the document
     */
    private function getStyle(string $id): array
    {
        if (isset($this->styleCache[$id])) {
            return $this->styleCache[$id];
        }

        $chain = [];
        for ($current = $id; isset($this->styles[$current]) && !isset($chain[$current]) && count($chain) < self::MAX_STYLE_DEPTH;) {
            $chain[$current] = $this->styles[$current];
            $current = self::value($this->styles[$current], 'basedOn') ?? '';
        }

        $run = $paragraph = [];
        if ($this->defaults !== null) {
            $properties = self::path($this->defaults, 'rPrDefault', 'rPr');
            $run = $properties === null ? [] : self::readRunProperties($properties, []);
            $properties = self::path($this->defaults, 'pPrDefault', 'pPr');
            $paragraph = $properties === null ? [] : self::readParagraphProperties($properties, []);
        }

        $own = [];
        foreach (array_reverse($chain) as $style) {
            $properties = self::child($style, 'rPr');
            if ($properties !== null) {
                $own = self::readRunProperties($properties, $own);
            }
            $properties = self::child($style, 'pPr');
            if ($properties !== null) {
                $paragraph = self::readParagraphProperties($properties, $paragraph);
            }
        }

        return $this->styleCache[$id] = ['run' => array_replace($run, $own), 'paragraph' => $paragraph, 'own' => $own];
    }

    /**
     * @param array<string, string> $style
     * @return array<string, string>
     */
    private static function readRunProperties(DOMElement $properties, array $style): array
    {
        $decorations = [];
        foreach (['underline', 'line-through'] as $decoration) {
            $decorations[$decoration] = str_contains($style['text-decoration'] ?? '', $decoration);
        }

        foreach ($properties->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $value = self::attribute($node, 'val');
            switch ($node->localName) {
                case 'rFonts':
                    $font = self::attribute($node, 'ascii');
                    if ($font !== '') {
                        $style['font-family'] = $font;
                    }
                    break;

                case 'sz':
                    // Half points, up to the largest size Word allows
                    if (is_numeric($value) && (float) $value > 0) {
                        $style['font-size'] = min(1638.0, (float) $value / 2) . 'pt';
                    }
                    break;

                case 'b':
                    $style['font-weight'] = self::isOn($value) ? 'bold' : 'normal';
                    break;

                case 'i':
                    $style['font-style'] = self::isOn($value) ? 'italic' : 'normal';
                    break;

                case 'u':
                    $decorations['underline'] = $value !== 'none';
                    break;

                case 'strike':
                case 'dstrike':
                    $decorations['line-through'] = self::isOn($value);
                    break;

                case 'caps':
                    $style['text-transform'] = self::isOn($value) ? 'uppercase' : 'none';
                    break;

                case 'vertAlign':
                    $style['vertical-align'] = match ($value) {
                        'superscript' => 'super',
                        'subscript' => 'sub',
                        default => 'baseline',
                    };
                    break;

                case 'position':
                    if (is_numeric($value)) {
                        $style['vertical-align'] = (float) $value / 2 . 'pt';
                    }
                    break;

                case 'color':
                    $style['color'] = self::color($value) ?? '#000000';
                    break;

                case 'highlight':
                    $style['background-color'] = $value === 'none' ? 'transparent' : self::HIGHLIGHTS[$value] ?? $value;
                    break;

                case 'shd':
                    $style['background-color'] = self::color(self::attribute($node, 'fill')) ?? 'transparent';
                    break;

                case 'vanish':
                    unset($style['-hidden']);
                    if (self::isOn($value)) {
                        $style['-hidden'] = '1';
                    }
                    break;
            }
        }
        $style['text-decoration'] = trim(implode(' ', array_keys(array_filter($decorations)))) ?: 'none';

        return $style;
    }

    /**
     * @param array<string, string> $style
     * @return array<string, string>
     */
    private static function readParagraphProperties(DOMElement $properties, array $style): array
    {
        foreach ($properties->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            switch ($node->localName) {
                case 'jc':
                    $style['text-align'] = match (self::attribute($node, 'val')) {
                        'center' => 'center',
                        'right', 'end' => 'right',
                        default => 'left',
                    };
                    break;

                case 'ind':
                    foreach (['margin-left' => ['left', 'start'], 'margin-right' => ['right', 'end'], 'text-indent' => ['firstLine']] as $property => $names) {
                        foreach ($names as $name) {
                            if (is_numeric(self::attribute($node, $name))) {
                                $style[$property] = (float) self::attribute($node, $name) / 20 . 'pt';
                                $style['-indent'] = '1';
                            }
                        }
                    }
                    break;

                case 'spacing':
                    foreach (['margin-top' => 'before', 'margin-bottom' => 'after'] as $property => $name) {
                        if (is_numeric(self::attribute($node, $name))) {
                            $style[$property] = (float) self::attribute($node, $name) / 20 . 'pt';
                        }
                    }
                    $line = self::attribute($node, 'line');
                    if (is_numeric($line) && (float) $line > 0) {
                        $style['line-height'] = in_array(self::attribute($node, 'lineRule'), ['', 'auto'], true)
                            ? sprintf('%.3F', (float) $line / 240 * 1.2)
                            : (float) $line / 20 . 'pt';
                    }
                    break;

                case 'pageBreakBefore':
                    $style['break-before'] = self::isOn(self::attribute($node, 'val')) ? 'page' : 'auto';
                    break;

                case 'shd':
                    $style['-background'] = self::color(self::attribute($node, 'fill')) ?? 'transparent';
                    break;

                case 'numPr':
                    $style['-list'] = self::value($node, 'numId') ?? $style['-list'] ?? '0';
                    $style['-level'] = self::value($node, 'ilvl') ?? $style['-level'] ?? '0';
                    break;
            }
        }

        return $style;
    }

    /**
     * Read the first number of a list, which is a 32-bit number. Larger ones could not be counted up.
     */
    private static function readStart(string $value): int
    {
        return max(-2147483648, min(2147483647, (int) $value));
    }

    private function countText(string $text): void
    {
        $this->textBytes += strlen($text);
        if ($this->textBytes > $this->limits->maxTextBytes) {
            throw new ConversionException('The document has too much text, see OfficeLimits');
        }
    }

    /**
     * Get the number or bullet of a paragraph and set its indent.
     *
     * @param array<string, string> $style
     */
    private function getMarker(array &$style): ?string
    {
        $list = $style['-list'] ?? '0';
        $level = (int) ($style['-level'] ?? 0);
        $levels = $this->numbering[$list] ?? [];
        if ($list === '0' || !isset($levels[$level])) {
            return null;
        }

        if (!isset($style['-indent'])) {
            $style['margin-left'] = $levels[$level]['left'] . 'pt';
        }
        unset($style['text-indent']);

        $counters = $this->counters[$list] ?? [];
        $counters[$level] = ($counters[$level] ?? $levels[$level]['start'] - 1) + 1;
        foreach (array_keys($counters) as $key) {
            if ($key > $level) {
                unset($counters[$key]);
            }
        }
        $this->counters[$list] = $counters;

        if ($levels[$level]['format'] === 'bullet') {
            return "\u{2022}";
        }

        // A long pattern is repeated in each paragraph, so it counts like text.
        $this->countText($levels[$level]['text']);
        $marker = (string) preg_replace_callback('/%([1-9])/', static function (array $match) use ($levels, $counters): string {
            $index = (int) $match[1] - 1;
            $number = $counters[$index] ?? $levels[$index]['start'] ?? 1;
            $type = match ($levels[$index]['format'] ?? '') {
                'lowerLetter' => 'lower-alpha',
                'upperLetter' => 'upper-alpha',
                'lowerRoman' => 'lower-roman',
                'upperRoman' => 'upper-roman',
                'none' => 'none',
                default => 'decimal',
            };

            return rtrim(LayoutEngine::formatMarker($type, $number), '.');
        }, $levels[$level]['text']);
        $this->countText($marker);

        return $marker;
    }

    private static function getSymbol(DOMElement $node): string
    {
        $code = (int) hexdec(preg_replace('/[^0-9a-f]/i', '', substr(self::attribute($node, 'char'), 0, 6)) ?? '');

        // Symbol fonts use the private area. Their glyphs are not known here.
        return $code >= 0xF000 && $code <= 0xF0FF ? "\u{2022}" : (string) mb_chr($code, 'UTF-8');
    }

    private static function pageBreak(): HtmlElement
    {
        return (new HtmlElement('div'))->setStyle('break-before', 'page');
    }

    private static function spacer(float $height): HtmlElement
    {
        return (new HtmlElement('div'))->setStyle('margin-top', $height . 'pt');
    }

    private static function color(string $value): ?string
    {
        return preg_match('/^[0-9a-f]{6}$/iD', $value) === 1 ? '#' . $value : null;
    }

    private static function isOn(string $value, bool $default = true): bool
    {
        return match ($value) {
            '' => $default,
            '0', 'false', 'off', 'none' => false,
            default => true,
        };
    }

    /**
     * Get the content to use where a file offers alternatives.
     */
    private static function choose(DOMElement $node): ?DOMElement
    {
        foreach (['Choice', 'Fallback'] as $name) {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === $name && $child->namespaceURI === self::MC) {
                    return $child;
                }
            }
        }

        return null;
    }

    /**
     * Get rows or cells, also if they are in a content control or an inserted change.
     *
     * @return list<DOMElement>
     */
    private static function unwrap(DOMElement $parent, string $name): array
    {
        $result = [];
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->localName === $name) {
                $result[] = $node;
            } elseif (in_array($node->localName, ['sdt', 'sdtContent', 'customXml', 'ins'], true)) {
                array_push($result, ...self::unwrap($node, $name));
            }
        }

        return $result;
    }

    private static function child(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                return $node;
            }
        }

        return null;
    }

    private static function path(DOMElement $parent, string $first, string $second): ?DOMElement
    {
        $node = self::child($parent, $first);

        return $node === null ? null : self::child($node, $second);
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

    private static function attribute(DOMElement $node, string $name): string
    {
        return $node->getAttributeNS(self::W, $name);
    }

    /**
     * Get the val attribute of a child element.
     */
    private static function value(DOMElement $parent, string $name): ?string
    {
        $node = self::child($parent, $name);

        return $node === null ? null : self::attribute($node, 'val');
    }
}
