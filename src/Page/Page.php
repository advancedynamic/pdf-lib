<?php

declare(strict_types=1);

namespace PdfLib\Page;

use PdfLib\Color\Color;
use PdfLib\Color\RgbColor;
use PdfLib\Content\ContentStream;
use PdfLib\Content\Graphics\Canvas;
use PdfLib\Content\Graphics\Path;
use PdfLib\Content\Graphics\Shape;
use PdfLib\Content\Image\Image;
use PdfLib\Content\Text\Paragraph;
use PdfLib\Content\Text\TextBlock;
use PdfLib\Content\Text\TextStyle;
use PdfLib\Font\Font;
use PdfLib\Font\Type1Font;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;

/**
 * Represents a single PDF page.
 */
final class Page
{
    private PageBox $mediaBox;
    private ?PageBox $cropBox = null;
    private ?PageBox $bleedBox = null;
    private ?PageBox $trimBox = null;
    private ?PageBox $artBox = null;

    private int $rotation = 0;

    private ?PdfDictionary $resources = null;

    /** @var array<int, PdfStream> */
    private array $contentStreams = [];

    private ?PdfReference $parentRef = null;

    // Content rendering
    private ?PageLayer $foreground = null;
    private ?PageLayer $background = null;
    private bool $isDrawingBackground = false;

    /** Number of parts that belong to the structure of the document. */
    private int $markedContentCount = 0;
    private bool $isInMarkedContent = false;

    /** Text of the structure element that is being drawn, and how much of it has been drawn. */
    private ?string $taggedText = null;
    private int $taggedTextOffset = 0;

    // Origin of a page that was read from a file
    private ?PdfParser $sourceParser = null;
    private int $sourceIndex = 0;
    private ?PdfDictionary $sourceDictionary = null;

    /** The page as it was read, to find out what has been changed since. */
    private ?self $original = null;

    /** @var list<array{array{float, float, float, float}, string}> Rectangle and address of links */
    private array $links = [];

    private ?Font $currentFont = null;
    private float $currentFontSize = 12;
    private ?Color $currentFillColor = null;
    private ?Color $currentStrokeColor = null;
    private float $currentLineWidth = 1.0;

    public function __construct(?PageSize $size = null)
    {
        $size = $size ?? PageSize::a4();
        $this->mediaBox = PageBox::fromPageSize($size);
    }

    /**
     * Create a page from a PageSize.
     */
    public static function create(PageSize $size): self
    {
        return new self($size);
    }

    /**
     * Create a page from a PdfDictionary (parsed from existing PDF).
     */
    public static function fromDictionary(PdfDictionary $dict): self
    {
        $page = new self();

        // A malformed box is the same as a missing one.
        $mediaBoxObj = $dict->get(PageBox::MEDIA_BOX);
        $page->mediaBox = ($mediaBoxObj instanceof PdfArray ? PageBox::tryFromPdfArray($mediaBoxObj) : null)
            ?? PageBox::fromPageSize(PageSize::letter());

        foreach ([PageBox::CROP_BOX, PageBox::BLEED_BOX, PageBox::TRIM_BOX, PageBox::ART_BOX] as $name) {
            $boxObj = $dict->get($name);
            $page->setBox($name, $boxObj instanceof PdfArray ? PageBox::tryFromPdfArray($boxObj) : null);
        }

        // Get rotation
        $rotateObj = $dict->get('Rotate');
        if ($rotateObj instanceof PdfNumber) {
            $rotation = $rotateObj->toInt() % 360;
            $page->rotation = $rotation % 90 === 0 ? ($rotation + 360) % 360 : 0;
        }

        // Get resources
        $resourcesObj = $dict->get('Resources');
        if ($resourcesObj instanceof PdfDictionary) {
            $page->resources = $resourcesObj;
        }

        return $page;
    }

    /**
     * Create the pages of a parsed document.
     *
     * The pages remember where they come from, so that PdfDocument can write
     * them with their content, resources and annotations.
     *
     * @return list<self>
     *
     * @internal
     */
    public static function fromParser(PdfParser $parser): array
    {
        $pages = [];

        foreach (PageTree::read($parser) as $index => $dictionary) {
            $page = self::fromDictionary($dictionary);
            $page->sourceParser = $parser;
            $page->sourceIndex = $index;
            $page->sourceDictionary = $dictionary;
            $page->original = clone $page;
            $pages[] = $page;
        }

        return $pages;
    }

