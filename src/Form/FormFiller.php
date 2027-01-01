<?php

declare(strict_types=1);

namespace PdfLib\Form;

use PdfLib\Exception\FormException;
use PdfLib\Font\EmbeddableFont;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Writer\IncrementalWriter;

/**
 * Fills PDF form fields with values using incremental updates.
 *
 * This class modifies existing PDFs by appending incremental updates,
 * preserving the original document and any existing signatures.
 *
 * Values are UTF-8 and keyed by the fully qualified field name ("parent.child").
 * The visible appearance of text and combo box fields is drawn anew. Where that is
 * not possible (list boxes, text outside WinAnsi, rotated widgets) the outdated
 * appearance is removed and the viewer is asked to draw the field. An XFA form is
 * removed from the AcroForm, because viewers would show its old data instead.
 *
 * Encrypted documents are refused with a WriteException.
 *
 * @example
 * ```php
 * $filler = FormFiller::load('form.pdf');
 *
 * $filler->setFieldValue('name', 'John Doe')
 *        ->setFieldValue('email', 'john@example.com')
 *        ->setFieldValue('agree', true)
 *        ->setFieldValue('country', 'us');
 *
 * $filler->fillToFile('filled.pdf');
 * ```
 */
final class FormFiller
{
    private const FLAG_PUSHBUTTON = 65536; // Bit 17

    private string $content;
    private PdfParser $parser;
    private FormParser $formParser;
    private FieldTree $tree;

    /** @var array<string, mixed> Field values to set */
    private array $values = [];

    /** @var array<int, PdfDictionary> Changed dictionaries by object number */
    private array $edited = [];

    private bool $needsAppearances = false;

    private ?EmbeddableFont $font = null;

    private ?FieldAppearance $appearance = null;

    public function __construct(string $content)
    {
        if (!str_starts_with($content, '%PDF-')) {
            throw new \InvalidArgumentException('Invalid PDF content');
        }

        $this->content = $content;
        $this->parser = PdfParser::parseString($content);
        $this->formParser = FormParser::fromParser($this->parser);
        $this->tree = new FieldTree($this->parser);
    }

    /**
     * Load from file.
     */
    public static function load(string $path): self
    {
        if (!file_exists($path)) {
            throw new \InvalidArgumentException("PDF file not found: $path");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("Could not read PDF file: $path");
        }

        return new self($content);
    }

    /**
     * Load from string content.
     */
    public static function loadContent(string $content): self
    {
        return new self($content);
    }

    /**
     * Check if form has fields.
     */
    public function hasForm(): bool
    {
        return $this->formParser->hasForm();
    }

    /**
     * Get a field by name.
     */
    public function getField(string $name): ?FormField
    {
        return $this->formParser->getField($name);
    }

    /**
     * Get all field names.
     *
     * @return array<int, string>
     */
    public function getFieldNames(): array
    {
        return $this->formParser->getFieldNames();
    }

    /**
     * Get current field values.
     *
     * @return array<string, mixed>
     */
    public function getFieldValues(): array
    {
        return $this->formParser->getFieldValues();
    }

    /**
     * Set a field value.
     *
     * - Text: a string or number
     * - Check box: true or false, or the name of an "on" state
     * - Radio buttons: the option value, or false for none
     * - Choice: the export value or display text of an option; an array for a
     *   list box with multiple selection
     *
     * Null removes the value.
     */
    public function setFieldValue(string $name, mixed $value): self
    {
        $this->values[$name] = $value;
        return $this;
    }

    /**
     * Set multiple field values at once.
     *
     * @param array<string, mixed> $values
     */
    public function setFieldValues(array $values): self
    {
        foreach ($values as $name => $value) {
            $this->values[$name] = $value;
        }
        return $this;
    }

    /**
     * Reset a field to its default value.
     */
    public function resetField(string $name): self
    {
        $field = $this->formParser->getField($name);
        if ($field !== null) {
            $this->values[$name] = $field->getDefaultValue();
        }
        return $this;
    }

    /**
     * Reset all fields to default values.
     */
    public function resetAllFields(): self
    {
        foreach ($this->formParser->getFields() as $name => $field) {
            $this->values[$name] = $field->getDefaultValue();
        }
        return $this;
    }

    /**
     * Set a font for text that the standard fonts cannot show, for example Cyrillic.
     *
     * It is embedded only if it is needed. Without it, or if it lacks a character
     * as well, the viewer has to draw the field (/NeedAppearances).
     */
    public function setFont(EmbeddableFont $font): self
    {
        $this->font = $font;
        return $this;
    }

    /**
     * Fill the form and return PDF content.
     *
     * @throws FormException if there is no form, a field does not exist or a
     *                       value does not suit its field
     */
    public function fill(): string
    {
        if (!$this->hasForm()) {
            throw FormException::noAcroForm();
        }

        if (empty($this->values)) {
            return $this->content;
        }

        return $this->buildIncrementalUpdate();
    }

