<?php

declare(strict_types=1);

namespace PdfLib\Security\Signature\Pdf;

use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Parser\XrefParser;
use PdfLib\Writer\ObjectWriter;

/**
 * Finds out what was appended to a file after it had been signed.
 *
 * Two kinds of changes are recognized: data that is added to the document security
 * store, and further signatures with their form fields. Whatever cannot be shown to
 * be one of them counts as a change of the document.
 *
 * Both revisions need sound cross-reference data. Readers repair wrong entries by
 * looking for the object elsewhere in the file, and might find it in the appended part.
 *
 * @internal
 */
final class RevisionComparer
{
    public const NONE = 'none';
    public const VALIDATION_DATA = 'validation-data';
    public const SIGNATURES = 'signatures';
    public const OTHER = 'other';

    /** Entries a new signature field may have. Actions and optional content are left out. */
    private const FIELD_KEYS = [
        'Type', 'Subtype', 'FT', 'T', 'TU', 'TM', 'Ff', 'V', 'Lock', 'SV', 'DA', 'Q', 'Rect', 'P', 'F', 'AP',
        'NM', 'M', 'MK', 'BS', 'Border', 'C',
    ];

    /** Entries a form may have that was made for a signature */
    private const FORM_KEYS = ['Fields', 'SigFlags', 'DA', 'DR'];

    private const MAX_OBJECTS = 200000;
    private const MAX_DEPTH = 200;

    /** Work for all revisions together, in objects read */
    private const BUDGET = 5000000;

    /** Number of bytes that count like one object */
    private const BYTES_PER_OBJECT = 200;

    /** Distance from the end in which all readers look for "startxref" */
    private const TAIL_LENGTH = 1024;

    private bool $isIncomplete = false;

    private ?bool $isCurrentSound = null;

    /** @var array<int, 'none'|'validation-data'|'signatures'|'other'> Results by length of the revision */
    private array $results = [];

    /**
     * @param PdfParser $current Parser of the complete content
     * @param int $budget Work allowed for all revisions together
     */
    public function __construct(
        private readonly string $content,
        private readonly PdfParser $current,
        private int $budget = self::BUDGET,
    ) {}

    /**
     * Check if a result is "other" only because the document is too large to compare.
     */
    public function isIncomplete(): bool
    {
        return $this->isIncomplete;
    }

    /**
     * @param int $signedLength Length of the signed revision
     *
     * @return 'none'|'validation-data'|'signatures'|'other'
     */
    public function compare(int $signedLength): string
    {
        if ($signedLength === strlen($this->content)) {
            return self::NONE;
        }

        return $this->results[$signedLength] ??= $this->compareRevision($signedLength);
    }

    /**
     * @return 'validation-data'|'signatures'|'other'
     */
    private function compareRevision(int $signedLength): string
    {
        try {
            $signed = PdfParser::parseString(substr($this->content, 0, $signedLength));

            return $this->classify($signed, $this->current, $signedLength);
        } catch (\Throwable) {
            return self::OTHER;
        }
    }

    /**
     * Check if all readers see the same objects in the complete file.
     */
    private function isCurrentSound(int $signedLength): bool
    {
        $tail = substr($this->content, -self::TAIL_LENGTH);

        return ($this->isCurrentSound ??= $this->current->findWrongEntry() === null
                && preg_match('/startxref[\x00\s]+\d+[\x00\s]+%%EOF[\x00\s]*$/D', $tail) === 1
                && !$this->current->hasConflictingObjects())
            && $this->hasOnlyListedObjects($signedLength);
    }

