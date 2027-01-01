<?php

declare(strict_types=1);

namespace PdfLib\Tests\Form;

use PHPUnit\Framework\TestCase;
use PdfLib\Form\Action\JavaScriptAction;
use PdfLib\Form\Action\Action;
use PdfLib\Form\Action\DocumentActions;

class JavaScriptActionTest extends TestCase
{
    public function testCreate(): void
    {
        $action = JavaScriptAction::create('app.alert("Hello!");');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertSame('app.alert("Hello!");', $action->getScript());
    }

    public function testGetType(): void
    {
        $action = JavaScriptAction::create('');

        $this->assertSame(Action::TYPE_JAVASCRIPT, $action->getType());
    }

    public function testSetScript(): void
    {
        $action = JavaScriptAction::create('initial');
        $action->setScript('updated');

        $this->assertSame('updated', $action->getScript());
    }

    public function testToDictionary(): void
    {
        $action = JavaScriptAction::create('console.log("test");');
        $dict = $action->toDictionary();

        $this->assertSame('Action', $dict->get('Type')->getValue());
        $this->assertSame('JavaScript', $dict->get('S')->getValue());
        $this->assertTrue($dict->has('JS'));
    }

    public function testToArray(): void
    {
        $action = JavaScriptAction::create('myScript()');
        $array = $action->toArray();

        $this->assertSame('JavaScript', $array['type']);
        $this->assertSame('myScript()', $array['script']);
    }

    public function testSetNext(): void
    {
        $action1 = JavaScriptAction::create('first()');
        $action2 = JavaScriptAction::create('second()');

        $action1->setNext($action2);

        $this->assertTrue($action1->hasNext());
        $this->assertSame($action2, $action1->getNext());
    }

    public function testNextInDictionary(): void
    {
        $action1 = JavaScriptAction::create('first()');
        $action2 = JavaScriptAction::create('second()');
        $action1->setNext($action2);

        $dict = $action1->toDictionary();

        $this->assertTrue($dict->has('Next'));
    }

    // Pre-built Validation Tests

    public function testValidateInteger(): void
    {
        $action = JavaScriptAction::validateInteger();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('event', $action->getScript());
    }

    public function testValidateNumber(): void
    {
        $action = JavaScriptAction::validateNumber(2);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('decimalPlaces', $script);
    }

    public function testValidatePhone(): void
    {
        $action = JavaScriptAction::validatePhone();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('phone', strtolower($action->getScript()));
    }

    public function testValidateAlphanumeric(): void
    {
        $action = JavaScriptAction::validateAlphanumeric();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('a-zA-Z0-9', $action->getScript());
    }

    public function testValidateLettersOnly(): void
    {
        $action = JavaScriptAction::validateLettersOnly();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('a-zA-Z', $action->getScript());
    }

    public function testValidateEmail(): void
    {
        $action = JavaScriptAction::validateEmail();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('email', strtolower($action->getScript()));
    }

    public function testValidateRange(): void
    {
        $action = JavaScriptAction::validateRange(0, 100);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('0', $script);
        $this->assertStringContainsString('100', $script);
    }

    public function testValidateMinLength(): void
    {
        $action = JavaScriptAction::validateMinLength(5);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('5', $action->getScript());
    }

    public function testValidateMaxLength(): void
    {
        $action = JavaScriptAction::validateMaxLength(50);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('50', $action->getScript());
    }

    public function testValidatePattern(): void
    {
        $action = JavaScriptAction::validatePattern('^[A-Z]{3}$', 'Must be 3 uppercase letters');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('A-Z', $action->getScript());
    }

    public function testValidateDate(): void
    {
        $action = JavaScriptAction::validateDate('mm/dd/yyyy');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('mm/dd/yyyy', $action->getScript());
    }

    public function testValidateRequired(): void
    {
        $action = JavaScriptAction::validateRequired();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('required', strtolower($action->getScript()));
    }

    // Pre-built Calculation Tests

    public function testCalculateSum(): void
    {
        $action = JavaScriptAction::calculateSum(['price', 'tax', 'shipping']);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('sum', $script);
        $this->assertStringContainsString('price', $script);
    }

    public function testCalculateProduct(): void
    {
        $action = JavaScriptAction::calculateProduct(['qty', 'price']);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('product', $script);
    }

    public function testCalculateAverage(): void
    {
        $action = JavaScriptAction::calculateAverage(['score1', 'score2', 'score3']);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('sum', $script);
        $this->assertStringContainsString('count', $script);
    }

    public function testCalculateMin(): void
    {
        $action = JavaScriptAction::calculateMin(['a', 'b', 'c']);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('min', strtolower($action->getScript()));
    }

