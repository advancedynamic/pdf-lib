<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Form\FormFiller;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfName;
use PdfLib\Parser\Object\PdfNumber;
use PdfLib\Parser\Object\PdfObject;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\Object\PdfString;
use PdfLib\Parser\PdfParser;
use PdfLib\Security\Signature\Pdf\RevisionComparer;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Writer\IncrementalWriter;

/**
 * What may happen between two signatures: further signatures, but no other change.
 */
final class FurtherSignatureTest extends SigningTestCase
{
    /**
     * @dataProvider provideDocuments
     */
    public function testSeveralSignaturesAreValid(string $pdf): void
    {
        foreach (['Alice' => 'A', 'Bob' => 'B', 'Carol' => 'C'] as $name => $field) {
            $pdf = self::signer($pdf, $name, self::field($field))->sign();
        }

        $result = Signer::verifyContent($pdf);

        self::assertSame([], $result['errors']);
        self::assertTrue($result['valid']);
        self::assertSame('Carol', $result['signer']);
        $changes = array_column($result['signatures'], 'laterChanges', 'field');
        ksort($changes);
        self::assertSame(['A' => 'signatures', 'B' => 'signatures', 'C' => 'none'], $changes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDocuments(): iterable
    {
        $page = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Contents 4 0 R /Annots %s >>';
        $note = '<< /Type /Annot /Subtype /Text /Rect [0 0 9 9] /Contents (Note) >>';
        $text = '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /Rect [0 0 50 20] /P 3 0 R >>';
        $empty = '<< /Type /Annot /Subtype /Widget /FT /Sig /T (B) /Rect [0 0 50 20] /P 3 0 R >>';
        $build = static fn(string $form, string $annotations, array $objects = []): array => $objects + [
            1 => "<< /Type /Catalog /Pages 2 0 R $form >>",
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => sprintf($page, $annotations),
            4 => PdfBuilder::stream('0 0 m'),
        ];

        yield 'no form' => [PdfBuilder::withTable(PdfBuilder::onePage())];
        yield 'direct form' => [PdfBuilder::withTable($build(
            '/AcroForm << /Fields [5 0 R] /DA (/Helv 0 Tf) >>',
            '[5 0 R]',
            [5 => $text],
        ))];
        yield 'empty field' => [PdfBuilder::withTable($build('/AcroForm 6 0 R', '[5 0 R]', [
            5 => $empty,
            6 => '<< /Fields [5 0 R] >>',
        ]))];
        yield 'empty field with its own widget' => [PdfBuilder::withTable($build('/AcroForm 6 0 R', '[7 0 R]', [
            5 => '<< /FT /Sig /T (B) /Kids [7 0 R] >>',
            6 => '<< /Fields [5 0 R] >>',
            7 => '<< /Type /Annot /Subtype /Widget /Parent 5 0 R /Rect [0 0 50 20] /P 3 0 R >>',
        ]))];
        yield 'lists in their own objects' => [PdfBuilder::withTable($build('/AcroForm 6 0 R', '8 0 R', [
            5 => $text,
            6 => '<< /Fields 9 0 R >>',
            7 => $note,
            8 => '[7 0 R 5 0 R]',
            9 => '[5 0 R]',
        ]))];
        $objects = $build('/AcroForm 6 0 R', '[5 0 R]', [5 => $text, 6 => '<< /Fields [5 0 R] >>']);
        $contents = $objects[4];
        unset($objects[4]);
        yield 'object stream' => [PdfBuilder::withStream([4 => $contents], '', $objects)];
    }

    /**
     * Another program may append to a list that is an object of its own.
     *
     * @dataProvider provideListItems
     */
    public function testListsMayBeExtendedInPlace(?PdfObject $extra, string $expected): void
    {
        $document = PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields 5 0 R /SigFlags 3 >> >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Annots 6 0 R >>',
            5 => '[]',
            6 => '[7 0 R]',
            7 => '<< /Type /Annot /Subtype /Text /Rect [0 0 9 9] >>',
        ]);
        $writer = IncrementalWriter::fromString($document);
        $field = self::addField($writer);
        $writer->updateObject(PdfReference::create(5), new PdfArray([$field]));
        $items = [PdfReference::create(7), $field];
        if ($extra !== null) {
            $items[] = $extra;
        }
        $writer->updateObject(PdfReference::create(6), new PdfArray($items));

        self::assertSame($expected, self::compare($document, $writer->write()));
    }