    /**
     * Check if the last version of each appended object is the one in use.
     *
     * Also looks into streams, which some readers do not skip when they repair a file.
     */
    private function hasOnlyListedObjects(int $signedLength): bool
    {
        $pattern = '/(?<![0-9])([0-9]{1,10})[\x00\s]{1,16}+[0-9]{1,5}[\x00\s]{1,16}+obj(?![a-zA-Z])/';
        $offsets = [];
        for ($position = $signedLength; preg_match($pattern, $this->content, $match, PREG_OFFSET_CAPTURE, $position) === 1;) {
            [$text, $offset] = $match[0];
            $offsets[(int) $match[1][0]] = $offset;
            $position = $offset + strlen($text);
        }

        $xref = $this->current->getXref();
        foreach ($offsets as $number => $offset) {
            if (($xref[$number]['type'] ?? null) !== XrefParser::ENTRY_IN_USE || $xref[$number]['offset'] !== $offset) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return 'validation-data'|'signatures'|'other'
     */
    private function classify(PdfParser $signed, PdfParser $current, int $signedLength): string
    {
        $root = $signed->getTrailer()?->get('Root');
        $currentRoot = $current->getTrailer()?->get('Root');
        if (!$root instanceof PdfReference || !$currentRoot instanceof PdfReference || !$root->equals($currentRoot)
            || self::serialize($signed->getTrailer()?->get('Info')) !== self::serialize($current->getTrailer()?->get('Info'))
            || $current->isEncrypted()) {
            return self::OTHER;
        }

        $before = $signed->getXref();
        $after = $current->getXref();
        if (count($after) > self::MAX_OBJECTS) {
            return self::OTHER;
        }

        $added = $changedStores = $changed = [];
        foreach ($after as $number => $entry) {
            $old = $before[$number] ?? null;
            // An entry of the signed part may not point into the appended part.
            if ($old !== null && $old['type'] === XrefParser::ENTRY_IN_USE && $old['offset'] >= $signedLength) {
                return self::OTHER;
            }
            if ($old === $entry || ($old === null && $entry['type'] === XrefParser::ENTRY_FREE)) {
                continue;
            }
            if ($old === null || $old['type'] === XrefParser::ENTRY_FREE) {
                $added[$number] = true;
            } elseif ($entry['type'] === XrefParser::ENTRY_FREE) {
                return self::OTHER;
            } elseif (self::isStore($signed, $number)) {
                $changedStores[$number] = true;
            } elseif ($number !== $root->getObjectNumber()) {
                $changed[$number] = true;
            }
        }
        if (array_diff_key($before, $after) !== []) {
            return self::OTHER;
        }

        // From here on all objects are read, which takes time for each revision.
        if ($this->budget <= 0) {
            $this->isIncomplete = true;

            return self::OTHER;
        }
        $this->budget -= count($after) + intdiv($signedLength, self::BYTES_PER_OBJECT);
        if ($signed->findWrongEntry() !== null || !$this->isCurrentSound($signedLength)) {
            return self::OTHER;
        }

        $oldDocument = new SignedDocument($signed);
        $newDocument = new SignedDocument($current);
        $fields = self::getNewSignatures($oldDocument, $newDocument, $added);
        $oldCatalog = $oldDocument->getCatalog();
        $newCatalog = $newDocument->getCatalog();
        $store = $newCatalog->get('DSS');
        if ($fields === null || ($fields === [] && ($store === null || $changed !== []))) {
            return self::OTHER;
        }

        $ignored = $fields === [] ? ['DSS'] : ['DSS', 'AcroForm'];
        if (self::without($oldCatalog, $ignored) !== self::without($newCatalog, $ignored)) {
            return self::OTHER;
        }

        $reachable = [];
        if ($store !== null) {
            self::collect($store, $current, $reachable);
        }
        if ($fields !== []) {
            if (!self::isFormExtended($oldDocument, $newDocument, $fields)) {
                return self::OTHER;
            }
            foreach (array_keys($changed) as $number) {
                if (!self::isChangedForSignature($number, $oldDocument, $newDocument, $fields, $reachable)) {
                    return self::OTHER;
                }
            }
            self::collectSignatures($newDocument, $fields, $reachable);
        }

        foreach (array_keys($added) as $number) {
            $object = $current->getObject($number, $after[$number]['generation'] ?? 0);
            $isContainer = $object instanceof PdfStream
                && in_array($object->getDictionary()->getType(), ['XRef', 'ObjStm'], true);
            if (!isset($reachable[$number]) && !$isContainer) {
                return self::OTHER;
            }
        }

        $isHarmless = self::hasSameObjects($signed, $current, array_diff_key($before, $added + $changedStores + $changed))
            && !self::refersTo($signed, $before, $added + $changedStores)
            // Entries are corrected when they are used, and by now all of them were.
            && !$signed->wasRepaired() && !$current->wasRepaired();

        return match (true) {
            !$isHarmless => self::OTHER,
            $fields === [] => self::VALIDATION_DATA,
            default => self::SIGNATURES,
        };
    }

    /**
     * Find the fields that were signed after the signed revision, by object number.
     *
     * The caller verifies each of these signatures, so none of them can be a fake.
     *
     * @param array<int, true> $added
     *
     * @return array<int, SignatureFieldNode>|null Null if one of them is not just a signature
     */
    private static function getNewSignatures(SignedDocument $old, SignedDocument $new, array $added): ?array
    {
        $oldFields = [];
        foreach ($old->getFields() as $field) {
            if ($field->reference !== null) {
                $oldFields[$field->reference->getObjectNumber()] = $field;
            }
        }

        $result = [];
        foreach ($new->getFields() as $field) {
            $value = $field->dictionary->get('V');
            if (!$field->isSignature() || !$value instanceof PdfReference || !isset($added[$value->getObjectNumber()])) {
                continue;
            }
            $number = $field->reference?->getObjectNumber();
            if ($number === null || $new->getDictionary($value) === null
                || !self::hasSimpleAppearance($new, $field->widget)) {
                return null;
            }
            $previous = $oldFields[$number] ?? null;
            if ($previous !== null) {
                if (!$previous->isSignature() || $old->resolve($previous->dictionary->get('V')) !== null) {
                    return null;
                }
            } elseif (!isset($added[$number])
                || array_diff(array_keys($field->dictionary->getValue()), self::FIELD_KEYS) !== []
                || ($field->dictionary->has('Subtype') && $new->getName($field->dictionary->get('Subtype')) !== 'Widget')) {
                return null;
            }
            $result[$number] = $field;
        }

        return $result;
    }

    /**
     * Check that the form is the same as before, except for new signature fields at its end.
     *
     * @param array<int, SignatureFieldNode> $fields
     */
    private static function isFormExtended(SignedDocument $old, SignedDocument $new, array $fields): bool
    {
        $oldForm = $old->getDictionary($old->getCatalog()->get('AcroForm'));
        $newForm = $new->getDictionary($new->getCatalog()->get('AcroForm'));
        if ($newForm === null) {
            return false;
        }
        $isSame = $oldForm === null
            ? array_diff(array_keys($newForm->getValue()), self::FORM_KEYS) === []
            : self::without($oldForm, ['Fields', 'SigFlags']) === self::without($newForm, ['Fields', 'SigFlags']);

        return $isSame && self::isListExtended(
            $old->getItems($oldForm?->get('Fields')),
            $new->getItems($newForm->get('Fields')),
            $fields,
        );
    }

    /**
     * Check if the new version of an object differs only by what a signature needs.
     *
     * @param array<int, SignatureFieldNode> $fields
     * @param array<int, true> $reachable Receives a list that was moved to its own object
     */
    private static function isChangedForSignature(
        int $number,
        SignedDocument $old,
        SignedDocument $new,
        array $fields,
        array &$reachable,
    ): bool {
        $form = $old->getCatalog()->get('AcroForm');
        if ($form instanceof PdfReference && $form->getObjectNumber() === $number) {
            // isFormExtended() looked at the form in use, which has to be this one.
            return self::serialize($form) === self::serialize($new->getCatalog()->get('AcroForm'));
        }

        $before = $old->parser->getObject($number);
        $after = $new->parser->getObject($number);
        if ($before instanceof PdfArray && $after instanceof PdfArray) {
            return self::isListExtended($before->getValue(), $after->getValue(), $fields);
        }
        if (!$before instanceof PdfDictionary || !$after instanceof PdfDictionary) {
            return false;
        }

        if (isset($fields[$number])) {
            return self::without($before, ['V', 'AP']) === self::without($after, ['V', 'AP']);
        }
        foreach ($fields as $field) {
            if ($field->widgetReference?->getObjectNumber() === $number) {
                return self::without($before, ['AP']) === self::without($after, ['AP']);
            }
        }

        // What remains is a page that shows the signature.
        $list = $after->get('Annots');
        if ($list instanceof PdfReference) {
            $reachable[$list->getObjectNumber()] = true;
        }

        return self::without($before, ['Annots']) === self::without($after, ['Annots'])
            && self::isListExtended($old->getItems($before->get('Annots')), $new->getItems($list), $fields);
    }

    /**
     * Check if a list only got references to signature fields at its end.
     *
     * @param array<int, PdfObject> $before
     * @param array<int, PdfObject> $after
     * @param array<int, SignatureFieldNode> $fields
     */
    private static function isListExtended(array $before, array $after, array $fields): bool
    {
        $serialize = static fn(PdfObject $object): string => self::serialize($object);
        if (array_map($serialize, array_values($before))
            !== array_map($serialize, array_slice(array_values($after), 0, count($before)))) {
            return false;
        }
        foreach (array_slice(array_values($after), count($before)) as $item) {
            if (!$item instanceof PdfReference || !isset($fields[$item->getObjectNumber()])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check that a widget looks the same whatever the mouse pointer does.
     */
    private static function hasSimpleAppearance(SignedDocument $document, PdfDictionary $widget): bool
    {
        $appearance = $document->getDictionary($widget->get('AP'));

        return $appearance === null || array_diff(array_keys($appearance->getValue()), ['N']) === [];
    }

    /**
     * Collect all objects that belong to new signatures.
     *
     * @param array<int, SignatureFieldNode> $fields
     * @param array<int, true> $reachable
     */
    private static function collectSignatures(SignedDocument $document, array $fields, array &$reachable): void
    {
        $form = $document->getCatalog()->get('AcroForm');
        $list = $document->getDictionary($form)?->get('Fields');
        foreach ([$form, $list] as $object) {
            if ($object instanceof PdfReference) {
                $reachable[$object->getObjectNumber()] = true;
            }
        }
        $resources = $document->getDictionary($form)?->get('DR');
        if ($resources !== null) {
            self::collect($resources, $document->parser, $reachable);
        }
        foreach ($fields as $number => $field) {
            $reachable[$number] = true;
            self::collect((clone $field->dictionary)->remove('P'), $document->parser, $reachable);
            self::collect((clone $field->widget)->remove('P'), $document->parser, $reachable);
        }
    }

    /**
     * Check that objects did not change, whatever their entries say.
     *
     * An object at the end of the signed part could go on in the appended part.
     *
     * @param array<int, array{type: string, generation: int}> $entries
     */
    private static function hasSameObjects(PdfParser $signed, PdfParser $current, array $entries): bool
    {
        $root = $current->getRootReference()['id'] ?? null;
        foreach ($entries as $number => $entry) {
            if ($entry['type'] === XrefParser::ENTRY_FREE || $number === $root) {
                continue;
            }
            $before = self::serialize($signed->getObject($number, $entry['generation']));
            if ($before !== self::serialize($current->getObject($number, $entry['generation']))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if an object is the document security store or its VRI dictionary.
     */
    private static function isStore(PdfParser $signed, int $number): bool
    {
        $document = new SignedDocument($signed);
        $store = $document->getCatalog()->get('DSS');
        $related = $document->getDictionary($store)?->get('VRI');

        return ($store instanceof PdfReference && $store->getObjectNumber() === $number)
            || ($related instanceof PdfReference && $related->getObjectNumber() === $number);
    }

    /**
     * @param list<string> $keys
     */
    private static function without(PdfDictionary $dictionary, array $keys): string
    {
        $copy = clone $dictionary;
        foreach ($keys as $key) {
            $copy->remove($key);
        }

        return self::serialize($copy);
    }

    private static function serialize(?PdfObject $object): string
    {
        return $object === null ? '' : (new ObjectWriter())->write($object);
    }

    /**
     * Collect the numbers of all objects that can be reached.
     *
     * @param array<int, true> $numbers
     */
    private static function collect(PdfObject $object, PdfParser $parser, array &$numbers): void
    {
        $queue = [$object];
        while (($item = array_pop($queue)) !== null) {
            foreach (self::getReferences($item) as $reference) {
                $number = $reference->getObjectNumber();
                if (!isset($numbers[$number])) {
                    $numbers[$number] = true;
                    $target = $parser->resolveReference($reference);
                    if ($target !== null) {
                        $queue[] = $target;
                    }
                }
            }
        }
    }

    /**
     * Check if the signed part refers to objects that were added or changed later,
     * other than through the document security store.
     *
     * Such a reference would bring new content into the signed part.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<int, true> $changed
     */
    private static function refersTo(PdfParser $signed, array $entries, array $changed): bool
    {
        $root = $signed->getTrailer()?->get('Root');
        $rootNumber = $root instanceof PdfReference ? $root->getObjectNumber() : null;

        foreach ($entries as $number => $entry) {
            if ($entry['type'] === XrefParser::ENTRY_FREE) {
                continue;
            }
            $generation = $entry['generation'] ?? 0;
            $object = $signed->getObject($number, is_int($generation) ? $generation : 0);
            if ($object instanceof PdfDictionary) {
                $key = $number === $rootNumber ? 'DSS' : (self::isStore($signed, $number) ? 'VRI' : null);
                $object = $key === null ? $object : (clone $object)->remove($key);
            }
            foreach ($object === null ? [] : self::getReferences($object) as $reference) {
                if (isset($changed[$reference->getObjectNumber()])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get the references in an object without following them.
     *
     * @return \Generator<int, PdfReference>
     */
    private static function getReferences(PdfObject $object, int $depth = 0): \Generator
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \RuntimeException('Objects are nested too deeply');
        }

        if ($object instanceof PdfReference) {
            yield $object;
        } elseif ($object instanceof PdfStream) {
            yield from self::getReferences($object->getDictionary(), $depth + 1);
        } elseif ($object instanceof PdfDictionary || $object instanceof PdfArray) {
            foreach ($object->getValue() as $item) {
                yield from self::getReferences($item, $depth + 1);
            }
        }
    }
}
