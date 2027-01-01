<?php

declare(strict_types=1);

namespace PdfLib\Form;

use PdfLib\Exception\FormException;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Writer\IncrementalWriter;
use PdfLib\Writer\StreamWriter;

/**
 * Flattens PDF form fields into static content.
 *
 * Flattening converts interactive form fields into static page content,
 * removing the interactive nature while preserving the visual appearance.
 *
 * The result is an incremental update: the original bytes, including field values,
 * are still in the file. Fields are named by their fully qualified name; the name of
 * a parent stands for all fields below it. Hidden widgets are removed without being
 * drawn. Encrypted documents are refused with a WriteException.
 *
 * @example
 * ```php
 * $flattener = new FormFlattener('form.pdf');
 *
 * // Flatten all fields
 * $flattener->flattenAll()
 *           ->save('flattened.pdf');
 *
 * // Or flatten specific fields
 * $flattener->flatten(['name', 'email'])
 *           ->exclude(['signature'])
 *           ->save('partial-flat.pdf');
 * ```
 */
final class FormFlattener
{
    private const MAX_FIELD_DEPTH = 200;

    private string $content;
    private PdfParser $parser;
    private FieldTree $tree;

    /** @var array<int, string>|null Fields to flatten (null = all) */
    private ?array $includeFields = null;

    /** @var array<int, string> Fields to exclude from flattening */
    private array $excludeFields = [];

    private ?EmbeddableFont $font = null;

    private ?FieldAppearance $appearance = null;

    public function __construct(string $path)
    {
        if (!file_exists($path)) {
            throw new \InvalidArgumentException("PDF file not found: $path");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $path");
        }

        $this->loadContent($content);
    }

    /**
     * Create from string content.
     */
    public static function fromContent(string $content): self
    {
        $instance = new \ReflectionClass(self::class);
        $flattener = $instance->newInstanceWithoutConstructor();
        $flattener->loadContent($content);
        return $flattener;
    }

