<?php

declare(strict_types=1);

namespace PdfLib\Tests\Form;

use PHPUnit\Framework\TestCase;
use PdfLib\Form\Action\JavaScriptAction;
use PdfLib\Form\CheckboxField;
use PdfLib\Form\DropdownField;
use PdfLib\Form\FormWriter;
use PdfLib\Form\TextField;
use PdfLib\Form\TextString;
use PdfLib\Parser\Object\PdfArray;
use PdfLib\Parser\Object\PdfBoolean;
use PdfLib\Parser\Object\PdfDictionary;
use PdfLib\Parser\Object\PdfReference;
use PdfLib\Writer\PdfWriter;

final class FormWriterTest extends TestCase
{
    public function testAppearancesDoNotDependOnLocale(): void
    {
        $previous = setlocale(LC_NUMERIC, '0');
        if (setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'fr_FR.UTF-8') === false) {
            $this->markTestSkipped('No locale with a decimal comma is installed');
        }

        try {
            $content = TextField::create('t')->setValue('x')->setBorderColor(0.5, 0.5, 0.5)->generateAppearance();
            $content .= CheckboxField::create('c')->setChecked()->generateAppearance();
        } finally {
            setlocale(LC_NUMERIC, (string) $previous);
        }

        $this->assertStringNotContainsString(',', $content);
        $this->assertStringContainsString('0.500 0.500 0.500 RG', $content);
    }

    public function testAppearanceUsesWinAnsiEncoding(): void
    {
        $content = TextField::create('t')->setValue('é (€)')->generateAppearance();

        $this->assertStringContainsString("(\xE9 \\(\x80\\)) Tj", $content);
    }

    public function testMultilineTextIsShownLineByLine(): void
    {
        $content = TextField::create('t')->setMultiline()->setValue("one\ntwo")->generateAppearance();

        $this->assertMatchesRegularExpression('/\(one\) Tj 0 -\d+\.\d+ Td \(two\) Tj/', $content);
    }

    public function testTextWithoutGlyphsIsLeftToTheViewer(): void
    {
        $writer = new PdfWriter();
        $form = (new FormWriter($writer))->addField(TextField::create('t')->setValue('日本'));
        $acroForm = $this->dictionary($writer, $form->buildAcroForm());

        $flag = $acroForm->get('NeedAppearances');
        $this->assertInstanceOf(PdfBoolean::class, $flag);
        $this->assertTrue($flag->getValue());
        $field = $this->dictionary($writer, $form->getFieldRefs()[0]);
        $this->assertFalse($field->has('AP'));
        $this->assertSame(TextString::encode('日本')->getValue(), $field->get('V')?->getValue());
    }

    public function testCheckboxHasAnAppearanceForEachState(): void
    {
        $writer = new PdfWriter();
        $form = (new FormWriter($writer))->addField(CheckboxField::create('c')->setExportValue('1'));
        $form->buildAcroForm();

        $appearance = $this->dictionary($writer, $form->getFieldRefs()[0])->get('AP');
        $this->assertInstanceOf(PdfDictionary::class, $appearance);
        $states = $appearance->get('N');
        $this->assertInstanceOf(PdfDictionary::class, $states);
        $this->assertSame(['1', 'Off'], array_map(strval(...), $states->getKeys()));
    }

    public function testFieldFontIsAResource(): void
    {
        $writer = new PdfWriter();
        $form = (new FormWriter($writer))->addField(TextField::create('t')->setFont('Times-Roman', 9)->setValue('x'));
        $resources = $this->dictionary($writer, $form->buildAcroForm())->get('DR');
        $this->assertInstanceOf(PdfDictionary::class, $resources);
        $fonts = $resources->get('Font');
        $this->assertInstanceOf(PdfDictionary::class, $fonts);

        $this->assertSame('Times-Roman', $this->dictionary($writer, $fonts->get('Times-Roman'))->get('BaseFont')?->getValue());
    }

    public function testOptionsAndScriptsAreTextStrings(): void
    {
        $options = DropdownField::create('d')->addOption('é')->toWidgetDictionary()->get('Opt');
        $this->assertInstanceOf(PdfArray::class, $options);
        $this->assertSame("\xFE\xFF\x00\xE9", $options->get(0)?->getValue());

        $script = JavaScriptAction::create('app.alert("é")')->toDictionary()->get('JS')?->getValue();
        $this->assertIsString($script);
        $this->assertSame('app.alert("é")', TextString::decode($script));
    }

    private function dictionary(PdfWriter $writer, mixed $reference): PdfDictionary
    {
        $this->assertInstanceOf(PdfReference::class, $reference);
        $object = $writer->getObject($reference->getObjectNumber());
        $this->assertInstanceOf(PdfDictionary::class, $object);

        return $object;
    }
}