    /**
     * Get the document that the page was read from.
     *
     * @internal
     */
    public function getSourceParser(): ?PdfParser
    {
        return $this->sourceParser;
    }

    /**
     * Get the zero-based index of the page in the document it was read from.
     *
     * @internal
     */
    public function getSourceIndex(): int
    {
        return $this->sourceIndex;
    }

    /**
     * Get the page dictionary as it was read, with inherited attributes.
     *
     * @internal
     */
    public function getSourceDictionary(): ?PdfDictionary
    {
        return $this->sourceDictionary;
    }

    /**
     * Get the page entries that differ from the file the page was read from.
     *
     * Null stands for an entry that has to be removed. Resources and content
     * are not included.
     *
     * @return array<string, PdfObject|null>
     *
     * @internal
     */
    public function getChangedEntries(): array
    {
        $changes = [];

        foreach ([
            PageBox::MEDIA_BOX, PageBox::CROP_BOX, PageBox::BLEED_BOX, PageBox::TRIM_BOX, PageBox::ART_BOX,
        ] as $name) {
            $box = $this->getBox($name);
            $source = $this->sourceDictionary?->get($name);
            $isMalformed = $source !== null
                && !($source instanceof PdfArray && PageBox::tryFromPdfArray($source) !== null);
            if ($isMalformed || $box?->toArray() !== $this->original?->getBox($name)?->toArray()) {
                $changes[$name] = $box?->toPdfArray();
            }
        }

        if ($this->rotation !== $this->original?->rotation) {
            $changes['Rotate'] = PdfNumber::int($this->rotation);
        }

        return $changes;
    }

    /**
     * Check if the resources of a page read from a file were replaced.
     *
     * @internal
     */
    public function hasReplacedResources(): bool
    {
        return $this->original !== null && $this->resources !== $this->original->resources;
    }

    /**
     * Check if anything was changed on a page read from a file.
     *
     * @internal
     */
    public function isModified(): bool
    {
        return $this->original === null || $this->getChangedEntries() !== [] || $this->hasReplacedResources()
            || $this->contentStreams !== [] || $this->foreground !== null || $this->background !== null
            || $this->links !== [];
    }

    /**
     * Get a box that is set on this page itself.
     *
     * @param string $name One of the PageBox constants
     * @return PageBox|null Null if the page does not define this box
     */
    public function getBox(string $name): ?PageBox
    {
        return match ($name) {
            PageBox::MEDIA_BOX => $this->mediaBox,
            PageBox::CROP_BOX => $this->cropBox,
            PageBox::BLEED_BOX => $this->bleedBox,
            PageBox::TRIM_BOX => $this->trimBox,
            PageBox::ART_BOX => $this->artBox,
            default => throw new \InvalidArgumentException("Unknown page box: $name"),
        };
    }

    /**
     * Set a box by its name.
     *
     * @param string $name One of the PageBox constants
     * @param PageBox|null $box Null removes the box, which MediaBox does not allow
     */
    public function setBox(string $name, ?PageBox $box): self
    {
        if ($name === PageBox::MEDIA_BOX) {
            return $this->setMediaBox($box ?? throw new \InvalidArgumentException('A page needs a MediaBox'));
        }

        return match ($name) {
            PageBox::CROP_BOX => $this->setCropBox($box),
            PageBox::BLEED_BOX => $this->setBleedBox($box),
            PageBox::TRIM_BOX => $this->setTrimBox($box),
            PageBox::ART_BOX => $this->setArtBox($box),
            default => throw new \InvalidArgumentException("Unknown page box: $name"),
        };
    }

    /**
     * Get MediaBox.
     */
    public function getMediaBox(): PageBox
    {
        return $this->mediaBox;
    }

    /**
     * Set MediaBox.
     */
    public function setMediaBox(PageBox $box): self
    {
        $this->mediaBox = $box;
        return $this;
    }

