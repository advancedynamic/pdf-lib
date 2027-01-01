<?php

declare(strict_types=1);

namespace PdfLib\Form;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;

/**
 * Reads the interactive form of an existing document.
 *
 * Visits every dictionary at most once, so cyclic /Kids cannot cause a loop.
 * /Parent entries are not used at all.
 *
 * @internal
 */
final class FieldTree
{
    private const INHERITABLE = ['FT', 'Ff', 'V', 'DV', 'DA', 'Q', 'MaxLen', 'Opt'];

    private const MAX_REFERENCE_CHAIN = 32;

    /** @var list<FieldNode>|null */
    private ?array $fields = null;

    /** @var array<int, PdfDictionary>|null */
    private ?array $widgetPages = null;

    public function __construct(private readonly PdfParser $parser) {}

    /**
     * Get the AcroForm dictionary.
     */
    public function getAcroForm(): ?PdfDictionary
    {
        $acroForm = $this->resolve($this->parser->getCatalog()?->get('AcroForm'));

        return $acroForm instanceof PdfDictionary ? $acroForm : null;
    }

    /**
     * Get all terminal fields in document order.
     *
     * @return list<FieldNode>
     */
    public function getFields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        $fields = [];
        $visited = [];
        $stack = [];
        $this->push($stack, $this->getAcroForm()?->get('Fields'), null, []);

        while (($item = array_pop($stack)) !== null) {
            $field = $item['dictionary'];
            $id = spl_object_id($field);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;

            $name = $item['parentName'];
            $partialName = $this->resolve($field->get('T'));
            if ($partialName instanceof PdfString && $partialName->getValue() !== '') {
                $partialName = TextString::decode($partialName->getValue());
                $name = $name === null ? $partialName : "$name.$partialName";
            }

            $attributes = $item['inherited'];
            foreach (self::INHERITABLE as $key) {
                $value = $field->get($key);
                if ($value !== null) {
                    $attributes[$key] = $value;
                }
            }

            [$children, $widgets] = $this->splitKids($field);
            if ($children !== []) {
                $this->push($stack, new PdfArray($children), $name, $attributes);
                continue;
            }

            if ($widgets === []) {
                $widgets = [['reference' => $item['reference'], 'dictionary' => $field]];
            }
            $fields[] = new FieldNode(
                $name ?? 'unnamed',
                $item['reference'],
                $field,
                $item['inherited'],
                $widgets,
            );
        }

        return $this->fields = $fields;
    }

    /**
     * Find the page on which a widget is shown.
     *
     * @param array{reference: PdfReference|null, dictionary: PdfDictionary} $widget
     * @return PdfDictionary|null The page dictionary as returned by the parser
     */
    public function findPage(array $widget): ?PdfDictionary
    {
        if ($this->widgetPages === null) {
            $this->widgetPages = [];
            foreach ($this->parser->getPages() as $page) {
                $annotations = $this->resolve($page->get('Annots'));
                foreach ($annotations instanceof PdfArray ? $annotations->getValue() : [] as $annotation) {
                    if ($annotation instanceof PdfReference) {
                        $this->widgetPages[$annotation->getObjectNumber()] ??= $page;
                    }
                }
            }
        }

        $number = $widget['reference']?->getObjectNumber();
        if ($number !== null && isset($this->widgetPages[$number])) {
            return $this->widgetPages[$number];
        }

        $page = $this->resolve($widget['dictionary']->get('P'));

        return $page instanceof PdfDictionary && $page->getType() === 'Page' ? $page : null;
    }

    /**
     * Get the names of the "on" states of a check box or radio button widget.
     *
     * @return list<string>
     */
    public function getOnStates(PdfDictionary $widget): array
    {
        $states = $this->getNormalAppearance($widget);
        if (!$states instanceof PdfDictionary) {
            return [];
        }

        return array_values(array_filter(
            array_map(strval(...), array_keys($states->getValue())),
            static fn(string $state): bool => $state !== 'Off',
        ));
    }

    /**
     * Get the resolved /AP /N entry: a stream, or a dictionary of states.
     */
    public function getNormalAppearance(PdfDictionary $widget): ?PdfObject
    {
        $appearance = $this->resolve($widget->get('AP'));

        return $appearance instanceof PdfDictionary ? $this->resolve($appearance->get('N')) : null;
    }

    /**
     * Get the field type: Tx, Btn, Ch or Sig.
     */
    public function getType(FieldNode $field): ?string
    {
        $type = $this->resolve($field->attribute('FT'));

        return $type instanceof PdfName ? $type->getValue() : null;
    }

    /**
     * Get an integer attribute such as /Ff.
     */
    public function getInteger(FieldNode $field, string $key): int
    {
        $value = $this->resolve($field->attribute($key));

        return $value instanceof PdfNumber ? $value->toInt() : 0;
    }

    /**
     * Get the /Opt entries of a choice field as [export value, display text].
     *
     * @return list<array{string, string}>
     */
    public function getOptions(FieldNode $field): array
    {
        $options = [];
        $entries = $this->resolve($field->attribute('Opt'));

        foreach ($entries instanceof PdfArray ? $entries->getValue() : [] as $entry) {
            $entry = $this->resolve($entry);
            $export = $display = $entry;
            if ($entry instanceof PdfArray) {
                $export = $this->resolve($entry->get(0));
                $display = $this->resolve($entry->get(1));
            }
            if ($export instanceof PdfString && $display instanceof PdfString) {
                $options[] = [TextString::decode($export->getValue()), TextString::decode($display->getValue())];
            }
        }

        return $options;
    }

    /**
     * Follow references until a direct object is found.
     */
    public function resolve(?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference; $i++) {
            if ($i === self::MAX_REFERENCE_CHAIN) {
                return null;
            }
            $object = $this->parser->resolveReference($object);
        }

        return $object;
    }

    /**
     * Separate child fields from widgets.
     *
     * @return array{list<PdfObject>, list<array{reference: PdfReference|null, dictionary: PdfDictionary}>}
     */
    private function splitKids(PdfDictionary $field): array
    {
        $children = $widgets = [];
        $kids = $this->resolve($field->get('Kids'));

        foreach ($kids instanceof PdfArray ? $kids->getValue() : [] as $kid) {
            $dictionary = $this->resolve($kid);
            if (!$dictionary instanceof PdfDictionary) {
                continue;
            }
            if ($dictionary->has('T') || $dictionary->has('Kids')) {
                $children[] = $kid;
            } else {
                $widgets[] = [
                    'reference' => $kid instanceof PdfReference ? $kid : null,
                    'dictionary' => $dictionary,
                ];
            }
        }

        return [$children, $widgets];
    }

    /**
     * Put fields on the stack so that the first one is taken off first.
     *
     * @param list<array{reference: PdfReference|null, dictionary: PdfDictionary, parentName: string|null, inherited: array<string, PdfObject>}> $stack
     * @param array<string, PdfObject> $inherited
     */
    private function push(array &$stack, ?PdfObject $fields, ?string $parentName, array $inherited): void
    {
        $fields = $this->resolve($fields);
        if (!$fields instanceof PdfArray) {
            return;
        }

        foreach (array_reverse($fields->getValue()) as $field) {
            $dictionary = $this->resolve($field);
            if ($dictionary instanceof PdfDictionary) {
                $stack[] = [
                    'reference' => $field instanceof PdfReference ? $field : null,
                    'dictionary' => $dictionary,
                    'parentName' => $parentName,
                    'inherited' => $inherited,
                ];
            }
        }
    }
}
