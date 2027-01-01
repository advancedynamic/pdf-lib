<?php

declare(strict_types=1);

namespace PdfLib\Structure;

use PdfLib\Content\Image\Image;
use PdfLib\Content\Image\ImageFactory;
use PdfLib\Content\Table\Table;
use PdfLib\Content\Table\TableCell;
use PdfLib\Content\Text\TextStyle;
use PdfLib\Page\Page;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;

/**
 * An element of the logical structure, such as a heading or a table.
 *
 * The order in which elements are added is the reading order.
 *
 * @example
 * ```php
 * $document = PdfDocument::create()->setTitle('Report')->addPage();
 * $page = $document->getPage(0);
 *
 * $content = $document->enableTagging('en');
 * $content->addHeading($page, 1, 'Report', 50, 780);
 * $content->addParagraph($page, 'Some text', 50, 740, 495);
 * $content->addFigure($page, 'chart.png', 'Sales rose by 4 %', 50, 500, 200);
 * $content->addTable($page, $table);
 * ```
 */
final class StructureElement
{
    /**
     * Standard structure types of PDF 1.7 (ISO 32000-1, 14.8.4).
     */
    private const TYPES = [
        'Document', 'Part', 'Art', 'Sect', 'Div', 'BlockQuote', 'Caption', 'TOC', 'TOCI', 'Index', 'NonStruct',
        'Private', 'P', 'H', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'L', 'LI', 'Lbl', 'LBody', 'Table', 'TR', 'TH',
        'TD', 'THead', 'TBody', 'TFoot', 'Span', 'Quote', 'Note', 'Reference', 'BibEntry', 'Code', 'Link', 'Annot',
        'Ruby', 'RB', 'RT', 'RP', 'Warichu', 'WT', 'WP', 'Figure', 'Formula', 'Form',
    ];

    private ?string $title = null;
    private ?string $language = null;
    private ?string $alternativeText = null;
    private ?string $actualText = null;

    /** @var list<self|MarkedContent> */
    private array $children = [];

    /** @var array<string, array<string, PdfObject>> Attributes by owner */
    private array $attributes = [];