    /**
     * Get CropBox (defaults to MediaBox).
     */
    public function getCropBox(): PageBox
    {
        return $this->cropBox ?? $this->mediaBox;
    }

    /**
     * Set CropBox.
     */
    public function setCropBox(?PageBox $box): self
    {
        $this->cropBox = $box;
        return $this;
    }

    /**
     * Get BleedBox (defaults to CropBox).
     */
    public function getBleedBox(): PageBox
    {
        return $this->bleedBox ?? $this->getCropBox();
    }

    /**
     * Set BleedBox.
     */
    public function setBleedBox(?PageBox $box): self
    {
        $this->bleedBox = $box;
        return $this;
    }

    /**
     * Get TrimBox (defaults to CropBox).
     */
    public function getTrimBox(): PageBox
    {
        return $this->trimBox ?? $this->getCropBox();
    }

    /**
     * Set TrimBox.
     */
    public function setTrimBox(?PageBox $box): self
    {
        $this->trimBox = $box;
        return $this;
    }

    /**
     * Get ArtBox (defaults to CropBox).
     */
    public function getArtBox(): PageBox
    {
        return $this->artBox ?? $this->getCropBox();
    }

    /**
     * Set ArtBox.
     */
    public function setArtBox(?PageBox $box): self
    {
        $this->artBox = $box;
        return $this;
    }

    /**
     * Get page width from MediaBox.
     */
    public function getWidth(): float
    {
        return $this->mediaBox->getWidth();
    }

    /**
     * Get page height from MediaBox.
     */
    public function getHeight(): float
    {
        return $this->mediaBox->getHeight();
    }

    /**
     * Get rotation (0, 90, 180, or 270).
     */
    public function getRotation(): int
    {
        return $this->rotation;
    }

    /**
     * Set rotation (must be multiple of 90).
     */
    public function setRotation(int $degrees): self
    {
        $degrees = $degrees % 360;
        if ($degrees < 0) {
            $degrees += 360;
        }
        if ($degrees % 90 !== 0) {
            throw new \InvalidArgumentException('Rotation must be a multiple of 90 degrees');
        }
        $this->rotation = $degrees;
        return $this;
    }

    /**
     * Rotate page by 90 degrees clockwise.
     */
    public function rotateClockwise(): self
    {
        return $this->setRotation($this->rotation + 90);
    }

    /**
     * Rotate page by 90 degrees counter-clockwise.
     */
    public function rotateCounterClockwise(): self
    {
        return $this->setRotation($this->rotation - 90);
    }

    /**
     * Get resources dictionary.
     *
     * For a page read from a file this is the dictionary of that file. Fonts and
     * images of content added to the page are not part of it.
     */
    public function getResources(): ?PdfDictionary
    {
        return $this->resources;
    }

    /**
     * Set resources dictionary.
     */
    public function setResources(PdfDictionary $resources): self
    {
        $this->resources = $resources;
        return $this;
    }

    /**
     * Add a content stream.
     *
     * It is written after the content that the page already has in the file it
     * was read from, and before content drawn with the methods of this class.
     */
    public function addContentStream(PdfStream $stream): self
    {
        $this->contentStreams[] = $stream;
        return $this;
    }

    /**
     * Get the content streams added with addContentStream().
     *
     * @return array<int, PdfStream>
     */
    public function getContentStreams(): array
    {
        return $this->contentStreams;
    }

    /**
     * Set parent reference.
     */
    public function setParentRef(PdfReference $ref): self
    {
        $this->parentRef = $ref;
        return $this;
    }

    /**
     * Get parent reference.
     */
    public function getParentRef(): ?PdfReference
    {
        return $this->parentRef;
    }

