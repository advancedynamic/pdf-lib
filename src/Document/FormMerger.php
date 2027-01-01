<?php

declare(strict_types=1);

namespace PdfLib\Document;

use PdfLib\Exception\FormException;
use PdfLib\Form\TextString;
use PdfLib\Page\ContentScanner;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNull;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Writer\ObjectWriter;
use PdfLib\Writer\PdfWriter;

/**
 * Combines the interactive forms of several documents into one.
 *
 * Fields with the same full name share one value, so a top-level field whose
 * name is taken by an earlier form is renamed by appending "_2", "_3" and so
 * on. Fonts of the default resources that clash are renamed as well, together
 * with the default appearance strings that use them.
 *
 * Signatures are removed, since they cover the bytes of the original file. The
 * signature fields and their appearance stay.
 *
 * @internal
 */
final class FormMerger
{
    private const MAX_COMPARE_DEPTH = 12;

    /**
     * Number of objects to look at before two resources count as different.
     */
    private const MAX_COMPARED_OBJECTS = 20000;

    private int $comparedObjects = 0;

    /** @var array<string, true> */
    private array $names = [];

    /** @var list<PdfReference> */
    private array $fields = [];

    /** @var list<PdfReference> */
    private array $calculationOrder = [];

    /**
     * Default resources by category and name.
     *
     * @var array<string, array<string, PdfObject>>
     */
    private array $resources = [];

    private ?PdfDictionary $defaults = null;

    private bool $needsAppearances = false;

    public function __construct(private readonly PdfWriter $writer) {}

    /**
     * @throws FormException if a field that must keep its name is a duplicate
     */
    public function add(FormPart $part): self
    {
        $this->claimNames($part);

        $renamed = $this->addResources($part->defaults);
        $inherited = [];
        if ($this->defaults === null) {
            $this->defaults = $part->defaults;
        } else {
            // The form-wide defaults of this part would be lost.
            foreach (['DA', 'Q'] as $key) {
                $value = $this->resolve($part->defaults->get($key));
                if ($value !== null && !$value instanceof PdfNull) {
                    $inherited[$key] = $value;
                }
            }
        }

        foreach ($part->fields as $field) {
            $dictionary = $this->resolve($field);
            if ($dictionary instanceof PdfDictionary) {
                foreach ($inherited as $key => $value) {
                    if (!$dictionary->has($key)) {
                        $dictionary->set($key, $value);
                    }
                }
            }
        }

        $this->updateFields($part->fields, ['Font' => $renamed]);

        array_push($this->fields, ...$part->fields);
        array_push($this->calculationOrder, ...$part->calculationOrder);
        $this->needsAppearances = $this->needsAppearances || $part->needsAppearances;

        return $this;
    }

    /**
     * Get the combined form, or null if it has no fields.
     */
    public function build(): ?PdfDictionary
    {
        if ($this->fields === [] || $this->defaults === null) {
            return null;
        }

        $form = new PdfDictionary();
        $form->set('Fields', new PdfArray($this->fields));

        $resources = new PdfDictionary();
        foreach ($this->resources as $category => $entries) {
            $resources->set((string) $category, self::dictionary($entries));
        }
        $form->set('DR', $resources);

        foreach (['DA', 'Q', 'XFA'] as $key) {
            $value = $this->defaults->get($key);
            if ($value !== null) {
                $form->set($key, $value);
            }
        }
        if ($this->calculationOrder !== []) {
            $form->set('CO', new PdfArray($this->calculationOrder));
        }
        if ($this->needsAppearances) {
            $form->set('NeedAppearances', PdfBoolean::create(true));
        }

        return $form;
    }

    private function claimNames(FormPart $part): void
    {
        $claimed = [];

        foreach ($part->fields as $field) {
            $dictionary = $this->resolve($field);
            $name = $dictionary instanceof PdfDictionary ? $this->resolve($dictionary->get('T')) : null;
            if (!$dictionary instanceof PdfDictionary || !$name instanceof PdfString) {
                continue;
            }

            $text = TextString::decode($name->getValue());
            if (isset($this->names[$text])) {
                if ($part->mustKeepNames) {
                    throw FormException::duplicateField($text);
                }
                for ($i = 2; isset($this->names["{$text}_$i"]) || isset($claimed["{$text}_$i"]); $i++);
                $text .= "_$i";
                $dictionary->set('T', TextString::encode($text));
            }
            $claimed[$text] = true;
        }

        $this->names += $claimed;
    }

