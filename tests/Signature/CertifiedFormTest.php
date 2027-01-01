<?php

declare(strict_types=1);

namespace PdfLib\Tests\Signature;

use PdfLib\Archive\XmpMetadata;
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
use PdfLib\Security\Signature\SignatureField;
use PdfLib\Security\Signature\Signer;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Writer\IncrementalWriter;

/**
 * A certification can allow people to fill the form, but nothing that only looks like it.
 */
final class CertifiedFormTest extends SigningTestCase
{
    private const VALUES = ['name' => 'Dewi', 'country' => 'ID', 'agree' => true, 'size' => 'L'];

    /**
     * @dataProvider provideLevels
     */
    public function testFormIsFilled(int $level, string $changes, ?bool $isPermitted, bool $isValid): void
    {
        foreach (self::VALUES as $name => $value) {
            $filled = (new FormFiller(self::certify($level)))->setFieldValue($name, $value)->fill();
            $result = Signer::verifyContent($filled);

            self::assertSame($isValid, $result['valid'], $name);
            self::assertSame($isValid, $result['errors'] === [], $name);
            self::assertTrue($result['signatures'][0]['intact'], $name);
            self::assertSame($changes, $result['signatures'][0]['laterChanges'], $name);
            self::assertSame($isPermitted, $result['signatures'][0]['changesPermitted'], $name);
        }
    }

    /**
     * @return array<string, array{int, string, bool|null, bool}>
     */
    public static function provideLevels(): array
    {
        return [
            'ordinary signature' => [SignatureField::TYPE_APPROVAL, 'form-fields', null, false],
            'no changes' => [SignatureField::TYPE_CERTIFY_NO_CHANGES, 'form-fields', false, false],
            'form filling' => [SignatureField::TYPE_CERTIFY_FORM_FILL, 'form-fields', true, true],
            'annotations' => [SignatureField::TYPE_CERTIFY_ANNOTATE, 'form-fields', true, true],
        ];
    }

    public function testFilledSeveralTimesAndSigned(): void
    {
        $pdf = (new FormFiller(self::certify()))->setFieldValues(self::VALUES)->fill();
        $pdf = (new FormFiller($pdf))->setFieldValue('name', 'Budi')->setFieldValue('agree', false)->fill();
        $pdf = self::signer($pdf, 'Bob', self::field('Second'))->sign();

        $result = Signer::verifyContent($pdf);

        self::assertSame([], $result['errors']);
        self::assertTrue($result['valid']);
        self::assertSame(['form-fields', 'none'], array_column($result['signatures'], 'laterChanges'));

        // Bob approved the values, so they may not change any more.
        $result = Signer::verifyContent((new FormFiller($pdf))->setFieldValue('name', 'Mallory')->fill());
        self::assertFalse($result['valid']);
        self::assertSame(['Second: The document was changed after this signature'], $result['errors']);
    }

    /**
     * @dataProvider provideOtherChanges
     *
     * @param array<int, array<string, PdfObject|null>> $changes Entries to set or remove by object number
     */
    public function testOnlyValuesMayChange(array $changes): void
    {
        $result = Signer::verifyContent(self::change(self::certify(), $changes));

        self::assertFalse($result['valid']);
        self::assertSame(['other'], array_column($result['signatures'], 'laterChanges'));
    }

    /**
     * @return array<string, array{array<int, array<string, PdfObject|null>>}>
     */
    public static function provideOtherChanges(): array
    {
        $value = PdfString::literal('New');
        $picture = PdfStream::fromData('0 0 m');
        $script = (new PdfDictionary())->set('S', PdfName::create('JavaScript'))->set('JS', PdfString::literal('1'));
        $large = new PdfArray(array_map(PdfNumber::int(...), [0, 0, 300, 300]));

        return [
            'moved' => [[5 => ['V' => $value, 'Rect' => $large]]],
            'action' => [[5 => ['V' => $value, 'AA' => $script]]],
            'renamed' => [[5 => ['V' => $value, 'T' => PdfString::literal('other')]]],
            'flags' => [[5 => ['V' => $value, 'F' => PdfNumber::int(2)]]],
            'rich text' => [[5 => ['V' => $value, 'RV' => PdfString::literal('<body>Other</body>')]]],
            'value of a wrong type' => [[5 => ['V' => $script]]],
            'list with a wrong type' => [[7 => ['V' => new PdfArray([$value, $script])]]],
            'appearance for the mouse pointer' => [[5 => ['AP' => new PdfDictionary(['N' => $picture, 'R' => $picture])]]],
            'appearance without picture' => [[5 => ['AP' => new PdfDictionary(['N' => new PdfDictionary()])]]],
            'picture of a check box' => [[8 => ['AP' => new PdfDictionary(['N' => $picture])]]],
            'unknown state of a check box' => [[8 => ['AS' => PdfName::create('Maybe')]]],
            'text in a check box' => [[8 => ['V' => $value]]],
            'read-only field' => [[12 => ['V' => $value]]],
            'inherited read-only flag' => [[14 => ['V' => $value]]],
            'push button' => [[15 => ['V' => PdfName::create('On')]]],
            'form setting' => [[5 => ['V' => $value], 6 => ['NeedAppearances' => PdfBoolean::create(true)]]],
            'page' => [[5 => ['V' => $value], 3 => ['MediaBox' => $large]]],
            'catalog' => [[5 => ['V' => $value], 1 => ['OpenAction' => $script]]],
        ];
    }