    /**
     * Convert to PDF dictionary.
     *
     * @param array<int, PdfReference> $contentRefs References to content streams
     */
    public function toDictionary(array $contentRefs = []): PdfDictionary
    {
        $dict = new PdfDictionary();
        $dict->set('Type', PdfName::create('Page'));
        $dict->set('MediaBox', $this->mediaBox->toPdfArray());

        if ($this->cropBox !== null) {
            $dict->set('CropBox', $this->cropBox->toPdfArray());
        }

        if ($this->bleedBox !== null) {
            $dict->set('BleedBox', $this->bleedBox->toPdfArray());
        }

        if ($this->trimBox !== null) {
            $dict->set('TrimBox', $this->trimBox->toPdfArray());
        }

        if ($this->artBox !== null) {
            $dict->set('ArtBox', $this->artBox->toPdfArray());
        }

        if ($this->rotation !== 0) {
            $dict->set('Rotate', PdfNumber::int($this->rotation));
        }

        // Required, even if nothing is used.
        $dict->set('Resources', $this->resources ?? new PdfDictionary());

        if ($this->parentRef !== null) {
            $dict->set('Parent', $this->parentRef);
        }

        if (!empty($contentRefs)) {
            if (count($contentRefs) === 1) {
                $dict->set('Contents', reset($contentRefs));
            } else {
                $dict->set('Contents', new PdfArray(array_values($contentRefs)));
            }
        }

        return $dict;
    }

    /**
     * Check if page is portrait orientation.
     */
    public function isPortrait(): bool
    {
        $effectiveRotation = $this->rotation % 180;
        if ($effectiveRotation === 0) {
            return $this->getHeight() >= $this->getWidth();
        }
        return $this->getWidth() >= $this->getHeight();
    }

    /**
     * Check if page is landscape orientation.
     */
    public function isLandscape(): bool
    {
        return !$this->isPortrait();
    }

    /**
     * Get effective width (considering rotation).
     */
    public function getEffectiveWidth(): float
    {
        if ($this->rotation === 90 || $this->rotation === 270) {
            return $this->getHeight();
        }
        return $this->getWidth();
    }

    /**
     * Get effective height (considering rotation).
     */
    public function getEffectiveHeight(): float
    {
        if ($this->rotation === 90 || $this->rotation === 270) {
            return $this->getWidth();
        }
        return $this->getHeight();
    }

    // ===== Content Rendering Methods =====

    /**
     * Get the content stream, creating one if needed.
     */
    public function getContentStream(): ContentStream
    {
        return $this->getLayer()->getStream();
    }

    /**
     * Draw behind the content that the page already has.
     *
     * Everything that $draw does with the page goes behind the page content,
     * for example a letterhead or a watermark. It can only be seen where the
     * page content is transparent.
     *
     * @param callable(self): mixed $draw
     */
    public function drawBehind(callable $draw): self
    {
        if ($this->isInMarkedContent) {
            throw new \LogicException('drawBehind() cannot be used while tagged content or an artifact is drawn');
        }

        $previous = $this->isDrawingBackground;
        $this->isDrawingBackground = true;

        try {
            $draw($this);
        } finally {
            $this->isDrawingBackground = $previous;
        }

        return $this;
    }

    /**
     * Draw content that is not part of the document itself, such as a page
     * number, a rule or a background, so that screen readers skip it.
     *
     * @param callable(self): mixed $draw
     */
    public function drawArtifact(callable $draw): self
    {
        $this->drawMarked('/Artifact BMC', $draw);

        return $this;
    }

    /**
     * Draw content that belongs to a structure element.
     *
     * @param string $tag Structure type, which must be a plain name
     * @param callable(self): mixed $draw
     * @param string|null $text The text that $draw shows. Spaces at which it is
     *                          wrapped are then kept for readers of the structure.
     * @return int Marked-content identifier on this page
     *
     * @internal Use PdfLib\Structure\StructureElement
     */
    public function drawTagged(string $tag, callable $draw, ?string $text = null): int
    {
        if ($this->isInMarkedContent) {
            throw self::createNestingException();
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $tag) !== 1) {
            throw new \InvalidArgumentException('Structure type must be a plain name');
        }
        $id = $this->markedContentCount++;
        $this->taggedText = $text;
        $this->taggedTextOffset = 0;
        try {
            $this->drawMarked("/$tag <</MCID $id>> BDC", $draw);
        } finally {
            $this->taggedText = null;
        }

