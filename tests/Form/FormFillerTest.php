<?php

declare(strict_types=1);

namespace PdfLib\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PdfLib\Document\PdfDocument;
use PdfLib\Exception\FormException;
use PdfLib\Exception\PdfException;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Font\TrueTypeFont;
use PdfLib\Form\FormFiller;
use PdfLib\Form\FormFlattener;
use PdfLib\Form\FormParser;
use PdfLib\Page\Page;
use PdfLib\Page\PageSize;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Parser\Object\PdfStream;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Font\FontBuilder;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;

final class FormFillerTest extends TestCase
{
    use QpdfAssertions;

    private const WIDGET = '/Type /Annot /Subtype /Widget /Rect [20 20 120 40] /P 3 0 R';

    /**
     * @param array<int, string> $fields Objects from number 10 on
     */
    private static function form(array $fields, string $roots = '[10 0 R]', string $acroForm = '', bool $xrefStream = false): string
    {
        $annotations = implode(' ', array_map(static fn(int $number): string => "$number 0 R", array_keys($fields)));
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 5 0 R >>',
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << >> /Annots [$annotations] >>",
            5 => "<< /Fields $roots /DA (/Helv 12 Tf 0 0 1 rg) /DR << /Font << /Helv 6 0 R >> >> $acroForm >>",
            6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            7 => PdfBuilder::stream('', '/Type /XObject /Subtype /Form /BBox [0 0 1 1]'),
        ] + $fields + PdfBuilder::onePage();

        return $xrefStream ? PdfBuilder::withStream($objects) : PdfBuilder::withTable($objects);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideXrefKinds(): iterable
    {
        yield 'table' => [false];
        yield 'stream' => [true];
    }

    #[DataProvider('provideXrefKinds')]
    public function testFillsTextAndRedrawsIt(bool $xrefStream): void
    {
        $original = self::form(
            [10 => '<< ' . self::WIDGET . ' /FT /Tx /T (name) /V (OLD) /RV (OLD) /AP << /N 7 0 R >> >>'],
            xrefStream: $xrefStream,
        );

        $output = FormFiller::loadContent($original)->setFieldValue('name', 'New (value) é')->fill();

        $this->assertSame($original, substr($output, 0, strlen($original)));
        $this->assertSame(['name' => 'New (value) é'], FormFiller::loadContent($output)->getFieldValues());
        $field = $this->getField($output, 10);
        $this->assertFalse($field->has('RV'));
        $appearance = $this->getAppearance($output, $field);
        $this->assertStringContainsString('(New \(value\) \351) Tj', $appearance);
        $this->assertStringContainsString('/Helv 12.0000 Tf', $appearance);
        $this->assertStringContainsString('0 0 1 rg', $appearance);
        $this->assertFalse(FormParser::fromString($output)->getAcroForm()?->needsAppearances());
        self::assertQpdfAccepts($output);
    }

    public function testTextOutsideWinAnsiIsLeftToTheViewer(): void
    {
        $original = self::form([10 => '<< ' . self::WIDGET . ' /FT /Tx /T (name) /AP << /N 7 0 R >> >>']);
        $output = FormFiller::loadContent($original)->setFieldValue('name', '日本')->fill();

        $this->assertSame(['name' => '日本'], FormFiller::loadContent($output)->getFieldValues());
        $this->assertFalse($this->getField($output, 10)->has('AP'));
        $this->assertTrue(FormParser::fromString($output)->getAcroForm()?->needsAppearances());
        self::assertQpdfAccepts($output);
    }

    public function testDefaultAppearanceCannotInjectOperators(): void
    {
        $original = self::form([
            10 => '<< ' . self::WIDGET . ' /FT /Tx /T (name) /DA (/Helv 9 Tf 1 g ET Q /Evil Do BT) >>',
        ]);
        $output = FormFiller::loadContent($original)->setFieldValue('name', 'x')->fill();
        $appearance = $this->getAppearance($output, $this->getField($output, 10));

        $this->assertStringNotContainsString('Evil', $appearance);
        $this->assertStringContainsString('/Helv 9.0000 Tf', $appearance);
        $this->assertStringContainsString("1 g\n", $appearance);
    }

    public function testNestedNames(): void
    {
        $original = self::form([
            10 => '<< /T (x) /Kids [11 0 R] >>',
            11 => '<< /T (b) /Parent 10 0 R /FT /Tx /Kids [12 0 R] >>',
            12 => '<< ' . self::WIDGET . ' /T (c) /Parent 11 0 R >>',
            13 => '<< ' . self::WIDGET . ' /FT /Tx /T (b.c) >>',
        ], '[10 0 R 13 0 R]');

        $filler = FormFiller::loadContent($original);
        $this->assertSame(['x.b.c', 'b.c'], $filler->getFieldNames());

        $output = $filler->setFieldValue('x.b.c', 'deep')->fill();
        $this->assertSame(['x.b.c' => 'deep', 'b.c' => ''], FormFiller::loadContent($output)->getFieldValues());
    }