    /**
     * @return array<string, array{PdfObject|null, string}>
     */
    public static function provideListItems(): array
    {
        return [
            'only the signature' => [null, 'signatures'],
            'another annotation' => [new PdfDictionary(['Subtype' => PdfName::create('FreeText')]), 'other'],
            'an old one again' => [PdfReference::create(7), 'other'],
        ];
    }

    /**
     * The attack: change the document, and sign it again so that it looks fine.
     *
     * @dataProvider provideChanges
     *
     * @param \Closure(IncrementalWriter): void $change
     */
    public function testSigningAgainDoesNotHideAChange(\Closure $change, string $expected = 'other'): void
    {
        $signed = self::signer(self::document(), 'Alice', self::field('First'))->sign();
        $writer = IncrementalWriter::fromString($signed);
        $change($writer);
        $changed = $writer->write();
        self::assertFalse(Signer::verifyContent($changed)['valid']);

        // Neither a stranger nor somebody who is trusted can make it valid.
        foreach (['Mallory', 'Bob', 'Alice'] as $name) {
            $result = Signer::verifyContent(
                self::signer($changed, $name, self::field('Second'))->sign(),
                [self::certificate('Alice'), self::certificate('Bob')],
            );
            self::assertFalse($result['valid'], $name);
            self::assertSame($name !== 'Mallory', $result['trusted']);
            self::assertSame([$expected, 'none'], array_column($result['signatures'], 'laterChanges'));
            self::assertSame(['First: The document was changed after this signature'], $result['errors']);
        }
    }

    /**
     * @return array<string, array{0: \Closure(IncrementalWriter): void, 1?: string}>
     */
    public static function provideChanges(): array
    {
        $set = static fn(int $number, string $key, PdfObject $value): \Closure
            => static function (IncrementalWriter $writer) use ($number, $key, $value): void {
                $reference = PdfReference::create($number);
                $writer->updateObject($reference, (clone $writer->getDictionary($reference))->set($key, $value));
            };
        $script = (new PdfDictionary())->set('S', PdfName::create('JavaScript'))->set('JS', PdfString::literal('1'));

        return [
            'page content' => [static function (IncrementalWriter $writer): void {
                $writer->updateObject(PdfReference::create(4), PdfStream::fromData('(Pay 9999) Tj'));
            }],
            'page size' => [$set(3, 'MediaBox', new PdfArray([
                PdfNumber::int(0), PdfNumber::int(0), PdfNumber::int(9), PdfNumber::int(9),
            ]))],
            'number of pages' => [$set(2, 'Count', PdfNumber::int(2))],
            'action in the catalog' => [$set(1, 'OpenAction', $script)],
            'form setting' => [$set(6, 'NeedAppearances', PdfBoolean::create(true))],
            'field value' => [$set(5, 'V', PdfString::literal('Mallory')), 'form-fields'],
            'field action' => [$set(5, 'AA', $script)],
            'annotation' => [static function (IncrementalWriter $writer): void {
                $page = clone $writer->getDictionary(PdfReference::create(3));
                $list = $page->get('Annots');
                self::assertInstanceOf(PdfArray::class, $list);
                $note = new PdfDictionary(['Type' => PdfName::create('Annot'), 'Subtype' => PdfName::create('FreeText')]);
                $page->set('Annots', new PdfArray([...$list->getValue(), $writer->addObject($note)]));
                $writer->updateObject(PdfReference::create(3), $page);
            }],
            'removed annotation' => [static function (IncrementalWriter $writer): void {
                $page = clone $writer->getDictionary(PdfReference::create(3));
                $list = $page->get('Annots');
                self::assertInstanceOf(PdfArray::class, $list);
                $page->set('Annots', new PdfArray(array_slice($list->getValue(), 1)));
                $writer->updateObject(PdfReference::create(3), $page);
            }],
            'field without signature' => [static function (IncrementalWriter $writer): void {
                $form = clone $writer->getDictionary(PdfReference::create(6));
                $list = $form->get('Fields');
                self::assertInstanceOf(PdfArray::class, $list);
                $field = new PdfDictionary(['FT' => PdfName::create('Tx'), 'T' => PdfString::literal('new')]);
                $form->set('Fields', new PdfArray([...$list->getValue(), $writer->addObject($field)]));
                $writer->updateObject(PdfReference::create(6), $form);
            }],
            'unused object' => [static function (IncrementalWriter $writer): void {
                $writer->addObject(PdfStream::fromData('unused'));
            }],
        ];
    }