    public function testCalculateMax(): void
    {
        $action = JavaScriptAction::calculateMax(['a', 'b', 'c']);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('max', strtolower($action->getScript()));
    }

    public function testCalculatePercentage(): void
    {
        $action = JavaScriptAction::calculatePercentage('part', 'total');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('100', $script);
    }

    public function testCalculateFormula(): void
    {
        $action = JavaScriptAction::calculateFormula('{price} * {qty} * (1 - {discount})');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('price', $script);
        $this->assertStringContainsString('qty', $script);
    }

    // Pre-built Format Tests

    public function testFormatNumber(): void
    {
        $action = JavaScriptAction::formatNumber(2, '$');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('toFixed', $script);
    }

    public function testFormatPercent(): void
    {
        $action = JavaScriptAction::formatPercent(2);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('%', $action->getScript());
    }

    public function testFormatDate(): void
    {
        $action = JavaScriptAction::formatDate('mm/dd/yyyy');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('printd', $action->getScript());
    }

    public function testFormatUppercase(): void
    {
        $action = JavaScriptAction::formatUppercase();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('toUpperCase', $action->getScript());
    }

    public function testFormatLowercase(): void
    {
        $action = JavaScriptAction::formatLowercase();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('toLowerCase', $action->getScript());
    }

    public function testFormatTitleCase(): void
    {
        $action = JavaScriptAction::formatTitleCase();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('toUpperCase', $script);
        $this->assertStringContainsString('toLowerCase', $script);
    }

    public function testFormatPhone(): void
    {
        $action = JavaScriptAction::formatPhone();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('digits', $action->getScript());
    }

    public function testFormatSSN(): void
    {
        $action = JavaScriptAction::formatSSN();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('9', $action->getScript());
    }

    public function testFormatZipCode(): void
    {
        $action = JavaScriptAction::formatZipCode();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('5', $action->getScript());
    }

    public function testFormatCreditCard(): void
    {
        $action = JavaScriptAction::formatCreditCard();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('4', $action->getScript());
    }

    // Utility Actions

    public function testAlert(): void
    {
        $action = JavaScriptAction::alert('Test message');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('app.alert', $action->getScript());
        $this->assertStringContainsString('Test message', $action->getScript());
    }

    public function testSetField(): void
    {
        $action = JavaScriptAction::setField('targetField', 'newValue');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('targetField', $script);
        $this->assertStringContainsString('newValue', $script);
    }

    public function testClearField(): void
    {
        $action = JavaScriptAction::clearField('fieldToClear');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('fieldToClear', $action->getScript());
    }

    public function testSetFieldVisibility(): void
    {
        $showAction = JavaScriptAction::setFieldVisibility('field1', true);
        $hideAction = JavaScriptAction::setFieldVisibility('field2', false);

        $this->assertStringContainsString('visible', $showAction->getScript());
        $this->assertStringContainsString('hidden', $hideAction->getScript());
    }

    public function testSetFieldReadOnly(): void
    {
        $action = JavaScriptAction::setFieldReadOnly('field1', true);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('readonly', $action->getScript());
    }

    public function testFocusField(): void
    {
        $action = JavaScriptAction::focusField('fieldToFocus');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('setFocus', $action->getScript());
    }

    public function testPrintDocument(): void
    {
        $action = JavaScriptAction::printDocument();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('print', $action->getScript());
    }

    public function testResetForm(): void
    {
        $action = JavaScriptAction::resetForm();

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('resetForm', $action->getScript());
    }

    public function testResetFields(): void
    {
        $action = JavaScriptAction::resetFields(['field1', 'field2']);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('resetForm', $script);
        $this->assertStringContainsString('field1', $script);
    }

    public function testConditionalVisibility(): void
    {
        $action = JavaScriptAction::conditionalVisibility('type', 'other', ['otherField']);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('type', $script);
        $this->assertStringContainsString('other', $script);
    }

    public function testCopyFieldValue(): void
    {
        $action = JavaScriptAction::copyFieldValue('source', 'target');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $script = $action->getScript();
        $this->assertStringContainsString('source', $script);
        $this->assertStringContainsString('target', $script);
    }

    public function testGoToPage(): void
    {
        $action = JavaScriptAction::goToPage(5);

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('pageNum', $action->getScript());
        $this->assertStringContainsString('5', $action->getScript());
    }

    public function testOpenURL(): void
    {
        $action = JavaScriptAction::openURL('https://example.com');

        $this->assertInstanceOf(JavaScriptAction::class, $action);
        $this->assertStringContainsString('launchURL', $action->getScript());
    }