    /**
     * Add the default resources of a form.
     *
     * @return array<string, string> New names of the fonts that had to be renamed
     */
    private function addResources(PdfDictionary $defaults): array
    {
        $renamed = [];
        $resources = $this->resolve($defaults->get('DR'));

        foreach ($resources instanceof PdfDictionary ? $resources->getValue() : [] as $category => $entries) {
            $entries = $this->resolve($entries);
            if (!$entries instanceof PdfDictionary) {
                continue;
            }

            foreach ($entries->getValue() as $name => $value) {
                $existing = $this->resources[$category][$name] ?? null;
                if ($existing === null) {
                    $this->resources[$category][$name] = $value;
                } elseif ($category === 'Font' && $this->fingerprint($existing) !== $this->fingerprint($value)) {
                    for ($i = 2; isset($this->resources[$category]["{$name}x$i"]) || $entries->has("{$name}x$i"); $i++);
                    $this->resources[$category]["{$name}x$i"] = $value;
                    $renamed[$name] = "{$name}x$i";
                }
            }
        }

        return $renamed;
    }

    /**
     * Update all fields below the given ones.
     *
     * @param list<PdfReference> $fields
     * @param array<string, array<string, string>> $renamed
     */
    private function updateFields(array $fields, array $renamed): void
    {
        $visited = [];
        $stack = array_map(static fn(PdfObject $field): array => [$field, null], $fields);

        while (($item = array_pop($stack)) !== null) {
            [$reference, $type] = $item;
            $field = $this->resolve($reference);
            if (!$field instanceof PdfDictionary || isset($visited[spl_object_id($field)])) {
                continue;
            }
            $visited[spl_object_id($field)] = true;

            $ownType = $this->resolve($field->get('FT'));
            $type = $ownType instanceof PdfName ? $ownType->getValue() : $type;

            $appearance = $this->resolve($field->get('DA'));
            if ($appearance instanceof PdfString && array_filter($renamed) !== []) {
                $field->set('DA', PdfString::literal(
                    ContentScanner::renameResources($appearance->getValue(), $renamed),
                ));
            }

            if ($type === 'Sig') {
                $this->removeSignature($field);
            }

            $kids = $this->resolve($field->get('Kids'));
            foreach ($kids instanceof PdfArray ? $kids->getValue() : [] as $kid) {
                $stack[] = [$kid, $type];
            }
        }
    }

    private function removeSignature(PdfDictionary $field): void
    {
        $value = $field->get('V');
        $signature = $this->resolve($value);
        if ($value instanceof PdfReference && $signature instanceof PdfDictionary && $signature->has('ByteRange')) {
            $this->writer->setObject($value, clone PdfNull::instance());
        }
        // The lock takes effect with the signature that is gone now.
        $field->remove('V')->remove('Lock');
    }

    /**
     * Get a string that is equal only for objects with the same content.
     */
    private function fingerprint(PdfObject $object, int $depth = 0): string
    {
        $object = $this->resolve($object) ?? PdfNull::instance();
        $this->comparedObjects = $depth === 0 ? 0 : $this->comparedObjects + 1;
        if ($depth > self::MAX_COMPARE_DEPTH || $this->comparedObjects > self::MAX_COMPARED_OBJECTS) {
            return bin2hex(random_bytes(8));
        }

        if ($object instanceof PdfStream) {
            return 'stream' . $this->fingerprint($object->getDictionary(), $depth + 1)
                . hash('sha256', $object->getData());
        }

        if ($object instanceof PdfDictionary || $object instanceof PdfArray) {
            $parts = [];
            foreach ($object->getValue() as $key => $value) {
                $parts[] = json_encode((string) $key, JSON_INVALID_UTF8_SUBSTITUTE)
                    . ':' . $this->fingerprint($value, $depth + 1);
            }
            sort($parts);

            return hash('sha256', $object::class . implode(',', $parts));
        }

        return (new ObjectWriter())->write($object);
    }

    private function resolve(?PdfObject $object): ?PdfObject
    {
        for ($i = 0; $object instanceof PdfReference && $i < 32; $i++) {
            $object = $this->writer->getObject($object->getObjectNumber());
        }

        return $object;
    }

    /**
     * @param array<string, PdfObject> $entries
     */
    private static function dictionary(array $entries): PdfDictionary
    {
        $dictionary = new PdfDictionary();
        foreach ($entries as $name => $value) {
            $dictionary->set((string) $name, $value);
        }

        return $dictionary;
    }
}
