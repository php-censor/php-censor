<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Form\Element;

use Override;
use PHPCensor\Form\Element\Csrf;
use PHPCensor\Security\CsrfTokenManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
class CsrfTest extends TestCase
{
    private Session $session;

    private CsrfTokenManager $csrfTokenManager;

    #[Override]
    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->csrfTokenManager = new CsrfTokenManager($this->session);
    }

    private function issueToken(): string
    {
        $csrf = new Csrf($this->csrfTokenManager);
        $csrf->render();

        return (string) $csrf->getValue();
    }

    private function submitted(mixed $value): Csrf
    {
        $csrf = new Csrf($this->csrfTokenManager);
        $csrf->setValue($value);

        return $csrf;
    }

    public function testUsesUnifiedFieldName(): void
    {
        $csrf = new Csrf($this->csrfTokenManager);

        $this->assertSame(CsrfTokenManager::FIELD_NAME, $csrf->getName());
    }

    public function testValidWithTheIssuedToken(): void
    {
        $token = $this->issueToken();

        $this->assertNotSame('', $token);
        $this->assertTrue($this->submitted($token)->validate());
    }

    public function testRenderingMultipleFormsReusesSameSessionToken(): void
    {
        $firstTabToken = $this->issueToken();
        $secondTabToken = $this->issueToken();

        $this->assertSame($firstTabToken, $secondTabToken);
        $this->assertTrue($this->submitted($firstTabToken)->validate());
        $this->assertTrue($this->submitted($secondTabToken)->validate());
    }

    public function testInvalidWithAnotherToken(): void
    {
        $this->issueToken();

        $this->assertFalse($this->submitted('forged')->validate());
    }

    public function testInvalidAfterTokenRotation(): void
    {
        $oldToken = $this->issueToken();
        $newToken = $this->csrfTokenManager->rotateToken();

        $this->assertFalse($this->submitted($oldToken)->validate());
        $this->assertTrue($this->submitted($newToken)->validate());
    }

    public function testInvalidWhenNoTokenWasIssuedAndNoneIsSent(): void
    {
        $this->assertFalse($this->submitted(null)->validate());
        $this->assertNull($this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testInvalidWhenNoTokenWasIssuedAndAnEmptyOneIsSent(): void
    {
        $this->assertFalse($this->submitted('')->validate());
        $this->assertNull($this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testInvalidWhenTheTokenIsNotAString(): void
    {
        $token = $this->issueToken();

        $this->assertFalse($this->submitted([$token])->validate());
    }
}