        return $id;
    }

    /**
     * Add the space at which a line of tagged text was wrapped.
     *
     * Without it, the last word would run into the first one of the next line for
     * everybody who reads the text instead of looking at it.
     */
    private function addWrappedSpace(string $line, float $x, float $y, TextStyle $style): void
    {
        if ($this->taggedText === null) {
            return;
        }

        $whitespace = " \t\r\n\f\x0B";
        $length = strlen($this->taggedText);
        $position = $this->taggedTextOffset;
        $missing = strlen(str_replace(str_split($whitespace), '', $line));
        while ($missing > 0 && $position < $length) {
            $position += strspn($this->taggedText, $whitespace, $position);
            $word = min($missing, strcspn($this->taggedText, $whitespace, $position));
            $position += $word;
            $missing -= $word;
        }

        $space = strspn($this->taggedText, $whitespace, $position);
        $this->taggedTextOffset = $position + $space;
        if ($space > 0 && $position + $space < $length && $style->getFont()->hasCharacter(' ')) {
            TextBlock::create(' ', $style->withUnderline(false)->withStrikethrough(false))
                ->setPosition($x + $style->getTextWidth($line), $y)
                ->render($this->getContentStream());
        }
    }

    /**
     * @param callable(self): mixed $draw
     */
    private function drawMarked(string $operator, callable $draw): void
    {
        if ($this->isInMarkedContent) {
            throw self::createNestingException();
        }

        $stream = $this->getContentStream();
        $stream->raw($operator);
        $this->isInMarkedContent = true;
        try {
            $draw($this);
        } finally {
            $this->isInMarkedContent = false;
            $stream->raw('EMC');
        }
    }

    private static function createNestingException(): \LogicException
    {
        return new \LogicException('Tagged content and artifacts cannot be drawn inside each other');
    }

    /**
     * Get the content drawn over the page, if any.
     *
     * @internal
     */
    public function getForegroundLayer(): ?PageLayer
    {
        return $this->foreground;
    }

    /**
     * Get the content drawn behind the page, if any.
     *
     * @internal
     */
    public function getBackgroundLayer(): ?PageLayer
    {
        return $this->background;
    }

    private function getLayer(): PageLayer
    {
        return $this->isDrawingBackground
            ? $this->background ??= new PageLayer()
            : $this->foreground ??= new PageLayer();
    }

    /**
     * Set the current font for text operations.
     */
    public function setFont(Font $font, float $size): self
    {
        $this->currentFont = $font;
        $this->currentFontSize = $size;
        return $this;
    }

    /**
     * Set the fill color.
     */
    public function setFillColor(Color $color): self
    {
        $this->currentFillColor = $color;
        return $this;
    }

    /**
     * Set the stroke color.
     */
    public function setStrokeColor(Color $color): self
    {
        $this->currentStrokeColor = $color;
        return $this;
    }

    /**
     * Set the line width for strokes.
     */
    public function setLineWidth(float $width): self
    {
        $this->currentLineWidth = $width;
        return $this;
    }

    /**
     * Add text at a position.
     *
     * @param string $text The text to display
     * @param float $x X coordinate (from left)
     * @param float $y Y coordinate (from bottom in PDF coordinates)
     * @param TextStyle|array<string, mixed>|null $style TextStyle object or options array with
     *                                                   font, fontSize, color, rotation (degrees
     *                                                   counter-clockwise) and opacity (0 to 1)
     */
    public function addText(string $text, float $x, float $y, TextStyle|array|null $style = null): self
    {
        $rotation = 0.0;
        $opacity = 1.0;
        if (is_array($style)) {
            $rotation = self::numberOption($style, 'rotation', 0.0);
            $opacity = self::numberOption($style, 'opacity', 1.0);
            if ($opacity < 0 || $opacity > 1) {
                throw new \InvalidArgumentException('Opacity must be between 0 and 1');
            }
            $style = $this->createTextStyleFromArray($style);
        }
        $style = $style ?? $this->createTextStyle();
        $textBlock = new TextBlock($text, $style);
        $textBlock->setPosition($x, $y);
        $textBlock->setAngle($rotation);

        $stream = $this->getContentStream();
        if ($opacity < 1) {
            $stream->saveState();
            $stream->raw('/' . $this->getLayer()->registerOpacity($opacity) . ' gs');
            $textBlock->render($stream);
            $stream->restoreState();
        } else {
            $textBlock->render($stream);
        }
        $this->addWrappedSpace($text, $x, $y, $style);

        return $this;
    }

    /**
     * Make everything transparent that is drawn until the graphics state is restored.
     *
     * @internal
     */
    public function applyOpacity(float $opacity): void
    {
        $this->getContentStream()->raw('/' . $this->getLayer()->registerOpacity(max(0.0, min(1.0, $opacity))) . ' gs');
    }

    /**
     * Add a paragraph with word wrapping.
     */
    public function addParagraph(
        string $text,
        float $x,
        float $y,
        float $maxWidth,
        ?TextStyle $style = null,
    ): self {
        $style = $style ?? $this->createTextStyle();
        $paragraph = new Paragraph($text, $style);
        $paragraph->setPosition($x, $y);
        $paragraph->setMaxWidth($maxWidth);
        if ($this->taggedText === null) {
            $paragraph->render($this->getContentStream());
            return $this;
        }

        foreach ($paragraph->getLines() as $line) {
            if ($line !== '') {
                $this->addText($line, $x, $y, $style);
            }
            $y -= $style->getLeading();
        }

        return $this;
    }

    /**
     * Draw a line.
     */
    public function drawLine(float $x1, float $y1, float $x2, float $y2): self
    {
        $stream = $this->getContentStream();
        $stream->saveState();

        if ($this->currentStrokeColor !== null) {
            $stream->setStrokeColor($this->currentStrokeColor);
        }
        $stream->setLineWidth($this->currentLineWidth);
        $stream->line($x1, $y1, $x2, $y2);

        $stream->restoreState();
        return $this;
    }

    /**
     * Add a line with options (convenience method).
     *
     * @param array<string, mixed> $options Options like lineWidth, color
     */
    public function addLine(float $x1, float $y1, float $x2, float $y2, array $options = []): self
    {
        $stream = $this->getContentStream();
        $stream->saveState();

        // Set line width
        $lineWidth = $options['lineWidth'] ?? $options['width'] ?? $this->currentLineWidth;
        $stream->setLineWidth($lineWidth);

        // Set color
        if (isset($options['color'])) {
            $color = $this->parseColorOption($options['color']);
            $stream->setStrokeColor($color);
        } elseif ($this->currentStrokeColor !== null) {
            $stream->setStrokeColor($this->currentStrokeColor);
        }

        $stream->line($x1, $y1, $x2, $y2);
        $stream->restoreState();
        return $this;
    }

    /**
     * Add a rectangle with options (convenience method).
     *
     * @param array<string, mixed> $options Options like fill, fillColor, stroke, strokeColor
     */
    public function addRectangle(float $x, float $y, float $width, float $height, array $options = []): self
    {
        $stream = $this->getContentStream();
        $stream->saveState();

        $fill = $options['fill'] ?? false;
        $stroke = $options['stroke'] ?? !$fill;

        // Set fill color
        if ($fill && isset($options['fillColor'])) {
            $fillColor = $this->parseColorOption($options['fillColor']);
            $stream->setFillColor($fillColor);
        }

        // Set stroke color and width
        if ($stroke) {
            $lineWidth = $options['lineWidth'] ?? $options['borderWidth'] ?? $this->currentLineWidth;
            $stream->setLineWidth($lineWidth);

            if (isset($options['strokeColor'])) {
                $strokeColor = $this->parseColorOption($options['strokeColor']);
                $stream->setStrokeColor($strokeColor);
            } elseif ($this->currentStrokeColor !== null) {
                $stream->setStrokeColor($this->currentStrokeColor);
            }
        }

        // Draw rectangle
        $stream->rectangle($x, $y, $width, $height);

        if ($fill && $stroke) {
            $stream->fillAndStroke();
        } elseif ($fill) {
            $stream->fill();
        } else {
            $stream->stroke();
        }

        $stream->restoreState();
        return $this;
    }

    /**
     * Parse a color option into a Color object.
     *
     * @param mixed $color Color specification (array, string, or Color)
     */
    private function parseColorOption(mixed $color): Color
    {
        if ($color instanceof Color) {
            return $color;
        }

        if (is_array($color) && count($color) === 3) {
            return new RgbColor($color[0], $color[1], $color[2]);
        }

        if (is_string($color)) {
            return RgbColor::fromHex($color);
        }

        return RgbColor::black();
    }

    /**
     * Draw a rectangle.
     */
    public function drawRectangle(
        float $x,
        float $y,
        float $width,
        float $height,
        bool $fill = false,
        bool $stroke = true,
    ): self {
        $shape = Shape::rectangle($x, $y, $width, $height);

        if ($fill && $this->currentFillColor !== null) {
            $shape->fill($this->currentFillColor);
        }
        if ($stroke && $this->currentStrokeColor !== null) {
            $shape->stroke($this->currentStrokeColor, $this->currentLineWidth);
        }

        $shape->render($this->getContentStream());
        return $this;
    }

    /**
     * Draw a circle.
     */
    public function drawCircle(
        float $cx,
        float $cy,
        float $radius,
        bool $fill = false,
        bool $stroke = true,
    ): self {
        $shape = Shape::circle($cx, $cy, $radius);

        if ($fill && $this->currentFillColor !== null) {
            $shape->fill($this->currentFillColor);
        }
        if ($stroke && $this->currentStrokeColor !== null) {
            $shape->stroke($this->currentStrokeColor, $this->currentLineWidth);
        }

        $shape->render($this->getContentStream());
        return $this;
    }

    /**
     * Draw an ellipse.
     */
    public function drawEllipse(
        float $cx,
        float $cy,
        float $rx,
        float $ry,
        bool $fill = false,
        bool $stroke = true,
    ): self {
        $shape = Shape::ellipse($cx, $cy, $rx, $ry);

        if ($fill && $this->currentFillColor !== null) {
            $shape->fill($this->currentFillColor);
        }
        if ($stroke && $this->currentStrokeColor !== null) {
            $shape->stroke($this->currentStrokeColor, $this->currentLineWidth);
        }

        $shape->render($this->getContentStream());
        return $this;
    }

    /**
     * Draw a shape.
     */
    public function drawShape(Shape $shape): self
    {
        $shape->render($this->getContentStream());
        return $this;
    }

    /**
     * Draw an image.
     *
     * @param Image|string $image Image object or path
     * @param float $x X coordinate
     * @param float $y Y coordinate
     * @param float|null $width Width (null = original)
     * @param float|null $height Height (null = original or proportional)
     */
    public function drawImage(
        Image|string $image,
        float $x,
        float $y,
        ?float $width = null,
        ?float $height = null,
    ): self {
        if (is_string($image)) {
            $image = \PdfLib\Content\Image\ImageFactory::fromFile($image);
        }

        // Register image
        $imageName = $this->getContentStream()->registerImage($image);

        // Calculate dimensions
        $originalWidth = $image->getWidth();
        $originalHeight = $image->getHeight();

        if ($width === null && $height === null) {
            $width = $originalWidth;
            $height = $originalHeight;
        } elseif ($width === null) {
            $width = $height * ($originalWidth / $originalHeight);
        } elseif ($height === null) {
            $height = $width * ($originalHeight / $originalWidth);
        }

        // Draw image
        $this->getContentStream()->drawImage($imageName, $x, $y, $width, $height);

        return $this;
    }

    /**
     * Open an address when an area of the page is clicked. Nothing is drawn.
     *
     * @param float $x Left edge
     * @param float $y Lower edge
     * @param string $uri Absolute URI with a scheme, such as "https://example.com/" or
     *                    "mailto:a@example.com". Everything but ASCII has to be encoded.
     *
     * @throws \InvalidArgumentException if the URI is not absolute or the area is empty
     */
    public function addLink(float $x, float $y, float $width, float $height, string $uri): self
    {
        if (preg_match('/^[a-z][a-z0-9+.-]*:[!-~]+$/Di', $uri) !== 1) {
            throw new \InvalidArgumentException('A link needs an absolute URI in ASCII');
        }
        if (!($width > 0 && $height > 0) || !is_finite($x + $y + $width + $height)) {
            throw new \InvalidArgumentException('The area of a link must not be empty');
        }
        $this->links[] = [[$x, $y, $x + $width, $y + $height], $uri];

        return $this;
    }

    /**
     * Get the annotations for all links that were added.
     *
     * @internal
     *
     * @return list<PdfDictionary>
     */
    public function createLinkAnnotations(): array
    {
        return array_map(static fn(array $link): PdfDictionary => new PdfDictionary([
            'Type' => PdfName::create('Annot'),
            'Subtype' => PdfName::create('Link'),
            'Rect' => PdfArray::fromValues($link[0]),
            'Border' => PdfArray::fromValues([0, 0, 0]),
            'F' => PdfNumber::int(4), // Print, which PDF/A requires
            'A' => new PdfDictionary([
                'S' => PdfName::create('URI'),
                'URI' => PdfString::literal($link[1]),
            ]),
        ]), $this->links);
    }

    /**
     * Get a canvas for more complex drawing operations.
     */
    public function getCanvas(): Canvas
    {
        return new Canvas($this->getWidth(), $this->getHeight());
    }

    /**
     * Apply a canvas to this page.
     */
    public function applyCanvas(Canvas $canvas): self
    {
        $this->getLayer()->append($canvas->getContentStream());

        return $this;
    }

    /**
     * Get the fonts of content drawn over the page, by resource name.
     *
     * @return array<string, Font>
     */
    public function getFonts(): array
    {
        return $this->foreground?->getFonts() ?? [];
    }

    /**
     * Get the images drawn over the page, by resource name.
     *
     * @return array<string, Image>
     */
    public function getImages(): array
    {
        return $this->foreground?->getImages() ?? [];
    }

    /**
     * Check if page has content.
     */
    public function hasContent(): bool
    {
        return $this->foreground !== null || $this->background !== null || $this->contentStreams !== []
            || ($this->sourceParser !== null && $this->sourceDictionary !== null
                && PageTree::contentStreams($this->sourceParser, $this->sourceDictionary) !== []);
    }

    /**
     * Create a text style from current settings.
     */
    private function createTextStyle(): TextStyle
    {
        $font = $this->currentFont ?? Type1Font::helvetica();
        $style = new TextStyle($font, $this->currentFontSize);

        if ($this->currentFillColor !== null) {
            $style = $style->withColor($this->currentFillColor);
        }

        return $style;
    }

    /**
     * Create a text style from an options array.
     *
     * @param array<string, mixed> $options
     */
    private function createTextStyleFromArray(array $options): TextStyle
    {
        $font = $options['font'] ?? $this->currentFont ?? Type1Font::helvetica();
        if (!$font instanceof Font) {
            throw new \InvalidArgumentException('Option "font" must be a ' . Font::class);
        }
        $size = self::numberOption($options, 'size', $this->currentFontSize);
        $style = new TextStyle($font, self::numberOption($options, 'fontSize', $size));

        // Handle color
        if (isset($options['color'])) {
            $color = $options['color'];
            if (is_array($color) && count($color) === 3) {
                $style = $style->withColor(new RgbColor($color[0], $color[1], $color[2]));
            } elseif (is_string($color)) {
                $style = $style->withColor(RgbColor::fromHex($color));
            } elseif ($color instanceof Color) {
                $style = $style->withColor($color);
            }
        } elseif ($this->currentFillColor !== null) {
            $style = $style->withColor($this->currentFillColor);
        }

        return $style;
    }

    /**
     * Read a numeric entry of an options array.
     *
     * @param array<string, mixed> $options
     */
    private static function numberOption(array $options, string $name, float $default): float
    {
        $value = $options[$name] ?? $default;
        if (!is_numeric($value) || !is_finite((float) $value)) {
            throw new \InvalidArgumentException("Option \"$name\" must be a number");
        }

        return (float) $value;
    }

    /**
     * Get the content drawn over the page as bytes.
     */
    public function getRenderedContent(): ?string
    {
        return $this->foreground?->getStream()->getBytes();
    }
}