    /**
     * @internal Use addElement() instead
     */
    public function __construct(private readonly string $type)
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Unknown structure type: $type");
        }
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Add an element inside this one.
     *
     * @param string $type Standard structure type, such as "Sect" or "L"
     */
    public function addElement(string $type): self
    {
        $element = new self($type);
        $this->children[] = $element;

        return $element;
    }

    /**
     * Draw content that belongs to this element.
     *
     * Can be called several times, for example for a paragraph that continues on
     * the next page. Calls for other content inside $draw are not possible.
     *
     * @param callable(Page): mixed $draw
     */
    public function addContent(Page $page, callable $draw): self
    {
        $this->children[] = new MarkedContent($page, $page->drawTagged($this->type, $draw));

        return $this;
    }

    /**
     * Add a heading.
     *
     * @param int $level 1 to 6
     * @param float $y Baseline of the first line
     * @param float $maxWidth Width at which the text is wrapped; 0 for a single line
     */
    public function addHeading(
        Page $page,
        int $level,
        string $text,
        float $x,
        float $y,
        float $maxWidth = 0,
        ?TextStyle $style = null,
    ): self {
        if ($level < 1 || $level > 6) {
            throw new \InvalidArgumentException('Heading level must be between 1 and 6');
        }

        return $this->addText("H$level", $page, $text, $x, $y, $maxWidth, $style);
    }

    /**
     * Add a paragraph.
     *
     * @param float $y Baseline of the first line
     */
    public function addParagraph(
        Page $page,
        string $text,
        float $x,
        float $y,
        float $maxWidth,
        ?TextStyle $style = null,
    ): self {
        return $this->addText('P', $page, $text, $x, $y, $maxWidth, $style);
    }

    private function addText(
        string $type,
        Page $page,
        string $text,
        float $x,
        float $y,
        float $maxWidth,
        ?TextStyle $style,
    ): self {
        return $this->addElement($type)->addTextContent(
            $page,
            static fn(Page $page) => $page->addParagraph($text, $x, $y, $maxWidth, $style),
            $text,
        );
    }

    /**
     * @param callable(Page): mixed $draw
     */
    private function addTextContent(Page $page, callable $draw, string $text): self
    {
        $this->children[] = new MarkedContent($page, $page->drawTagged($this->type, $draw, $text));

        return $this;
    }

    /**
     * Add an image that carries information.
     *
     * Draw images that are mere decoration with Page::drawArtifact().
     *
     * @param Image|string $image Image object or path
     * @param string $alternativeText What a reader needs to know without seeing it
     * @param float|null $width Width (null = original or proportional)
     * @param float|null $height Height (null = original or proportional)
     */
    public function addFigure(
        Page $page,
        Image|string $image,
        string $alternativeText,
        float $x,
        float $y,
        ?float $width = null,
        ?float $height = null,
    ): self {
        if (trim($alternativeText) === '') {
            throw new \InvalidArgumentException('A figure needs an alternative text');
        }
        $image = is_string($image) ? ImageFactory::fromFile($image) : $image;
        $ratio = $image->getAspectRatio();
        $boxWidth = $width ?? ($height === null ? (float) $image->getWidth() : $height * $ratio);
        $boxHeight = $height ?? ($width === null ? (float) $image->getHeight() : $width / $ratio);

        return $this->addElement('Figure')
            ->setAlternativeText($alternativeText)
            ->setAttribute('Layout', 'BBox', PdfArray::fromValues([$x, $y, $x + $boxWidth, $y + $boxHeight]))
            ->addContent($page, static fn(Page $page) => $page->drawImage($image, $x, $y, $width, $height));
    }

    /**
     * Render a table with its rows and cells as structure elements.
     *
     * Cells of a header row apply to their column. Other header cells apply to
     * their row. Backgrounds and borders are marked as decoration.
     */
    public function addTable(Page $page, Table $table): self
    {
        $table->calculate();

        $rows = [];
        for ($index = 0; $index < $table->getRowCount(); $index++) {
            $rows[] = $table->getRow($index) ?? [];
        }

        $element = $this->addElement('Table');
        foreach ($rows as $index => $cells) {
            $row = $element->addElement('TR');
            $isHeaderRow = array_filter($cells, static fn(TableCell $cell): bool => !$cell->isHeader()) === [];

            foreach ($cells as $cell) {
                $rowspan = min($cell->getRowspan(), count($rows) - $index);
                $cellElement = $row->addElement($cell->isHeader() ? 'TH' : 'TD');
                if ($cell->isHeader()) {
                    $scope = $isHeaderRow ? 'Column' : 'Row';
                    $cellElement->setAttribute('Table', 'Scope', PdfName::create($scope));
                }
                if ($cell->getColspan() > 1) {
                    $cellElement->setAttribute('Table', 'ColSpan', PdfNumber::int($cell->getColspan()));
                }
                if ($rowspan > 1) {
                    $cellElement->setAttribute('Table', 'RowSpan', PdfNumber::int($rowspan));
                }

                $box = (clone $cell)->setContent('');
                $page->drawArtifact(static fn(Page $page) => $table->renderCell($page, $box));
                if ($cell->getContent() !== '') {
                    $text = (clone $cell)->removeBorders()->setBackgroundColor('transparent');
                    $cellElement->addTextContent(
                        $page,
                        static fn(Page $page) => $table->renderCell($page, $text),
                        $cell->getContent(),
                    );
                }
            }
        }

        return $element;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    /**
     * Set a title for people who look at the structure; it is not read out.
     */
    public function setTitle(?string $title): self
    {
        $this->title = self::checkText($title);
        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    /**
     * Set the language, if it differs from that of the document.
     *
     * @param string|null $language Language tag such as "id" or "en-GB"
     */
    public function setLanguage(?string $language): self
    {
        $this->language = $language === null ? null : StructureTree::checkLanguage($language);
        return $this;
    }

    public function getAlternativeText(): ?string
    {
        return $this->alternativeText;
    }

    /**
     * Describe content that is not text, such as a figure or a formula.
     */
    public function setAlternativeText(?string $text): self
    {
        $this->alternativeText = self::checkText($text);
        return $this;
    }

    public function getActualText(): ?string
    {
        return $this->actualText;
    }

    /**
     * Set the text that the content stands for, for example if it is drawn as a picture.
     */
    public function setActualText(?string $text): self
    {
        $this->actualText = self::checkText($text);
        return $this;
    }

    private static function checkText(?string $text): ?string
    {
        if ($text !== null && !mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('Text is not valid UTF-8');
        }

        return $text;
    }

    /**
     * @internal
     */
    public function setAttribute(string $owner, string $name, PdfObject $value): self
    {
        $this->attributes[$owner][$name] = $value;
        return $this;
    }

    /**
     * @return array<string, array<string, PdfObject>>
     *
     * @internal
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * @return list<self|MarkedContent>
     *
     * @internal
     */
    public function getChildren(): array
    {
        return $this->children;
    }
}
