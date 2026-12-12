<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Form;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function str_contains;

/**
 * @internal
 */
#[CoversNothing]
class FormTest extends TestCase
{
    public function testFormBasics(): void
    {
        $f = new Form();
        $f->setAction('/');
        $f->setMethod('POST');

        $this->assertTrue('/' === $f->getAction());
        $this->assertTrue('POST' === $f->getMethod());
    }

    public function testElementBasics(): void
    {
        $f = new Form\Element\Text('element-name');
        $f->setId('element-id');
        $f->setLabel('element-label');
        $f->setClass('element-class');
        $f->setContainerClass('container-class');

        $this->assertTrue('element-name' === $f->getName());
        $this->assertTrue('element-id' === $f->getId());
        $this->assertTrue('element-label' === $f->getLabel());
        $this->assertTrue('element-class' === $f->getClass());
        $this->assertTrue('container-class' === $f->getContainerClass());

        $output = $f->render();

        $this->assertIsString($output);
        $this->assertTrue(!empty($output));
        $this->assertTrue(str_contains($output, 'container-class'));
    }

    public function testInputBasics(): void
    {
        $f = new Form\Element\Text();

        $f->setValue('input-value');
        $f->setRequired(true);
        $f->setValidator(static fn ($value) => 'input-value' === $value);

        $this->assertTrue('input-value' === $f->getValue());
        $this->assertTrue(true === $f->getRequired());
        $this->assertIsCallable($f->getValidator());
    }

    public function testInputCreate(): void
    {
        $text = Form\Element\Text::create(
            'input-name',
            'input-label',
            true
        );

        $this->assertSame('input-name', $text->getName());
        $this->assertSame('input-label', $text->getLabel());
        $this->assertTrue($text->getRequired());
    }

    public function testInputValidation(): void
    {
        $f = new Form\Element\Text();
        $f->setRequired(true);

        $this->assertFalse($f->validate());

        $f->setRequired(false);
        $f->setPattern('input-value');

        $this->assertFalse($f->validate());

        $f->setValue('input-value');

        $this->assertTrue($f->validate());

        $f->setValidator(static function ($item): void {
            if ('input-value' !== $item) {
                throw new RuntimeException('Invalid input value.');
            }
        });

        $this->assertTrue($f->validate());

        $f->setValue('fail');
        $f->setPattern('');

        $this->assertFalse($f->validate());
    }

    public function testInputValidationWithCustomError(): void
    {
        $f = new Form\Element\Text();
        $f->setRequired(true);
        $f->setValue('input-value');
        $f->setError('Error!');

        $this->assertFalse($f->validate());
    }

    public function testFieldSetBasics(): void
    {
        $f = new Form\FieldSet();
        $f2 = new Form\FieldSet('group');
        $f3 = new Form\FieldSet();

        $t = new Form\Element\Text('one');
        $t->setRequired(true);
        $f2->addField($t);

        $t = new Form\Element\Text('two');
        $f2->addField($t);

        $t = new Form\Element\Text('three');
        $f3->addField($t);

        $f->addField($f2);
        $f->addField($f3);

        $this->assertFalse($f->validate());

        $f->setValues(['group' => ['one' => 'ONE', 'two' => 'TWO'], 'three' => 'THREE']);

        $values = $f->getValues();
        $this->assertIsArray($values);
        $this->assertArrayHasKey('group', $values);
        $this->assertArrayHasKey('one', $values['group']);
        $this->assertArrayHasKey('three', $values);
        $this->assertTrue('ONE' === $values['group']['one']);
        $this->assertTrue('TWO' === $values['group']['two']);
        $this->assertTrue('THREE' === $values['three']);
        $this->assertTrue($f->validate());

        $html = $f->render();
        $this->assertTrue(str_contains($html, 'one'));
        $this->assertTrue(str_contains($html, 'two'));

        $children = $f->getChildren();
        $this->assertCount(2, $children);
        $this->assertSame($f2, $children[$f2->getName()]);
        $this->assertSame($f3, $children[$f3->getName()]);

        $child = $f->getChild($f3->getName());
        $this->assertSame($f3, $child);
    }

    public function testElements(): void
    {
        $e = new Form\Element\Button();
        $this->assertTrue($e->validate());
        $this->assertTrue(str_contains($e->render(), 'button'));

        $e = new Form\Element\Checkbox();
        $e->setCheckedValue('ten');
        $this->assertTrue('ten' === $e->getCheckedValue());
        $this->assertTrue(str_contains($e->render(), 'checkbox'));
        $this->assertTrue(!str_contains($e->render(), 'checked'));

        $e->setValue(true);
        $this->assertTrue(str_contains($e->render(), 'checked'));

        $e->setValue('ten');
        $this->assertTrue(str_contains($e->render(), 'checked'));

        $e->setValue('fail');
        $this->assertTrue(!str_contains($e->render(), 'checked'));

        $e = new Form\Element\CheckboxGroup();
        $this->assertTrue(str_contains($e->render(), 'group'));

        $e = new Form\ControlGroup();
        $this->assertTrue(str_contains($e->render(), 'group'));

        $e = new Form\Element\Email();
        $this->assertTrue(str_contains($e->render(), 'email'));

        $e = new Form\Element\Select();
        $e->setOptions(['key' => 'Val']);
        $html = $e->render();
        $this->assertTrue(str_contains($html, 'select'));
        $this->assertTrue(str_contains($html, 'option'));
        $this->assertTrue(str_contains($html, 'key'));
        $this->assertTrue(str_contains($html, 'Val'));

        $e = new Form\Element\Submit();
        $this->assertTrue($e->validate());
        $this->assertTrue(str_contains($e->render(), 'submit'));

        $e = new Form\Element\Text();
        $e->setValue('test');
        $this->assertTrue(str_contains($e->render(), 'test'));

        $e = new Form\Element\TextArea();
        $e->setRows(10);
        $this->assertTrue(str_contains($e->render(), '10'));

        $e = new Form\Element\Url();
        $this->assertTrue(str_contains($e->render(), 'url'));

        $e = new Form\Element\Password();
        $this->assertTrue(str_contains($e->render(), 'password'));
    }
}