    /**
     * Fill the form and save to file.
     */
    public function fillToFile(string $path): bool
    {
        $content = $this->fill();
        return file_put_contents($path, $content) !== false;
    }

    /**
     * Build incremental update with modified field values.
     */
    private function buildIncrementalUpdate(): string
    {
        $this->edited = [];
        $this->needsAppearances = false;
        $update = new IncrementalWriter($this->content, $this->parser);
        $this->appearance = new FieldAppearance($this->tree, $update, $this->font);

        $fields = [];
        foreach ($this->tree->getFields() as $field) {
            $fields[$field->name][] = $field;
        }

        foreach ($this->values as $name => $value) {
            $name = (string) $name;
            if (!isset($fields[$name])) {
                throw FormException::fieldNotFound($name);
            }
            foreach ($fields[$name] as $field) {
                $this->setValue($update, $field, $value);
            }
        }

        $this->appearance?->finish();
        $this->updateAcroForm($update);

        return $update->write();
    }

    /**
     * Set the value of one field.
     */
    private function setValue(IncrementalWriter $update, FieldNode $field, mixed $value): void
    {
        $type = $this->tree->getType($field);
        $flags = $this->tree->getInteger($field, 'Ff');

        match (true) {
            $type === 'Tx' => $this->setText($update, $field, $value),
            $type === 'Ch' => $this->setChoice($update, $field, $value, $flags),
            $type === 'Btn' && ($flags & self::FLAG_PUSHBUTTON) === 0
                => $this->setButton($update, $field, $value, ($flags & RadioButtonGroup::FLAG_RADIO) !== 0),
            default => throw FormException::invalidValue($field->name, 'fields of this type cannot be filled'),
        };
    }

    private function setText(IncrementalWriter $update, FieldNode $field, mixed $value): void
    {
        $dictionary = $this->edit($update, $field, $field->reference, $field->dictionary);
        $text = $value === null ? null : $this->toText($field, $value);

        if ($text === null) {
            $dictionary->remove('V');
        } else {
            $maxLength = $this->tree->getInteger($field, 'MaxLen');
            if ($maxLength > 0 && mb_strlen($text, 'UTF-8') > $maxLength) {
                throw FormException::invalidValue($field->name, "longer than $maxLength characters");
            }
            $dictionary->set('V', TextString::encode($text));
        }

        // The rich text version would show the old value.
        $dictionary->remove('RV');
        $this->redraw($update, $field, $text ?? '');
    }

    private function setChoice(IncrementalWriter $update, FieldNode $field, mixed $value, int $flags): void
    {
        $options = $this->tree->getOptions($field);
        $isCombo = ($flags & DropdownField::FLAG_COMBO) !== 0;
        $isEditable = $isCombo && ($flags & DropdownField::FLAG_EDIT) !== 0;
        $selected = is_array($value) ? array_values($value) : ($value === null ? [] : [$value]);

        if (count($selected) > 1 && ($isCombo || ($flags & ListBoxField::FLAG_MULTI_SELECT) === 0)) {
            throw FormException::invalidValue($field->name, 'only one option can be selected');
        }

        $exports = $values = $displays = $indexes = [];
        foreach ($selected as $item) {
            $text = $this->toText($field, $item);
            $index = $this->findOption($options, $text);
            if ($index === null && $options !== [] && !$isEditable) {
                throw FormException::invalidValue($field->name, "\"$text\" is not one of the options");
            }
            $values[] = $index === null ? $text : $options[$index][0];
            $exports[] = TextString::encode($index === null ? $text : $options[$index][0]);
            $displays[] = $index === null ? $text : $options[$index][1];
            if ($index !== null) {
                $indexes[] = $index;
            }
        }

        $dictionary = $this->edit($update, $field, $field->reference, $field->dictionary);
        match (count($exports)) {
            0 => $dictionary->remove('V'),
            1 => $dictionary->set('V', $exports[0]),
            default => $dictionary->set('V', new PdfArray($exports)),
        };

        // Viewers prefer the indexes over the value, so they must agree.
        sort($indexes);
        if ($indexes !== [] && !$isCombo) {
            $dictionary->set('I', PdfArray::fromValues($indexes));
        } else {
            $dictionary->remove('I');
        }

        $this->redraw($update, $field, $isCombo ? $displays[0] ?? '' : $values);
    }

    private function setButton(IncrementalWriter $update, FieldNode $field, mixed $value, bool $isRadio): void
    {
        $state = $this->findState($field, $value, $isRadio);
        $dictionary = $this->edit($update, $field, $field->reference, $field->dictionary);
        $dictionary->set('V', PdfName::create($state));

        foreach ($field->widgets as $widget) {
            $states = $this->tree->getOnStates($widget['dictionary']);
            $hasState = $states === [] ? !$isRadio : in_array($state, $states, true);

            $edited = $this->edit($update, $field, $widget['reference'], $widget['dictionary']);
            $edited->set('AS', PdfName::create($hasState ? $state : 'Off'));

            if ($states === []) {
                // One picture for all states cannot show the new one.
                $this->dropAppearance($edited);
            }
        }
    }

