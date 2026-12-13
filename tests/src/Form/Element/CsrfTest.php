<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Form\Element;

use Override;
use PHPCensor\Form\Element\Csrf;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
class CsrfTest extends TestCase
{
    private Session $session;

    #[Override]
    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
    }

    private function issueToken(string $formName): string
    {
        $csrf = new Csrf($this->session, $formName);
        $csrf->render();

        return (string) $csrf->getValue();
    }

    private function submitted(string $formName, mixed $value): Csrf
    {
        $csrf = new Csrf($this->session, $formName);
        $csrf->setValue($value);

        return $csrf;
    }

    public function testValidWithTheIssuedToken(): void
    {
        $token = $this->issueToken('user_form');

        $this->assertNotSame('', $token);
        $this->assertTrue($this->submitted('user_form', $token)->validate());
    }

    public function testInvalidWithAnotherToken(): void
    {
        $this->issueToken('user_form');

        $this->assertFalse($this->submitted('user_form', 'forged')->validate());
    }

    public function testInvalidWithTheTokenOfAnotherForm(): void
    {
        $token = $this->issueToken('group_form');

        $this->assertFalse($this->submitted('user_form', $token)->validate());
    }

    public function testInvalidWhenNoTokenWasIssuedAndNoneIsSent(): void
    {
        $this->assertFalse($this->submitted('user_form', null)->validate());
    }

    public function testInvalidWhenNoTokenWasIssuedAndAnEmptyOneIsSent(): void
    {
        $this->assertFalse($this->submitted('user_form', '')->validate());
    }

    public function testInvalidWhenTheTokenIsNotAString(): void
    {
        $token = $this->issueToken('user_form');

        $this->assertFalse($this->submitted('user_form', [$token])->validate());
    }
}