    public function testFilledFormIsReportedAfterSigningAgain(): void
    {
        $signed = self::signer(self::document(), 'Alice', self::field('First'))->sign();
        $filled = (new FormFiller($signed))->setFieldValue('name', 'Mallory')->fill();

        $result = Signer::verifyContent(self::signer($filled, 'Bob', self::field('Second'))->sign());

        self::assertFalse($result['valid']);
        self::assertSame(['form-fields', 'none'], array_column($result['signatures'], 'laterChanges'));
    }

    /**
     * New signature fields may not bring anything but the signature.
     *
     * @dataProvider provideFieldEntries
     */
    public function testNewFieldHasOnlyKnownEntries(string $key, PdfObject $value, string $expected): void
    {
        $writer = IncrementalWriter::fromString(self::document());
        $field = self::addField($writer, [$key => $value]);
        $list = new PdfArray([PdfReference::create(5), $field]);
        foreach ([3 => 'Annots', 6 => 'Fields'] as $number => $name) {
            $reference = PdfReference::create($number);
            $writer->updateObject($reference, (clone $writer->getDictionary($reference))->set($name, $list));
        }

        self::assertSame($expected, self::compare(self::document(), $writer->write()));
    }

    /**
     * @return array<string, array{string, PdfObject, string}>
     */
    public static function provideFieldEntries(): array
    {
        $appearance = new PdfDictionary(['N' => new PdfDictionary(), 'R' => new PdfDictionary()]);

        return [
            'tool tip' => ['TU', PdfString::literal('Sign here'), 'signatures'],
            'action' => ['A', new PdfDictionary(['S' => PdfName::create('JavaScript')]), 'other'],
            'additional actions' => ['AA', new PdfDictionary(), 'other'],
            'children' => ['Kids', new PdfArray([PdfReference::create(5)]), 'other'],
            'other annotation' => ['Subtype', PdfName::create('FreeText'), 'other'],
            'appearance for the mouse pointer' => ['AP', $appearance, 'other'],
        ];
    }

    /**
     * @dataProvider provideEmptyFields
     *
     * @param array<int, string> $objects Objects to replace or add
     * @param array<int, array<string, PdfObject>> $changes Entries to set by object number
     */
    public function testOnlyEmptyFieldsMayBeSigned(array $objects, array $changes, string $expected): void
    {
        $document = PdfBuilder::withTable($objects + [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 6 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Annots [7 0 R] >>',
            5 => '<< /FT /Sig /T (Empty) /Kids [7 0 R] >>',
            6 => '<< /Fields [5 0 R] >>',
            7 => '<< /Type /Annot /Subtype /Widget /Parent 5 0 R /Rect [0 0 50 20] >>',
        ]);
        $writer = IncrementalWriter::fromString($document);
        $changes[5]['V'] = $writer->addObject(new PdfDictionary(['Type' => PdfName::create('Sig')]));
        foreach ($changes as $number => $entries) {
            $dictionary = clone $writer->getDictionary(PdfReference::create($number));
            foreach ($entries as $key => $value) {
                $dictionary->set($key, $value);
            }
            $writer->updateObject(PdfReference::create($number), $dictionary);
        }

        self::assertSame($expected, self::compare($document, $writer->write()));
    }

