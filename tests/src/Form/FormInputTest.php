<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Form;

use Override;
use PHPCensor\Form\DataTransformer\Yaml;
use PHPCensor\Form\Input;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class FormInputTest extends TestCase
{
    private ?Input $inputElement;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->inputElement = Input::create('test', 'Test');
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->inputElement = null;

        parent::tearDown();
    }

    public function testValidatorSetterGetterSuccess(): void
    {
        $validator = static function ($value): void {
            echo $value;
        };
        $this->inputElement->setValidator($validator);
        $this->assertSame($validator, $this->inputElement->getValidator());
    }

    public function testValidatorSetFail(): void
    {
        $this->inputElement->setValidator(5);
        $this->assertNull($this->inputElement->getValidator());
    }

    public function testGetValue(): void
    {
        $this->inputElement->setValue(5);
        $this->assertSame(5, $this->inputElement->getValue());
    }

    public function testGetValueWithDataTransformer(): void
    {
        $this->inputElement->setDataTransformer(new Yaml());
        $this->inputElement->setValue("key\t=>\tvalue");
        $this->assertSame('key    =>    value', $this->inputElement->getValue());
    }
}
