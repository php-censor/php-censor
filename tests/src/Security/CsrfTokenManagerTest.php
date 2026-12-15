<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security;

use Override;
use PHPCensor\Security\CsrfTokenManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
class CsrfTokenManagerTest extends TestCase
{
    private Session $session;

    private CsrfTokenManager $manager;

    #[Override]
    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->manager = new CsrfTokenManager($this->session);
    }

    public function testGetTokenGeneratesAndPersistsBase64UrlToken(): void
    {
        $token = $this->manager->getToken();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        $this->assertSame($token, $this->manager->getToken());
        $this->assertSame($token, $this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testGetTokenReplacesEmptyOrMalformedSessionToken(): void
    {
        $this->session->set(CsrfTokenManager::SESSION_KEY, '');
        $first = $this->manager->getToken();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $first);

        $this->session->set(CsrfTokenManager::SESSION_KEY, ['malformed']);
        $second = $this->manager->getToken();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $second);
        $this->assertNotSame($first, $second);
    }

    public function testRotateTokenReplacesExistingToken(): void
    {
        $first = $this->manager->getToken();
        $second = $this->manager->rotateToken();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $second);
        $this->assertNotSame($first, $second);
        $this->assertFalse($this->manager->isValid($first));
        $this->assertTrue($this->manager->isValid($second));
    }

    public function testIsValidRejectsMissingOrMalformedSessionTokenWithoutGeneratingOne(): void
    {
        $this->assertFalse($this->manager->isValid('any-token'));
        $this->assertFalse($this->manager->isValid(''));
        $this->assertFalse($this->manager->isValid(null));
        $this->assertNull($this->session->get(CsrfTokenManager::SESSION_KEY));

        $this->session->set(CsrfTokenManager::SESSION_KEY, '');
        $this->assertFalse($this->manager->isValid(''));
        $this->assertSame('', $this->session->get(CsrfTokenManager::SESSION_KEY));

        $this->session->set(CsrfTokenManager::SESSION_KEY, ['not-a-string']);
        $this->assertFalse($this->manager->isValid(['not-a-string']));
        $this->assertSame(['not-a-string'], $this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testIsValidChecksSubmittedTokenStrictly(): void
    {
        $token = $this->manager->getToken();

        $this->assertTrue($this->manager->isValid($token));
        $this->assertFalse($this->manager->isValid('forged'));
        $this->assertFalse($this->manager->isValid(''));
        $this->assertFalse($this->manager->isValid(null));
        $this->assertFalse($this->manager->isValid([$token]));
        $this->assertFalse($this->manager->isValid(12345));
    }

    public function testValidateRequestAcceptsBodyField(): void
    {
        $token = $this->manager->getToken();
        $request = Request::create('/test', 'POST', [CsrfTokenManager::FIELD_NAME => $token]);

        $this->assertTrue($this->manager->validateRequest($request));
    }

    public function testValidateRequestAcceptsHeaderWhenBodyFieldIsAbsent(): void
    {
        $token = $this->manager->getToken();
        $request = Request::create('/test', 'POST');
        $request->headers->set(CsrfTokenManager::HEADER_NAME, $token);

        $this->assertTrue($this->manager->validateRequest($request));
    }

    public function testValidateRequestRejectsWhenMissingTokenAndDoesNotGenerateSessionToken(): void
    {
        $request = Request::create('/test', 'POST');

        $this->assertFalse($this->manager->validateRequest($request));
        $this->assertNull($this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testValidateRequestRejectsArrayBodyFieldWithoutThrowing(): void
    {
        $token = $this->manager->getToken();
        $request = Request::create('/test', 'POST', [CsrfTokenManager::FIELD_NAME => [$token]]);

        $this->assertFalse($this->manager->validateRequest($request));
    }

    public function testValidateRequestBodyFieldWinsOverValidHeaderEvenWhenMalformed(): void
    {
        $token = $this->manager->getToken();

        $wrongBody = Request::create('/test', 'POST', [CsrfTokenManager::FIELD_NAME => 'wrong']);
        $wrongBody->headers->set(CsrfTokenManager::HEADER_NAME, $token);
        $this->assertFalse($this->manager->validateRequest($wrongBody));

        $emptyBody = Request::create('/test', 'POST', [CsrfTokenManager::FIELD_NAME => '']);
        $emptyBody->headers->set(CsrfTokenManager::HEADER_NAME, $token);
        $this->assertFalse($this->manager->validateRequest($emptyBody));

        $arrayBody = Request::create('/test', 'POST', [CsrfTokenManager::FIELD_NAME => [$token]]);
        $arrayBody->headers->set(CsrfTokenManager::HEADER_NAME, $token);
        $this->assertFalse($this->manager->validateRequest($arrayBody));
    }
}
