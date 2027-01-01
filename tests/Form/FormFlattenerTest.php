<?php

declare(strict_types=1);

namespace PdfLib\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PdfLib\Document\PdfDocument;
use PdfLib\Exception\FormException;
use PdfLib\Extraction\TextExtractor;
use PdfLib\Font\TrueTypeFont;
use PdfLib\Form\FormFiller;
use PdfLib\Form\FormFlattener;
use PdfLib\Form\FormParser;
use PdfLib\Page\Page;
use PdfLib\Page\PageSize;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\PdfParser;
use PdfLib\Tests\Font\FontBuilder;
use PdfLib\Tests\Support\PdfBuilder;
use PdfLib\Tests\Support\QpdfAssertions;
use PdfLib\Tests\Support\TestOutput;

final class FormFlattenerTest extends TestCase
{
    use QpdfAssertions;

    private const WIDGET = '/Type /Annot /Subtype /Widget /FT /Tx /V (V) /AP << /N 11 0 R >>';

    /**
     * @param array<int, string> $objects Objects that replace or extend the form
     */
    private static function form(array $objects, bool $xrefStream = false): string
    {
        $objects += [
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm 5 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 300 300]'
                . ' /Resources << /Font << /F1 6 0 R >> >> >>',
            3 => '<< /Type /Page /Parent 2 0 R /Annots [10 0 R] /Contents 4 0 R >>',
            4 => PdfBuilder::stream('2 0 0 2 0 0 cm BT /F1 10 Tf 10 125 Td (PAGE BODY) Tj ET'),
            5 => '<< /Fields [10 0 R] /DA (/Helv 12 Tf 0 g) /DR << /Font << /Helv 6 0 R >> >> >>',
            6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            10 => '<< ' . self::WIDGET . ' /T (name) /Rect [20 20 220 60] /P 3 0 R >>',
            11 => PdfBuilder::stream(
                'BT /Helv 12 Tf 2 5 Td (FIELD VALUE) Tj ET',
                '/Type /XObject /Subtype /Form /BBox [0 0 100 20] /Resources << /Font << /Helv 6 0 R >> >>',
            ),
        ];

        return $xrefStream ? PdfBuilder::withStream($objects) : PdfBuilder::withTable($objects);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideForms(): iterable
    {
        yield 'xref table' => [self::form([])];
        yield 'xref stream' => [self::form([], true)];
        yield 'widget without page reference' => [
            self::form([10 => '<< ' . self::WIDGET . ' /T (name) /Rect [20 20 220 60] >>']),
        ];
        yield 'indirect contents array' => [self::form([
            3 => '<< /Type /Page /Parent 2 0 R /Annots [10 0 R] /Contents 12 0 R >>',
            12 => '[4 0 R]',
        ])];
        yield 'direct form dictionary' => [self::form([
            1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [10 0 R] >> >>',
        ])];
        yield 'appearance without resources' => [self::form([
            11 => PdfBuilder::stream('BT /Helv 12 Tf 2 5 Td (FIELD VALUE) Tj ET', '/BBox [0 0 100 20]'),
        ])];
    }

    #[DataProvider('provideForms')]
    public function testFieldBecomesPageContent(string $original): void
    {
        $output = FormFlattener::fromContent($original)->flattenAll()->getContent();

        $this->assertSame($original, substr($output, 0, strlen($original)));
        self::assertQpdfAccepts($output);
        $this->assertFalse(FormParser::fromString($output)->hasForm());

        $parser = PdfParser::parseString($output);
        $page = $parser->getPage(0);
        $this->assertNotNull($page);
        $this->assertFalse($page->has('Annots'));

        // The 100 x 20 appearance is scaled to the 200 x 40 rectangle.
        $content = $parser->getPageContent(0);
        $this->assertStringContainsString('q 2.000000 0 0 2.000000 20.0000 20.0000 cm /FlatField10 Do Q', $content);

        $text = $this->extractText($output);
        if ($text !== null) {
            $this->assertStringContainsString('PAGE BODY', $text);
            $this->assertStringContainsString('FIELD VALUE', $text);
        }
    }