    /**
     * Find the appearance state that stands for a button value.
     */
    private function findState(FieldNode $field, mixed $value, bool $isRadio): string
    {
        if (in_array($value, [null, false, 0, '', '0', 'Off', 'false'], true)) {
            return 'Off';
        }

        $states = [];
        foreach ($field->widgets as $index => $widget) {
            $onStates = $this->tree->getOnStates($widget['dictionary']);
            if ($onStates !== []) {
                $states[$index] = $onStates[0];
            }
            if (is_scalar($value) && !is_bool($value) && in_array((string) $value, $onStates, true)) {
                return (string) $value;
            }
        }

        // States can be numbered, with the real values listed in /Opt.
        $exports = $this->getExportValues($field);
        $index = is_scalar($value) && !is_bool($value) ? array_search((string) $value, $exports, true) : false;
        if ($index !== false && isset($states[$index])) {
            return $states[$index];
        }

        if (!$isRadio && in_array($value, [true, 1, '1', 'true', 'Yes', 'On'], true)) {
            return $states === [] ? 'Yes' : reset($states);
        }

        throw FormException::invalidValue($field->name, 'no button has this value');
    }

    /**
     * @return array<int, string>
     */
    private function getExportValues(FieldNode $field): array
    {
        $options = $this->tree->resolve($field->attribute('Opt'));
        $values = [];
        foreach ($options instanceof PdfArray ? $options->getValue() : [] as $index => $option) {
            $option = $this->tree->resolve($option);
            if ($option instanceof PdfString) {
                $values[$index] = TextString::decode($option->getValue());
            }
        }

        return $values;
    }

    /**
     * @param list<array{string, string}> $options
     */
    private function findOption(array $options, string $text): ?int
    {
        foreach ([0, 1] as $column) {
            $index = array_search($text, array_column($options, $column), true);
            if (is_int($index)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Draw new appearances for all widgets of a field.
     *
     * @param string|list<string> $value Text, or the selected values of a list box
     */
    private function redraw(IncrementalWriter $update, FieldNode $field, string|array $value): void
    {
        foreach ($field->widgets as $widget) {
            $edited = $this->edit($update, $field, $widget['reference'], $widget['dictionary']);
            $appearance = is_string($value)
                ? $this->appearance?->build($field, $widget['dictionary'], $value)
                : $this->appearance?->buildList($field, $widget['dictionary'], $value);

            if ($appearance === null) {
                $this->dropAppearance($edited);
            } else {
                $edited->set('AP', new PdfDictionary(['N' => $update->addObject($appearance)]));
            }
        }
    }

    private function dropAppearance(PdfDictionary $widget): void
    {
        $widget->remove('AP');
        $this->needsAppearances = true;
    }

    /**
     * Get the copy of a dictionary that goes into the update.
     */
    private function edit(
        IncrementalWriter $update,
        FieldNode $field,
        ?PdfReference $reference,
        PdfDictionary $original,
    ): PdfDictionary {
        if ($reference === null) {
            throw FormException::hierarchyError("$field->name is not an indirect object");
        }

        $objectNumber = $reference->getObjectNumber();
        if (!isset($this->edited[$objectNumber])) {
            $this->edited[$objectNumber] = clone $original;
            $update->updateObject($reference, $this->edited[$objectNumber]);
        }

        return $this->edited[$objectNumber];
    }

    /**
     * Ask for appearances that are missing and remove XFA data.
     */
    private function updateAcroForm(IncrementalWriter $update): void
    {
        $original = $this->tree->getAcroForm();
        if ($original === null || (!$this->needsAppearances && !$original->has('XFA'))) {
            return;
        }

        $acroForm = (clone $original)->remove('XFA');
        if ($this->needsAppearances) {
            $acroForm->set('NeedAppearances', PdfBoolean::true());
        }

        $catalog = $update->getDictionary($update->getRootReference());
        $reference = $catalog->get('AcroForm');
        if ($reference instanceof PdfReference) {
            $update->updateObject($reference, $acroForm);
        } else {
            $update->updateObject($update->getRootReference(), (clone $catalog)->set('AcroForm', $acroForm));
        }
    }

    private function toText(FieldNode $field, mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value) && !$value instanceof \Stringable) {
            throw FormException::invalidValue($field->name, 'expected text, got ' . get_debug_type($value));
        }

        $text = (string) $value;
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw FormException::invalidValue($field->name, 'not valid UTF-8');
        }

        return $text;
    }
}