    /**
     * Load PDF content.
     */
    private function loadContent(string $content): void
    {
        if (!str_starts_with($content, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF content');
        }

        $this->content = $content;
        $this->parser = PdfParser::parseString($content);
        $this->tree = new FieldTree($this->parser);
    }

    /**
     * Flatten all fields.
     */
    public function flattenAll(): self
    {
        $this->includeFields = null;
        return $this;
    }

    /**
     * Flatten specific fields.
     *
     * @param array<int, string> $fieldNames
     */
    public function flatten(array $fieldNames): self
    {
        $this->includeFields = $fieldNames;
        return $this;
    }

    /**
     * Exclude specific fields from flattening.
     *
     * @param array<int, string> $fieldNames
     */
    public function exclude(array $fieldNames): self
    {
        $this->excludeFields = $fieldNames;
        return $this;
    }

    /**
     * Set a font for text that the standard fonts cannot show, for example Cyrillic.
     *
     * It is embedded only if it is needed. Fields that have an appearance keep it. A
     * field without one, whose text neither font can show, causes a FormException.
     */
    public function setFont(EmbeddableFont $font): self
    {
        $this->font = $font;
        return $this;
    }

    /**
     * Save flattened PDF to file.
     */
    public function save(string $outputPath): bool
    {
        $content = $this->process();
        return file_put_contents($outputPath, $content) !== false;
    }

    /**
     * Get flattened PDF content.
     */
    public function getContent(): string
    {
        return $this->process();
    }

    /**
     * Process the flattening.
     */
    private function process(): string
    {
        $fields = $this->selectFields();
        if ($fields === []) {
            return $this->content;
        }

        $update = new IncrementalWriter($this->content, $this->parser);
        $this->appearance = new FieldAppearance($this->tree, $update, $this->font);
        $acroForm = $this->tree->getAcroForm() ?? new PdfDictionary();

        $pages = [];
        $flattened = [];
        foreach ($fields as $field) {
            if ($field->reference === null) {
                throw FormException::hierarchyError("$field->name is not an indirect object");
            }
            $flattened[$field->reference->getObjectNumber()] = true;

            foreach ($field->widgets as $widget) {
                if ($widget['reference'] === null) {
                    throw FormException::hierarchyError("a widget of $field->name is not an indirect object");
                }

                $page = $this->tree->findPage($widget);
                $pageNumber = $page?->getObjectNumber();
                if ($page === null || $pageNumber === null) {
                    continue; // Not shown anywhere
                }

                $number = $widget['reference']->getObjectNumber();
                $pages[$pageNumber] ??= ['page' => $page, 'widgets' => [], 'appearances' => []];
                $pages[$pageNumber]['widgets'][$number] = true;

                $appearance = $this->getAppearance($field, $widget['dictionary'], $acroForm);
                if ($appearance !== null) {
                    $pages[$pageNumber]['appearances'][$number] = $appearance;
                }
            }
        }

        foreach ($pages as $page) {
            $this->updatePage($update, $page['page'], $page['widgets'], $page['appearances']);
        }
        $this->appearance?->finish();
        $this->updateAcroForm($update, $acroForm, $flattened);

        return $update->write();
    }

    /**
     * Get the fields that have to be flattened.
     *
     * @return list<FieldNode>
     */
    private function selectFields(): array
    {
        $fields = $this->tree->getFields();

        foreach ($this->includeFields ?? [] as $name) {
            $matches = array_filter($fields, fn(FieldNode $field): bool => $this->matches($field->name, [$name]));
            if ($matches === []) {
                throw FormException::fieldNotFound($name);
            }
        }

        return array_values(array_filter(
            $fields,
            fn(FieldNode $field): bool => !$this->matches($field->name, $this->excludeFields)
                && ($this->includeFields === null || $this->matches($field->name, $this->includeFields)),
        ));
    }

    /**
     * Check whether a field or one of its parents is in a list of names.
     *
     * @param array<int, string> $names
     */
    private function matches(string $fieldName, array $names): bool
    {
        foreach ($names as $name) {
            if ($fieldName === $name || str_starts_with($fieldName, "$name.")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the appearance to draw and the operators that place it.
     *
     * @return array{object: PdfObject, matrix: string}|null Null if the widget shows nothing
     */
    private function getAppearance(FieldNode $field, PdfDictionary $widget, PdfDictionary $acroForm): ?array
    {
        $flags = $this->tree->resolve($widget->get('F'));
        $flags = $flags instanceof PdfNumber ? $flags->toInt() : 0;
        $rect = $this->getNumbers($widget->get('Rect'), 4);
        if (($flags & (FormField::ANNOT_HIDDEN | FormField::ANNOT_NO_VIEW)) !== 0 || $rect === null) {
            return null;
        }

        [$object, $stream] = $this->findAppearanceStream($field, $widget, $acroForm);
        if ($object === null || $stream === null) {
            return null;
        }

        $width = abs($rect[2] - $rect[0]);
        $height = abs($rect[3] - $rect[1]);
        $box = $this->getNumbers($stream->get('BBox'), 4);

        // A form XObject needs entries that appearance streams often lack.
        if ($box === null || !$stream->getDictionary()->has('Resources') || $stream->getDictionary()->getSubtype() !== 'Form') {
            $box ??= [0.0, 0.0, $width, $height];
            $dictionary = clone $stream->getDictionary();
            $dictionary->set('Type', PdfName::create('XObject'));
            $dictionary->set('Subtype', PdfName::create('Form'));
            $dictionary->set('BBox', PdfArray::fromValues($box));
            if (!$dictionary->has('Resources')) {
                $dictionary->set('Resources', $acroForm->get('DR') ?? new PdfDictionary());
            }
            $object = PdfStream::fromEncoded($dictionary, $stream->getData());
        }

        $matrix = $this->getNumbers($stream->get('Matrix'), 6) ?? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $placement = $this->calculatePlacement($rect, $box, $matrix);

        return $placement === null ? null : ['object' => $object, 'matrix' => $placement];
    }

    /**
     * Find the stream for the current state of a widget.
     *
     * @return array{PdfObject, PdfStream}|array{null, null} The entry as it is
     *         referenced, and the stream itself
     */
    private function findAppearanceStream(FieldNode $field, PdfDictionary $widget, PdfDictionary $acroForm): array
    {
        $type = $this->tree->getType($field);
        $normal = $this->tree->getNormalAppearance($widget);

        $needsAppearances = $this->tree->resolve($acroForm->get('NeedAppearances'));
        $isOutdated = $needsAppearances instanceof PdfBoolean && $needsAppearances->getValue();

        // Redraw text where the file has no appearance or says it is not valid.
        if (($type === 'Tx' || $type === 'Ch') && ($isOutdated || !$normal instanceof PdfStream)) {
            $isList = $type === 'Ch' && ($this->tree->getInteger($field, 'Ff') & DropdownField::FLAG_COMBO) === 0;
            $text = $isList ? $this->getSelectedValues($field) : $this->getDisplayText($field, $type);
            if ($text !== '' && ($text !== [] || $this->tree->getOptions($field) !== [])) {
                $stream = match (true) {
                    $text === null => null,
                    is_array($text) => $this->appearance?->buildList($field, $widget, $text),
                    default => $this->appearance?->build($field, $widget, $text),
                };
                if ($stream !== null) {
                    return [$stream, $stream];
                }
                if (!$normal instanceof PdfStream) {
                    throw FormException::noAppearance($field->name);
                }
            }
        }

        $appearances = $this->tree->resolve($widget->get('AP'));
        $entry = $appearances instanceof PdfDictionary ? $appearances->get('N') : null;

        if ($normal instanceof PdfDictionary) {
            $state = $this->tree->resolve($widget->get('AS'));
            $entry = $normal->get($state instanceof PdfName ? $state->getValue() : 'Off');
        }

        $stream = $this->tree->resolve($entry);

        return $entry !== null && $stream instanceof PdfStream ? [$entry, $stream] : [null, null];
    }

    /**
     * Get the text a field shows.
     *
     * @return string|null Null if the field has a value that cannot be drawn
     */
    private function getDisplayText(FieldNode $field, string $type): ?string
    {
        $value = $this->tree->resolve($field->attribute('V'));
        if ($value === null || $value instanceof PdfNull) {
            return '';
        }
        if (!$value instanceof PdfString) {
            return null;
        }

        $text = TextString::decode($value->getValue());
        if ($type === 'Ch') {
            foreach ($this->tree->getOptions($field) as [$export, $display]) {
                if ($export === $text) {
                    return $display;
                }
            }
        }

        return $text;
    }

    /**
     * Get the selected values of a list box.
     *
     * @return list<string>|null Null if the field has a value that cannot be drawn
     */
    private function getSelectedValues(FieldNode $field): ?array
    {
        $value = $this->tree->resolve($field->attribute('V'));
        if ($value === null || $value instanceof PdfNull) {
            return [];
        }

        $values = [];
        foreach ($value instanceof PdfArray ? $value->getValue() : [$value] as $item) {
            $item = $this->tree->resolve($item);
            if (!$item instanceof PdfString) {
                return null;
            }
            $values[] = TextString::decode($item->getValue());
        }

        return $values;
    }

    /**
     * Calculate the matrix that maps an appearance onto its rectangle
     * (ISO 32000, 12.5.5, algorithm "appearance streams").
     *
     * @param array<int, float> $rect
     * @param array<int, float> $box
     * @param array<int, float> $matrix
     */
    private function calculatePlacement(array $rect, array $box, array $matrix): ?string
    {
        [$a, $b, $c, $d, $e, $f] = $matrix;
        $x = $y = [];
        foreach ([[0, 1], [0, 3], [2, 1], [2, 3]] as [$i, $j]) {
            $x[] = $a * $box[$i] + $c * $box[$j] + $e;
            $y[] = $b * $box[$i] + $d * $box[$j] + $f;
        }

        $width = max($x) - min($x);
        $height = max($y) - min($y);
        if ($width <= 0.0 || $height <= 0.0) {
            return null;
        }

        $scaleX = abs($rect[2] - $rect[0]) / $width;
        $scaleY = abs($rect[3] - $rect[1]) / $height;

        return sprintf(
            '%.6F 0 0 %.6F %.4F %.4F cm',
            $scaleX,
            $scaleY,
            min($rect[0], $rect[2]) - min($x) * $scaleX,
            min($rect[1], $rect[3]) - min($y) * $scaleY,
        );
    }

    /**
     * Draw appearances into a page and remove the widgets.
     *
     * @param array<int, true> $widgets Object numbers of the flattened widgets
     * @param array<int, array{object: PdfObject, matrix: string}> $appearances By widget number
     */
    private function updatePage(IncrementalWriter $update, PdfDictionary $original, array $widgets, array $appearances): void
    {
        $page = clone $original;

        if ($appearances !== []) {
            $resources = $this->tree->resolve($this->findPageAttribute($page, 'Resources'));
            $resources = $resources instanceof PdfDictionary ? clone $resources : new PdfDictionary();
            $xObjects = $this->tree->resolve($resources->get('XObject'));
            $xObjects = $xObjects instanceof PdfDictionary ? clone $xObjects : new PdfDictionary();

            // The page content may leave a changed coordinate system behind.
            $content = "\nQ\n";
            foreach ($appearances as $number => $appearance) {
                $name = "FlatField$number";
                while ($xObjects->has($name)) {
                    $name .= 'x';
                }
                $object = $appearance['object'];
                $xObjects->set($name, $object instanceof PdfReference ? $object : $update->addObject($object));
                $content .= "q {$appearance['matrix']} /$name Do Q\n";
            }

            $resources->set('XObject', $xObjects);
            $page->set('Resources', $resources);

            $streamWriter = new StreamWriter();
            $page->set('Contents', new PdfArray([
                $update->addObject($streamWriter->createContentStream("q\n", false)),
                ...$this->getContentReferences($page),
                $update->addObject($streamWriter->createContentStream($content)),
            ]));
        }

        $annotations = $this->tree->resolve($page->get('Annots'));
        if ($annotations instanceof PdfArray) {
            $remaining = array_filter(
                $annotations->getValue(),
                static fn(PdfObject $annotation): bool => !$annotation instanceof PdfReference
                    || !isset($widgets[$annotation->getObjectNumber()]),
            );
            if ($remaining === []) {
                $page->remove('Annots');
            } else {
                $page->set('Annots', new PdfArray($remaining));
            }
        }

        $update->updateObject(
            PdfReference::create((int) $original->getObjectNumber(), (int) $original->getGenerationNumber()),
            $page,
        );
    }

    /**
     * @return list<PdfReference>
     */
    private function getContentReferences(PdfDictionary $page): array
    {
        $contents = $page->get('Contents');
        $resolved = $this->tree->resolve($contents);
        $items = $resolved instanceof PdfArray ? $resolved->getValue() : [$contents];

        return array_values(array_filter(
            $items,
            static fn(?PdfObject $item): bool => $item instanceof PdfReference,
        ));
    }

    /**
     * Get a page attribute that can be inherited from the page tree.
     */
    private function findPageAttribute(PdfDictionary $page, string $key): ?PdfObject
    {
        $visited = [];
        $node = $page;
        while ($node instanceof PdfDictionary && !isset($visited[spl_object_id($node)])) {
            $visited[spl_object_id($node)] = true;
            if ($node->has($key)) {
                return $node->get($key);
            }
            $node = $this->tree->resolve($node->get('Parent'));
        }

        return null;
    }

    /**
     * Remove flattened fields from the AcroForm, and the form if none is left.
     *
     * @param array<int, true> $flattened Object numbers of the flattened fields
     */
    private function updateAcroForm(IncrementalWriter $update, PdfDictionary $original, array $flattened): void
    {
        $visited = [];
        $remaining = $this->pruneFields($update, $original->get('Fields'), $flattened, $visited);

        $rootReference = $update->getRootReference();
        $catalog = $update->getDictionary($rootReference);
        $reference = $catalog->get('AcroForm');

        if ($remaining === []) {
            $update->updateObject($rootReference, (clone $catalog)->remove('AcroForm'));
            return;
        }

        $acroForm = clone $original;
        $acroForm->set('Fields', new PdfArray($remaining));
        $acroForm->remove('XFA'); // It describes the fields that are gone

        $order = $this->tree->resolve($acroForm->get('CO'));
        if ($order instanceof PdfArray) {
            $acroForm->set('CO', new PdfArray(array_filter(
                $order->getValue(),
                static fn(PdfObject $field): bool => !$field instanceof PdfReference
                    || !isset($flattened[$field->getObjectNumber()]),
            )));
        }

        if ($reference instanceof PdfReference) {
            $update->updateObject($reference, $acroForm);
        } else {
            $update->updateObject($rootReference, (clone $catalog)->set('AcroForm', $acroForm));
        }
    }

    /**
     * Remove flattened fields, and parents that become empty, from a field array.
     *
     * @param array<int, true> $flattened
     * @param array<int, true> $visited
     * @return list<PdfObject>
     */
    private function pruneFields(IncrementalWriter $update, ?PdfObject $fields, array $flattened, array &$visited, int $depth = 0): array
    {
        $fields = $this->tree->resolve($fields);
        $remaining = [];

        foreach ($fields instanceof PdfArray ? $fields->getValue() : [] as $field) {
            if (!$field instanceof PdfReference) {
                $remaining[] = $field;
                continue;
            }

            $number = $field->getObjectNumber();
            if (isset($flattened[$number]) || isset($visited[$number])) {
                continue;
            }
            $visited[$number] = true;

            $dictionary = $this->tree->resolve($field);
            $kids = $dictionary instanceof PdfDictionary ? $this->tree->resolve($dictionary->get('Kids')) : null;
            if ($dictionary instanceof PdfDictionary && $kids instanceof PdfArray && !$kids->isEmpty()) {
                if ($depth >= self::MAX_FIELD_DEPTH) {
                    throw FormException::hierarchyError('fields are nested too deeply');
                }

                $remainingKids = $this->pruneFields($update, $kids, $flattened, $visited, $depth + 1);
                if ($remainingKids === []) {
                    continue;
                }
                if (count($remainingKids) !== $kids->count()) {
                    $update->updateObject($field, (clone $dictionary)->set('Kids', new PdfArray($remainingKids)));
                }
            }

            $remaining[] = $field;
        }

        return $remaining;
    }

    /**
     * Read an array of numbers.
     *
     * @return array<int, float>|null Null if it does not have exactly $count numbers
     */
    private function getNumbers(?PdfObject $array, int $count): ?array
    {
        $array = $this->tree->resolve($array);
        if (!$array instanceof PdfArray || $array->count() !== $count) {
            return null;
        }

        $numbers = [];
        foreach ($array->getValue() as $item) {
            $item = $this->tree->resolve($item);
            if (!$item instanceof PdfNumber) {
                return null;
            }
            $numbers[] = $item->toFloat();
        }

        return $numbers;
    }
}