    public function testAppearanceMatrixIsApplied(): void
    {
        $output = FormFlattener::fromContent(self::form([
            10 => '<< ' . self::WIDGET . ' /T (name) /Rect [20 20 60 220] /P 3 0 R >>',
            11 => PdfBuilder::stream('', '/Subtype /Form /BBox [0 0 100 20] /Matrix [0 1 -1 0 0 0] /Resources << >>'),
        ]))->getContent();

        $this->assertStringContainsString(
            'q 2.000000 0 0 2.000000 60.0000 20.0000 cm',
            PdfParser::parseString($output)->getPageContent(0),
        );
    }

    public function testOtherAnnotationsAndFieldsAreKept(): void
    {
        $widget = self::WIDGET . ' /Rect [20 20 120 40] /P 3 0 R';
        $original = self::form([
            3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Annots [10 0 R'
                . ' << /Type /Annot /Subtype /Link /Rect [0 0 9 9] >> 21 0 R 22 0 R] >>',
            5 => '<< /Fields [10 0 R 20 0 R] /CO [10 0 R 22 0 R] >>',
            20 => '<< /T (group) /Kids [21 0 R 22 0 R] >>',
            21 => "<< $widget /T (a) /Parent 20 0 R >>",
            22 => "<< $widget /T (b) /Parent 20 0 R >>",
        ]);

        $output = FormFlattener::fromContent($original)->flatten(['name', 'group'])->exclude(['group.b'])->getContent();

        $this->assertSame(['group.b'], FormParser::fromString($output)->getFieldNames());
        $parser = PdfParser::parseString($output);
        $annotations = $parser->getPage(0)?->get('Annots');
        $this->assertInstanceOf(PdfArray::class, $annotations);
        $this->assertCount(2, $annotations);
        $link = $annotations->get(0);
        $this->assertInstanceOf(PdfDictionary::class, $link);
        $this->assertSame('Link', $link->getSubtype());
        $group = $parser->getObject(20);
        $this->assertInstanceOf(PdfDictionary::class, $group);
        $kids = $group->get('Kids');
        $this->assertInstanceOf(PdfArray::class, $kids);
        $this->assertCount(1, $kids);
        $acroForm = $parser->getObject(5);
        $this->assertInstanceOf(PdfDictionary::class, $acroForm);
        $order = $acroForm->get('CO');
        $this->assertInstanceOf(PdfArray::class, $order);
        $this->assertCount(1, $order);
        self::assertQpdfAccepts($output);
    }

    public function testHiddenWidgetsAreRemovedButNotDrawn(): void
    {
        $output = FormFlattener::fromContent(self::form([
            10 => '<< ' . self::WIDGET . ' /F 2 /T (name) /Rect [20 20 120 40] /P 3 0 R >>',
        ]))->getContent();

        $this->assertStringNotContainsString('FlatField', $output);
        $this->assertFalse(PdfParser::parseString($output)->getPage(0)?->has('Annots'));
    }

    public function testFilledValueIsFlattened(): void
    {
        $filled = FormFiller::loadContent(self::form([]))->setFieldValue('name', 'NEW VALUE')->fill();
        $output = FormFlattener::fromContent($filled)->getContent();

        $text = $this->extractText($output);
        if ($text === null) {
            $this->markTestSkipped('pdftotext is not installed');
        }
        $this->assertStringContainsString('NEW VALUE', $text);
        $this->assertStringNotContainsString('FIELD VALUE', $text);
    }

    public function testMissingAppearanceIsDrawnOrReported(): void
    {
        $field = '<< /Type /Annot /Subtype /Widget /FT /Tx /T (name) /Rect [20 20 120 40] /V %s >>';

        $output = FormFlattener::fromContent(self::form([10 => sprintf($field, '(drawn)')]))->getContent();
        $this->assertStringContainsString('/FlatField10 Do', PdfParser::parseString($output)->getPageContent(0));

        $cyrillic = self::form([10 => sprintf($field, '<FEFF04160041>')]);
        $font = TrueTypeFont::fromString((new FontBuilder())->build());
        $output = FormFlattener::fromContent($cyrillic)->setFont($font)->getContent();
        $this->assertStringContainsString('ЖA', TextExtractor::fromString($output)->extractText(0));
        self::assertQpdfAccepts($output);

        $this->expectException(FormException::class);
        FormFlattener::fromContent($cyrillic)->getContent();
    }

    public function testListBoxIsDrawn(): void
    {
        $field = '<< /Type /Annot /Subtype /Widget /FT /Ch /Ff 2097152 /T (name) /Rect [20 20 120 80]'
            . ' /Opt [(one) [(2) (two)] (three)] %s >>';
        $flatten = static fn(string $value): string => FormFlattener::fromContent(
            self::form([10 => sprintf($field, $value)]),
        )->getContent();

        foreach (['', '/V (2)', '/V [(one) (2)]'] as $value) {
            $output = $flatten($value);
            $this->assertMatchesRegularExpression('/one\s+two\s+three/', TextExtractor::fromString($output)->extractText(0));
            self::assertQpdfAccepts($output);
        }

        $filled = FormFiller::loadContent(self::form([10 => sprintf($field, '')]))->setFieldValue('name', '2')->fill();
        $output = FormFlattener::fromContent($filled)->getContent();
        $this->assertStringContainsString('two', TextExtractor::fromString($output)->extractText(0));

        $this->expectException(FormException::class);
        $flatten('/V 3');
    }

    public function testXfaIsRemovedWithSomeOfTheFields(): void
    {
        $original = self::form([
            3 => '<< /Type /Page /Parent 2 0 R /Annots [10 0 R 12 0 R] /Contents 4 0 R >>',
            5 => '<< /Fields [10 0 R 12 0 R] /XFA (old) /DR << /Font << /Helv 6 0 R >> >> >>',
            12 => '<< ' . self::WIDGET . ' /T (other) /Rect [20 90 220 110] /P 3 0 R >>',
        ]);

        $output = FormFlattener::fromContent($original)->flatten(['name'])->getContent();

        $form = PdfParser::parseString($output)->getObject(5);
        $this->assertInstanceOf(PdfDictionary::class, $form);
        $this->assertSame('[12 0 R]', $form->get('Fields')?->toPdfString());
        $this->assertFalse($form->has('XFA'));
    }

    public function testUnknownFieldIsReported(): void
    {
        $this->expectException(FormException::class);
        FormFlattener::fromContent(self::form([]))->flatten(['nope'])->getContent();
    }

    public function testFormMadeByThisLibrary(): void
    {
        $page = new Page(PageSize::a4());
        $page->addText('Body', 50, 750);
        $document = PdfDocument::create()->addPageObject($page);
        $document->addTextField('text')->setPosition(50, 700)->setValue('hello');
        $document->addCheckbox('agree')->setPosition(50, 600)->setChecked();
        $output = FormFlattener::fromContent($document->render())->getContent();

        $this->assertFalse(FormParser::fromString($output)->hasForm());
        $this->assertSame(2, substr_count(PdfParser::parseString($output)->getPageContent(0), ' Do Q'));
        self::assertQpdfAccepts($output);
    }

    private function extractText(string $pdf): ?string
    {
        $path = TestOutput::directory('form-flattener') . '/' . bin2hex(random_bytes(8)) . '.pdf';
        file_put_contents($path, $pdf);
        exec('pdftotext ' . escapeshellarg($path) . ' - 2>&1', $output, $status);

        return $status === 127 ? null : implode("\n", $output);
    }
}