    public function testUnusedObjectIsNotHiddenByAFilledField(): void
    {
        $writer = IncrementalWriter::fromString((new FormFiller(self::certify()))->setFieldValue('name', 'Dewi')->fill());
        $writer->addObject(PdfStream::fromData('unused'));

        $result = Signer::verifyContent($writer->write());

        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
    }

    public function testRichTextMayBeRemoved(): void
    {
        $result = Signer::verifyContent(self::change(
            self::certify(),
            [16 => ['V' => PdfString::literal('New'), 'RV' => null]],
        ));

        self::assertSame([], $result['errors']);
        self::assertTrue($result['valid']);
    }

    public function testCertificationThatLocksFields(): void
    {
        $document = self::change(self::document(), [17 => ['Lock' => new PdfDictionary([
            'Type' => PdfName::create('SigFieldLock'),
            'Action' => PdfName::create('All'),
        ])]]);
        $certified = self::signer($document, 'Alice', SignatureField::create('Empty')->asCertifyFormFill())->sign();
        self::assertTrue(Signer::verifyContent($certified)['valid']);

        $result = Signer::verifyContent((new FormFiller($certified))->setFieldValue('name', 'Dewi')->fill());

        self::assertFalse($result['valid']);
        self::assertSame('form-fields', $result['signatures'][0]['laterChanges']);
        self::assertNull($result['signatures'][0]['changesPermitted']);
    }

    /**
     * Other programs update the dates and the metadata when they save a filled form.
     *
     * @dataProvider provideMetadata
     *
     * @param array<string, string> $info
     */
    public function testMetadataMayOnlyBeUpdated(array $info, ?string $xmp, bool $isValid): void
    {
        $changes = [
            5 => ['V' => PdfString::literal('New')],
            20 => array_map(PdfString::literal(...), $info),
        ];
        $once = self::change(self::certify(), $changes, $xmp);

        self::assertSame($isValid, Signer::verifyContent($once)['valid']);
        if ($isValid && $xmp !== null) {
            $later = str_replace('2027-01-01', '2027-02-02', $xmp);
            self::assertTrue(Signer::verifyContent(self::change($once, [], $later))['valid']);
            $other = str_replace('Contract', 'Invoice', $xmp);
            self::assertFalse(Signer::verifyContent(self::change($once, [], $other))['valid']);
            self::assertTrue(XmpMetadata::isUpdate($xmp, $later, []));
            self::assertFalse(XmpMetadata::isUpdate($xmp, $other, []));
            self::assertFalse(XmpMetadata::isUpdate($xmp, self::xmp(''), []));
        }
    }

    /**
     * @return array<string, array{array<string, string>, string|null, bool}>
     */
    public static function provideMetadata(): array
    {
        $title = '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Contract</rdf:li></rdf:Alt></dc:title>';
        $dates = '<xmp:ModifyDate>2027-01-01T10:00:00Z</xmp:ModifyDate><xmpMM:DocumentID>uuid:1</xmpMM:DocumentID>';

        return [
            'date of the change' => [['ModDate' => "D:20270101170000+07'00'"], null, true],
            'creation date written differently' => [['CreationDate' => 'D:20260101000000Z'], null, true],
            'other creation date' => [['CreationDate' => 'D:20250101000000Z'], null, false],
            'other title' => [['Title' => 'Invoice'], null, false],
            'new entry' => [['Author' => 'Mallory'], null, false],
            'XMP with the same title' => [[], self::xmp($title . $dates), true],
            'XMP with another title' => [[], self::xmp(str_replace('Contract', 'Invoice', $title)), false],
            'XMP with an unknown author' => [[], self::xmp("$title<dc:creator>Mallory</dc:creator>"), false],
            'XMP with a claim' => [[], self::xmp("$title<pdfaid:part>2</pdfaid:part>"), false],
            'XMP with two titles' => [[], self::xmp($title . $title), false],
            'XMP that is damaged' => [[], '<x', false],
        ];
    }

    public function testOrderOfEntriesDoesNotMatter(): void
    {
        $writer = IncrementalWriter::fromString(self::certify());
        $field = (clone $writer->getDictionary(PdfReference::create(5)))->set('V', PdfString::literal('New'));
        $writer->updateObject(PdfReference::create(5), new PdfDictionary(array_reverse($field->getValue())));

        self::assertTrue(Signer::verifyContent($writer->write())['valid']);
    }