    public function testSequence(): void
    {
        $actions = [
            JavaScriptAction::create('first()'),
            JavaScriptAction::create('second()'),
            JavaScriptAction::create('third()'),
        ];

        $combined = JavaScriptAction::sequence($actions);

        $this->assertInstanceOf(JavaScriptAction::class, $combined);
        $script = $combined->getScript();
        $this->assertStringContainsString('first()', $script);
        $this->assertStringContainsString('second()', $script);
        $this->assertStringContainsString('third()', $script);
    }

    public function testFalseIsWrittenAsALiteral(): void
    {
        $this->assertStringContainsString('allowNeg = false;', JavaScriptAction::validateNumber(2, false)->getScript());
        $this->assertStringContainsString('allowNeg = true;', JavaScriptAction::validateNumber(2, true)->getScript());
    }

    public function testFormulaWithARepeatedField(): void
    {
        $script = JavaScriptAction::calculateFormula('{a}*{a}-{b "x"} + Math.max(1.5, {b "x"})')->getScript();

        $this->assertStringContainsString('var fields = ["a","b \\"x\\""];', $script);
        $this->assertStringContainsString(
            'var result = values[0]*values[0]-values[1] + Math.max(1.5, values[1]);',
            $script,
        );
        $this->assertStringNotContainsString('eval', $script);
    }

    /**
     * @dataProvider provideUnsafeFormulas
     */
    public function testFormulaCannotRunOtherCode(string $formula): void
    {
        $this->expectException(\InvalidArgumentException::class);
        JavaScriptAction::calculateFormula($formula);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnsafeFormulas(): array
    {
        return [
            'end of string' => ['0"; app.launchURL("http://evil.example/"); "'],
            'call' => ['app.alert(1)'],
            'member of a member' => ['Math.max.constructor(1)'],
            'comment' => ['{a} // 1'],
            'block comment' => ['{a} /* 1'],
            'assignment' => ['{a} = 1'],
            'decrement' => ['{a}--'],
            'empty' => [' '],
        ];
    }

    public function testTextCannotLeaveItsLiteral(): void
    {
        $text = "x\ny\"; app.beep(); \"\u{2028}";

        $script = JavaScriptAction::setField('a', $text)->getScript();
        $this->assertSame('this.getField("a").value = "x\ny\"; app.beep(); \"\u2028";', $script);

        $actions = (new DocumentActions())->addGlobalVariables(['greeting' => $text]);
        $this->assertSame(
            'var greeting = "x\ny\"; app.beep(); \"\u2028";',
            $actions->getScripts()['_globals'],
        );

        $this->expectException(\InvalidArgumentException::class);
        $actions->addGlobalVariables(['a; app.beep(); b' => 1]);
    }

    public function testInvalidUtf8InScriptsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        JavaScriptAction::alert("caf\xE9");
    }

    public function testScriptsAreValidJavaScript(): void
    {
        $node = exec('command -v node 2>/dev/null');
        if (!is_string($node) || $node === '') {
            $this->markTestSkipped('node is not installed');
        }

        $fields = ['a', 'b "quoted"'];
        $scripts = array_map(static fn(JavaScriptAction $action): string => $action->getScript(), [
            JavaScriptAction::validateNumber(2, false),
            JavaScriptAction::validateRange(-1.5, 2.5e20),
            JavaScriptAction::validatePattern('^\\d+"$', "It's \"wrong\""),
            JavaScriptAction::validateDate('dd/mm/yyyy'),
            JavaScriptAction::calculateSum($fields),
            JavaScriptAction::calculateProduct($fields),
            JavaScriptAction::calculateAverage($fields),
            JavaScriptAction::calculateMin($fields),
            JavaScriptAction::calculateMax($fields),
            JavaScriptAction::calculatePercentage('a', 'b'),
            JavaScriptAction::calculateFormula('{price} * {qty} * (1 - {discount}) >= 3 ? .5 : 1e3 / {qty}'),
            JavaScriptAction::formatNumber(2, 'Rp ', true, '.', ','),
            JavaScriptAction::formatDate(),
            JavaScriptAction::conditionalVisibility('a', "x\"y", $fields),
            JavaScriptAction::copyFieldValue('a', 'b'),
            JavaScriptAction::openURL('https://example.com/?a="b"'),
        ]);
        $code = '';
        foreach ($scripts as $script) {
            $code .= 'new Function(' . json_encode($script, JSON_THROW_ON_ERROR) . ");\n";
        }
        // Run one of them with the objects a viewer provides.
        $formula = JavaScriptAction::calculateFormula('{a}*{a}-{b}')->getScript();
        $code .= 'const event = {}; new Function("event", ' . json_encode($formula, JSON_THROW_ON_ERROR) . ')'
            . '.call({getField: name => ({value: {a: "3", b: "-2"}[name]})}, event); console.log(event.value);';

        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($code) . ' 2>&1', $output, $status);

        $this->assertSame([0, ['11']], [$status, $output]);
    }
}