    /**
     * @return array<string, array{array<int, string>, array<int, array<string, PdfObject>>, string}>
     */
    public static function provideEmptyFields(): array
    {
        $signed = [5 => '<< /FT /Sig /T (Used) /Kids [7 0 R] /V 8 0 R >>', 8 => '<< /Type /Sig >>'];
        $large = new PdfArray(array_map(PdfNumber::int(...), [0, 0, 300, 300]));

        return [
            'signed' => [[], [], 'signatures'],
            'signed with an appearance' => [[], [7 => ['AP' => new PdfDictionary(['N' => new PdfDictionary()])]], 'signatures'],
            'signed before' => [$signed, [], 'other'],
            'renamed' => [[], [5 => ['T' => PdfString::literal('New')]], 'other'],
            'moved' => [[], [7 => ['Rect' => $large]], 'other'],
        ];
    }

    public function testFormMadeForTheSignatureHasOnlyKnownEntries(): void
    {
        $document = PdfBuilder::withTable(PdfBuilder::onePage());
        foreach (['DA' => 'signatures', 'XFA' => 'other'] as $key => $expected) {
            $writer = IncrementalWriter::fromString($document);
            $form = new PdfDictionary([
                'Fields' => new PdfArray([self::addField($writer)]),
                $key => PdfString::literal('x'),
            ]);
            $catalog = clone $writer->getDictionary($writer->getRootReference());
            $writer->updateObject($writer->getRootReference(), $catalog->set('AcroForm', $form));

            self::assertSame($expected, self::compare($document, $writer->write()), $key);
        }
    }

    public function testTooMuchWorkIsNotCalledHarmless(): void
    {
        $document = self::document();
        $current = self::signer($document)->sign();
        $comparer = new RevisionComparer($current, PdfParser::parseString($current), 0);

        self::assertSame('other', $comparer->compare(strlen($document)));
        self::assertTrue($comparer->isIncomplete());
        $comparer = new RevisionComparer($current, PdfParser::parseString($current));
        self::assertSame('signatures', $comparer->compare(strlen($document)));
        self::assertFalse($comparer->isIncomplete());
    }

    public function testChangeBetweenLaterSignaturesAffectsAllBefore(): void
    {
        $pdf = self::signer(self::document(), 'Alice', self::field('A'))->sign();
        $pdf = self::signer($pdf, 'Bob', self::field('B'))->sign();
        $writer = IncrementalWriter::fromString($pdf);
        $writer->updateObject(PdfReference::create(4), PdfStream::fromData('(Changed) Tj'));
        $pdf = self::signer($writer->write(), 'Carol', self::field('C'))->sign();

        $result = Signer::verifyContent($pdf);

        self::assertFalse($result['valid']);
        self::assertSame(['other', 'other', 'none'], array_column($result['signatures'], 'laterChanges'));
    }

    private static function document(): string
    {
        return PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 6 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Contents 4 0 R /Annots [5 0 R] >>',
            4 => PdfBuilder::stream('(Pay 10) Tj'),
            5 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /Rect [0 0 50 20] /P 3 0 R >>',
            6 => '<< /Fields [5 0 R] >>',
        ]);
    }

    /**
     * Add a signature field made by hand, without a real signature.
     *
     * @param array<string, PdfObject> $entries
     */
    private static function addField(IncrementalWriter $writer, array $entries = []): PdfReference
    {
        $value = $writer->addObject(new PdfDictionary(['Type' => PdfName::create('Sig')]));

        return $writer->addObject(new PdfDictionary($entries + [
            'Type' => PdfName::create('Annot'),
            'Subtype' => PdfName::create('Widget'),
            'FT' => PdfName::create('Sig'),
            'T' => PdfString::literal('Second'),
            'V' => $value,
        ]));
    }

    private static function compare(string $signed, string $current): string
    {
        return (new RevisionComparer($current, PdfParser::parseString($current)))->compare(strlen($signed));
    }
}