    /**
     * Some readers use the first of two entries with the same name, others the last.
     */
    public function testRepeatedEntriesAreRefused(): void
    {
        $signed = self::certify();
        $writer = IncrementalWriter::fromString($signed);
        $field = (clone $writer->getDictionary(PdfReference::create(5)))->set('V', PdfString::literal('New'));
        $large = new PdfArray(array_map(PdfNumber::int(...), [0, 0, 300, 300]));
        $writer->updateObject(PdfReference::create(5), new PdfDictionary(['Zzzz' => $large] + $field->getValue()));
        $pdf = $writer->write();

        $result = Signer::verifyContent(str_replace('/Zzzz', '/Rect', $pdf));
        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);

        $filled = (new FormFiller($signed))->setFieldValue('name', 'New')->fill();
        $position = (int) strrpos($filled, '/Root');
        $result = Signer::verifyContent(substr_replace($filled, '/Root 2 0 R ', $position, 0));
        self::assertFalse($result['valid']);
        self::assertSame('other', $result['signatures'][0]['laterChanges']);
    }

    private static function xmp(string $properties): string
    {
        return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . ' xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/"'
            . ' xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/">' . $properties
            . '</rdf:Description></rdf:RDF></x:xmpmeta>';
    }

    private static function certify(int $level = SignatureField::TYPE_CERTIFY_FORM_FILL): string
    {
        return self::signer(self::document(), 'Alice', self::field('First')->setSignatureType($level))->sign();
    }

    /**
     * @param array<int, array<string, PdfObject|null>> $changes
     */
    private static function change(string $pdf, array $changes, ?string $xmp = null): string
    {
        $writer = IncrementalWriter::fromString($pdf);
        if ($xmp !== null) {
            $root = $writer->getRootReference();
            $catalog = clone $writer->getDictionary($root);
            $stream = PdfStream::fromData($xmp, new PdfDictionary([
                'Type' => PdfName::create('Metadata'),
                'Subtype' => PdfName::create('XML'),
            ]));
            $previous = $catalog->get('Metadata');
            if ($previous instanceof PdfReference) {
                $writer->updateObject($previous, $stream);
            } else {
                $writer->updateObject($root, $catalog->set('Metadata', $writer->addObject($stream)));
            }
        }
        foreach ($changes as $number => $entries) {
            $reference = PdfReference::create($number);
            $dictionary = clone $writer->getDictionary($reference);
            foreach ($entries as $key => $value) {
                if ($value instanceof PdfDictionary && $value->get('N') instanceof PdfStream) {
                    $value = new PdfDictionary(array_map($writer->addObject(...), $value->getValue()));
                }
                $value === null ? $dictionary->remove($key) : $dictionary->set($key, $value);
            }
            $writer->updateObject($reference, $dictionary);
        }

        return $writer->write();
    }

    private static function document(): string
    {
        $widget = '/Type /Annot /Subtype /Widget /P 3 0 R /DA (/Helv 9 Tf) /Rect';
        $picture = PdfBuilder::stream('0 0 m', '/Type /XObject /Subtype /Form /BBox [0 0 9 9]');

        return PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 6 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 400] /Contents 4 0 R '
                . '/Annots [5 0 R 7 0 R 8 0 R 10 0 R 11 0 R 12 0 R 14 0 R 15 0 R 16 0 R 17 0 R] >>',
            4 => PdfBuilder::stream('(Pay 10) Tj'),
            5 => "<< $widget [0 200 90 220] /FT /Tx /T (name) >>",
            6 => '<< /Fields [5 0 R 7 0 R 8 0 R 9 0 R 12 0 R 13 0 R 15 0 R 16 0 R 17 0 R] '
                . '/DR << /Font << /Helv 18 0 R >> >> >>',
            7 => "<< $widget [0 230 90 250] /FT /Ch /Ff 131072 /T (country) /Opt [[(ID) (Indonesia)] [(US) (America)]] >>",
            8 => "<< $widget [0 260 9 269] /FT /Btn /T (agree) /AS /Off /AP << /N << /Yes 19 0 R /Off 19 0 R >> >> >>",
            9 => '<< /FT /Btn /Ff 32768 /T (size) /Kids [10 0 R 11 0 R] >>',
            10 => "<< $widget [0 280 9 289] /Parent 9 0 R /AS /Off /AP << /N << /S 19 0 R /Off 19 0 R >> >> >>",
            11 => "<< $widget [20 280 29 289] /Parent 9 0 R /AS /Off /AP << /N << /L 19 0 R /Off 19 0 R >> >> >>",
            12 => "<< $widget [0 300 90 310] /FT /Tx /Ff 1 /T (total) >>",
            13 => '<< /FT /Tx /Ff 1 /T (group) /Kids [14 0 R] >>',
            14 => "<< $widget [0 320 90 330] /Parent 13 0 R /T (child) >>",
            15 => "<< $widget [0 340 90 350] /FT /Btn /Ff 65536 /T (button) >>",
            16 => "<< $widget [0 360 90 370] /FT /Tx /T (rich) /RV (<body>Old</body>) >>",
            17 => "<< $widget [0 380 90 390] /FT /Sig /T (Empty) >>",
            18 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            19 => $picture,
            20 => "<< /Title (Contract) /CreationDate (D:20260101000000+00'00') >>",
        ], '/Info 20 0 R');
    }
}