    public function testFieldWithSeveralWidgets(): void
    {
        $original = self::form([
            10 => '<< /FT /Tx /T (name) /Kids [11 0 R 12 0 R] >>',
            11 => '<< ' . self::WIDGET . ' /Parent 10 0 R >>',
            12 => '<< ' . self::WIDGET . ' /Parent 10 0 R >>',
        ]);
        $output = FormFiller::loadContent($original)->setFieldValue('name', 'twice')->fill();

        foreach ([11, 12] as $number) {
            $widget = $this->getField($output, $number);
            $this->assertFalse($widget->has('V'));
            $this->assertStringContainsString('(twice) Tj', $this->getAppearance($output, $widget));
        }
        $this->assertSame('twice', $this->getField($output, 10)->get('V')?->getValue());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideCheckboxValues(): iterable
    {
        yield 'true' => [true, 'Oui /X'];
        yield 'one' => [1, 'Oui /X'];
        yield 'numeric string' => ['1', 'Oui /X'];
        yield 'Yes' => ['Yes', 'Oui /X'];
        yield 'state name' => ['Oui /X', 'Oui /X'];
        yield 'false' => [false, 'Off'];
        yield 'null' => [null, 'Off'];
    }

    #[DataProvider('provideCheckboxValues')]
    public function testCheckbox(mixed $value, string $expected): void
    {
        $original = self::form([
            10 => '<< ' . self::WIDGET . ' /FT /Btn /T (c) /V /Off /AS /Off'
                . ' /AP << /N << /Off 7 0 R /Oui#20#2FX 7 0 R >> >> >>',
        ]);
        $output = FormFiller::loadContent($original)->setFieldValue('c', $value)->fill();

        $field = $this->getField($output, 10);
        $this->assertSame($expected, $field->get('V')?->getValue());
        $this->assertSame($expected, $field->get('AS')?->getValue());
        self::assertQpdfAccepts($output);
    }

    public function testRadioButtonsSwitchTheirWidgets(): void
    {
        $original = self::form([
            10 => '<< /FT /Btn /Ff 32768 /T (r) /V /A /Kids [11 0 R 12 0 R] >>',
            11 => '<< ' . self::WIDGET . ' /Parent 10 0 R /AS /A /AP << /N << /A 7 0 R /Off 7 0 R >> >> >>',
            12 => '<< ' . self::WIDGET . ' /Parent 10 0 R /AS /Off /AP << /N << /B#20C 7 0 R /Off 7 0 R >> >> >>',
        ]);
        $filler = FormFiller::loadContent($original);
        $this->assertSame(['r' => 'A'], $filler->getFieldValues());

        $output = $filler->setFieldValue('r', 'B C')->fill();

        $this->assertSame('B C', $this->getField($output, 10)->get('V')?->getValue());
        $this->assertFalse($this->getField($output, 10)->has('AS'));
        $this->assertSame('Off', $this->getField($output, 11)->get('AS')?->getValue());
        $this->assertSame('B C', $this->getField($output, 12)->get('AS')?->getValue());

        $this->expectException(FormException::class);
        $filler->setFieldValue('r', 'D')->fill();
    }

    public function testChoiceStoresExportValueAndShowsText(): void
    {
        $original = self::form([
            10 => '<< ' . self::WIDGET . ' /FT /Ch /Ff 131072 /T (country) /I [1]'
                . ' /Opt [[(us) (United States)] [(uk) (United Kingdom)]] >>',
        ]);

        foreach (['us', 'United States'] as $value) {
            $output = FormFiller::loadContent($original)->setFieldValue('country', $value)->fill();
            $field = $this->getField($output, 10);
            $this->assertSame('us', $field->get('V')?->getValue());
            $this->assertFalse($field->has('I'));
            $this->assertStringContainsString('(United States) Tj', $this->getAppearance($output, $field));
        }

        $this->expectException(FormException::class);
        FormFiller::loadContent($original)->setFieldValue('country', 'fr')->fill();
    }

    public function testListBoxWithMultipleSelection(): void
    {
        $original = self::form([
            10 => '<< ' . self::WIDGET . ' /FT /Ch /Ff 2097152 /T (list) /Opt [(a) (b) (c)] >>',
        ]);
        $output = FormFiller::loadContent($original)->setFieldValue('list', ['c', 'a'])->fill();

        $this->assertSame(['list' => ['c', 'a']], FormFiller::loadContent($output)->getFieldValues());
        $indexes = $this->getField($output, 10)->get('I');
        $this->assertInstanceOf(PdfArray::class, $indexes);
        $this->assertSame([0, 2], $indexes->toArray());
        $this->assertFalse($this->getField($output, 5)->has('NeedAppearances'));
        $appearance = $this->getAppearance($output, $this->getField($output, 10));
        $this->assertSame(1, preg_match_all('/\(a\) Tj/', $appearance));
        $this->assertSame(1, preg_match_all('/\(c\) Tj/', $appearance) ?: preg_match_all('/\(b\) Tj/', $appearance));
        // The first line is selected.
        $this->assertSame(1, substr_count($appearance, "rg\n1.0000 "));
        self::assertQpdfAccepts($output);
    }

    public function testListBoxShowsTheSelectedOption(): void
    {
        $options = implode(' ', array_map(static fn(int $i): string => "[(v$i) (Option $i)]", range(1, 50)));
        $original = self::form([
            10 => '<< ' . self::WIDGET . " /FT /Ch /TI 2 /T (list) /Opt [$options] >>",
        ]);

        $appearance = function (?string $value) use ($original): string {
            $output = FormFiller::loadContent($original)->setFieldValue('list', $value)->fill();

            return $this->getAppearance($output, $this->getField($output, 10));
        };

        $this->assertStringContainsString('(Option 3) Tj', $appearance(null));
        $this->assertStringNotContainsString('0.6 0.75686 0.8549 rg', $appearance(null));
        $this->assertStringContainsString('(Option 30) Tj', $appearance('v30'));
        $this->assertStringContainsString('0.6 0.75686 0.8549 rg', $appearance('v30'));
        $this->assertStringNotContainsString('(Option 1) Tj', $appearance('v30'));
        $this->assertStringContainsString('(Option 50) Tj', $appearance('v50'));
    }

    public function testFontForOtherCharacters(): void
    {
        $original = self::form([
            10 => '<< ' . self::WIDGET . ' /FT /Tx /T (text) >>',
            11 => '<< ' . self::WIDGET . ' /FT /Ch /T (list) /Opt [(A) [(z) <FEFF0416>]] >>',
            12 => '<< ' . self::WIDGET . ' /FT /Tx /T (latin) >>',
        ], '[10 0 R 11 0 R 12 0 R]');
        $font = TrueTypeFont::fromString((new FontBuilder())->build());
        $filler = FormFiller::loadContent($original)->setFont($font)
            ->setFieldValues(['text' => 'ЖA', 'list' => 'z', 'latin' => 'Latin']);
        $output = $filler->fill();

        $this->assertSame(['text' => 'ЖA', 'list' => 'z', 'latin' => 'Latin'], FormFiller::loadContent($output)->getFieldValues());
        $this->assertFalse($this->getField($output, 5)->has('NeedAppearances'));
        $this->assertStringContainsString('<00060002> Tj', $this->getAppearance($output, $this->getField($output, 10)));
        $this->assertStringContainsString('<0006> Tj', $this->getAppearance($output, $this->getField($output, 11)));
        $this->assertStringContainsString('(Latin) Tj', $this->getAppearance($output, $this->getField($output, 12)));
        $this->assertSame(1, substr_count($output, '/FontFile2'), 'One font for all fields');
        self::assertQpdfAccepts($output);

        $flat = FormFlattener::fromContent($output)->getContent();
        $this->assertStringContainsString('ЖA', TextExtractor::fromString($flat)->extractText(0));
        $this->assertSame($output, $filler->fill(), 'Filling again gives the same');

        // A character that this font does not have either is left to the viewer.
        $output = FormFiller::loadContent($original)->setFont($font)->setFieldValue('text', '山')->fill();
        $this->assertTrue($this->getField($output, 5)->has('NeedAppearances'));
        $this->assertStringNotContainsString('/FontFile2', $output);
    }

    public function testNullRemovesTheValue(): void
    {
        $original = self::form([10 => '<< ' . self::WIDGET . ' /FT /Tx /T (n) /V (SECRET) >>']);
        $output = FormFiller::loadContent($original)->resetAllFields()->fill();

        $this->assertFalse($this->getField($output, 10)->has('V'));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideInvalidValues(): iterable
    {
        yield 'unknown field' => ['missing', 'x'];
        yield 'too long' => ['n', '1234'];
        yield 'array for text' => ['n', ['x']];
        yield 'invalid UTF-8' => ['n', "\xFF"];
    }

    #[DataProvider('provideInvalidValues')]
    public function testInvalidValuesAreReported(string $name, mixed $value): void
    {
        $original = self::form([10 => '<< ' . self::WIDGET . ' /FT /Tx /T (n) /MaxLen 3 >>']);

        $this->expectException(FormException::class);
        FormFiller::loadContent($original)->setFieldValue($name, $value)->fill();
    }

    public function testXfaIsRemoved(): void
    {
        $original = self::form([10 => '<< ' . self::WIDGET . ' /FT /Tx /T (n) >>'], acroForm: '/XFA (data)');
        $output = FormFiller::loadContent($original)->setFieldValue('n', 'x')->fill();

        $acroForm = PdfParser::parseString($output)->getObject(5);
        $this->assertInstanceOf(PdfDictionary::class, $acroForm);
        $this->assertFalse($acroForm->has('XFA'));
        $this->assertTrue($acroForm->has('DR'));
    }

    public function testEncryptedFormIsRefused(): void
    {
        $original = str_replace(
            '/Root 1 0 R',
            '/Root 1 0 R /ID [<00> <00>] /Encrypt << /Filter /Standard /V 1 /R 2 /O (o) /U (u) /P -4 >>',
            self::form([10 => '<< ' . self::WIDGET . ' /FT /Tx /T (n) >>']),
        );

        $this->expectException(PdfException::class);
        FormFiller::loadContent($original)->setFieldValue('n', 'x')->fill();
    }

    public function testCyclicFieldsEnd(): void
    {
        $fields = [
            10 => '<< /T (a) /FT /Tx /Kids [10 0 R 11 0 R] >>',
            11 => '<< /T (b) /Parent 11 0 R /Kids [10 0 R 12 0 R] >>',
            12 => '<< ' . self::WIDGET . ' /T (c) /Parent 12 0 R >>',
        ];

        $filler = FormFiller::loadContent(self::form($fields));
        $this->assertSame(['a.b.c'], $filler->getFieldNames());
        $this->assertNotSame('', $filler->setFieldValue('a.b.c', 'x')->fill());
    }

    public function testFormsMadeByThisLibrary(): void
    {
        $page = new Page(PageSize::a4());
        $page->addText('Body', 50, 750);
        $document = PdfDocument::create()->addPageObject($page);
        $document->addTextField('text')->setPosition(50, 700)->setFont('Times-Roman', 12)->setValue('é');
        $document->addCheckbox('agree')->setPosition(50, 600);
        $document->addRadioGroup('size')->addOption('1', 50, 500)->addOption('2', 80, 500)->setSelectedValue('2');
        $original = $document->render();
        self::assertQpdfAccepts($original);

        $filler = FormFiller::loadContent($original);
        $this->assertSame(['text' => 'é', 'agree' => false, 'size' => '2'], $filler->getFieldValues());

        $output = $filler->setFieldValues(['text' => 'new', 'agree' => true, 'size' => '1'])->fill();
        $this->assertSame(
            ['text' => 'new', 'agree' => true, 'size' => '1'],
            FormFiller::loadContent($output)->getFieldValues(),
        );
        $this->assertFalse(FormParser::fromString($output)->getAcroForm()?->needsAppearances());
        self::assertQpdfAccepts($output);
    }

    public function testFieldPageIsFound(): void
    {
        $original = PdfBuilder::withTable([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [10 0 R] >> >>',
            2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 /MediaBox [0 0 9 9] >>',
            3 => '<< /Type /Page /Parent 2 0 R >>',
            4 => '<< /Type /Page /Parent 2 0 R /Annots [10 0 R] >>',
            10 => '<< /FT /Tx /T (n) /Rect [0 0 9 9] >>',
        ]);

        $this->assertSame(2, FormParser::fromString($original)->getField('n')?->getPage());
    }

    private function getField(string $pdf, int $number): PdfDictionary
    {
        $field = PdfParser::parseString($pdf)->getObject($number);
        $this->assertInstanceOf(PdfDictionary::class, $field);

        return $field;
    }

    private function getAppearance(string $pdf, PdfDictionary $widget): string
    {
        $parser = PdfParser::parseString($pdf);
        $appearance = $widget->get('AP');
        $this->assertInstanceOf(PdfDictionary::class, $appearance);
        $reference = $appearance->get('N');
        $this->assertInstanceOf(PdfReference::class, $reference);
        $stream = $parser->resolveReference($reference);
        $this->assertInstanceOf(PdfStream::class, $stream);

        return $parser->decodeStream($stream);
    }
}
