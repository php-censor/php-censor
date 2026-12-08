<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Controller;

use PHPCensor\Configuration;
use PHPCensor\Controller\SessionController;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\LoginPasswordProviderInterface;
use PHPCensor\Security\Authentication\Oidc\AccessDeniedException;
use PHPCensor\Security\Authentication\Oidc\OidcException;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class TestableSessionController extends SessionController
{
    public function setUp(UserStore $userStore, Service $authentication, LoggerInterface $logger): void
    {
        $this->userStore      = $userStore;
        $this->authentication = $authentication;
        $this->logger         = $logger;
        $this->className      = 'Session';
    }

    public function init(): void
    {
    }
}

class SessionControllerOidcTest extends TestCase
{
    use ProphecyTrait;

    private Session $session;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

    /** @var \Prophecy\Prophecy\ObjectProphecy<RedirectProviderInterface> */
    private $provider;

    /** @var \Prophecy\Prophecy\ObjectProphecy<LoggerInterface> */
    private $logger;

    /** @var \Prophecy\Prophecy\ObjectProphecy<UserStore> */
    private $userStore;

    protected function setUp(): void
    {
        $this->configuration = new Configuration('');
        $databaseManager     = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub();
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub();

        Lang::init($this->configuration, $this->storeRegistry, 'en');

        $this->session   = new Session(new MockArraySessionStorage());
        $this->provider  = $this->prophesize(RedirectProviderInterface::class);
        $this->logger    = $this->prophesize(LoggerInterface::class);
        $this->userStore = $this->prophesize(UserStore::class);

        $this->provider->getKey()->willReturn('authentik');
        $this->provider->getLabel()->willReturn('Authentik');
        $this->provider->checkRequirements()->shouldBeCalled();
    }

    private function controller(?Request $request = null, array $extraProviders = []): TestableSessionController
    {
        $controller = new TestableSessionController(
            $this->configuration,
            $this->storeRegistry,
            $request ?? new Request(),
            $this->session
        );

        $providers = ['authentik' => $this->provider->reveal()] + $extraProviders;
        $controller->setUp(
            $this->userStore->reveal(),
            new Service($this->configuration, $this->storeRegistry, $providers, $this->logger->reveal()),
            $this->logger->reveal()
        );

        return $controller;
    }

    private function assertRedirectsToLogin(mixed $response): void
    {
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(APP_URL . 'session/login', $response->getTargetUrl());
    }

    public function testOidcLoginUnknownKeyRedirectsToLogin(): void
    {
        $this->provider->getAuthorizationUrl(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->oidcLogin('nope'));
    }

    public function testOidcLoginWithoutKeyRedirectsToLogin(): void
    {
        $this->assertRedirectsToLogin($this->controller()->oidcLogin());
        self::assertNull($this->session->get('php-censor-login-error'));
    }

    public function testOidcLoginRedirectsToIdp(): void
    {
        $this->provider
            ->getAuthorizationUrl(APP_URL . 'session/oidc-callback/authentik', $this->session)
            ->shouldBeCalledOnce()
            ->willReturn('https://idp.example/authorize?x=1');

        $response = $this->controller()->oidcLogin('authentik');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://idp.example/authorize?x=1', $response->getTargetUrl());
    }

    public function testOidcLoginFailureIsLoggedWithoutSecretsAndRedirectsToLogin(): void
    {
        $this->provider
            ->getAuthorizationUrl(Argument::cetera())
            ->willThrow(new OidcException('discovery failed'));
        $this->logger
            ->error(Argument::that(static fn (string $m): bool => \str_contains($m, 'authentik')
                && \str_contains($m, 'discovery failed')), Argument::cetera())
            ->shouldBeCalledOnce();

        $this->assertRedirectsToLogin($this->controller()->oidcLogin('authentik'));
        self::assertSame(
            'Sign-in via Authentik failed. Please try again.',
            $this->session->get('php-censor-login-error')
        );
    }

    public function testOidcLoginUnexpectedThrowableLogsOnlyClassName(): void
    {
        $this->provider
            ->getAuthorizationUrl(Argument::cetera())
            ->willThrow(new \TypeError('secret detail'));
        $this->logger
            ->error(Argument::that(static fn (string $m): bool => \str_contains($m, \TypeError::class)
                && !\str_contains($m, 'secret detail')), Argument::cetera())
            ->shouldBeCalledOnce();

        $this->assertRedirectsToLogin($this->controller()->oidcLogin('authentik'));
    }

    public function testOidcCallbackUnknownKeyRedirectsToLogin(): void
    {
        $this->assertRedirectsToLogin($this->controller()->oidcCallback('nope'));
        $this->assertRedirectsToLogin($this->controller()->oidcCallback());
        self::assertNull($this->session->get('php-censor-login-error'));
    }

    /**
     * The router casts numeric path segments to int ("session/oidc-login/123").
     *
     * @return array<string, array{string}>
     */
    public static function oidcActions(): array
    {
        return [
            'login'    => ['oidcLogin'],
            'callback' => ['oidcCallback'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oidcActions')]
    public function testNumericProviderKeyRedirectsToLogin(string $action): void
    {
        $this->provider->getAuthorizationUrl(Argument::cetera())->shouldNotBeCalled();
        $this->provider->handleCallback(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->handleAction($action, [123]));
        self::assertNull($this->session->get('php-censor-login-error'));
    }

    public function testOidcCallbackSuccessSetsSessionUser(): void
    {
        $user = $this->prophesize(User::class);
        $user->getId()->willReturn(42);

        $request = new Request(['code' => 'c', 'state' => 's']);
        $this->provider
            ->handleCallback($request, APP_URL . 'session/oidc-callback/authentik', $this->session)
            ->shouldBeCalledOnce()
            ->willReturn($user->reveal());

        $this->session->set('php-censor-login-redirect', 'project/view/3');
        $this->session->start();
        $oldId = $this->session->getId();

        $response = $this->controller($request)->oidcCallback('authentik');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(APP_URL . 'project/view/3', $response->getTargetUrl());
        self::assertSame(42, $this->session->get('php-censor-user-id'));
        self::assertNotSame($oldId, $this->session->getId(), 'session id must be regenerated');
        self::assertNull($this->session->get('php-censor-login-error'));
    }

    public function testOidcCallbackAccessDeniedShowsDedicatedMessage(): void
    {
        $this->provider
            ->handleCallback(Argument::cetera())
            ->willThrow(new AccessDeniedException('oidc_error_not_allowed', 'group mismatch'));
        // already logged by the provider: the controller must stay silent
        $this->logger->error(Argument::cetera())->shouldNotBeCalled();
        $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->oidcCallback('authentik'));
        self::assertSame(
            'Your account is not allowed to access PHP Censor.',
            $this->session->get('php-censor-login-error')
        );
        self::assertNull($this->session->get('php-censor-user-id'));
    }

    public function testOidcCallbackUnexpectedThrowableShowsGenericMessage(): void
    {
        $this->provider
            ->handleCallback(Argument::cetera())
            ->willThrow(new \TypeError('boom'));
        $this->logger->error(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->oidcCallback('authentik'));
        self::assertSame(
            'Sign-in via Authentik failed. Please try again.',
            $this->session->get('php-censor-login-error')
        );
        self::assertNull($this->session->get('php-censor-user-id'));
    }

    public function testOidcCallbackOidcExceptionShowsGenericMessage(): void
    {
        $this->provider->handleCallback(Argument::cetera())->willThrow(new OidcException('bad state'));
        $this->logger->error(Argument::cetera())->shouldNotBeCalled();
        $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->oidcCallback('authentik'));
        self::assertSame(
            'Sign-in via Authentik failed. Please try again.',
            $this->session->get('php-censor-login-error')
        );
    }

    public function testLoginShowsAndClearsErrorAndRendersButtons(): void
    {
        $this->session->set('php-censor-login-error', 'Bad <thing>');
        $this->provider->getLabel()->willReturn('Auth<entik>');

        $html = $this->controller()->handleAction('login', [])->getContent();

        self::assertStringContainsString('alert-danger', $html);
        self::assertStringContainsString('Bad &lt;thing&gt;', $html);
        self::assertStringNotContainsString('Bad <thing>', $html);
        self::assertStringContainsString('href="' . APP_URL . 'session/oidc-login/authentik"', $html);
        self::assertStringContainsString('Sign in with Auth&lt;entik&gt;', $html);
        self::assertNull($this->session->get('php-censor-login-error'));

        $again = $this->controller()->handleAction('login', [])->getContent();
        self::assertStringNotContainsString('Bad &lt;thing&gt;', $again);
    }

    public function testFormLoginRefusedForOidcAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setProviderKey('authentik');
        $user->setHash(\password_hash('secret', PASSWORD_DEFAULT));
        $this->userStore->getByEmailOrName('jane@example.com')->willReturn($user);
        $this->userStore->getByRememberKey(Argument::cetera())->willReturn(null);

        $this->session->set('csrf_tokens', ['login_form' => 'tok']);
        $request = new Request([], [
            'login_form' => 'tok',
            'email'      => 'jane@example.com',
            'password'   => 'secret',
        ]);
        $request->setMethod('POST');

        $internal   = new Internal($this->storeRegistry, 'internal', ['type' => 'internal']);
        $controller = $this->controller($request, ['internal' => $internal]);
        $response   = $controller->handleAction('login', []);

        self::assertNotInstanceOf(RedirectResponse::class, $response);
        self::assertStringContainsString('alert-danger', $response->getContent());
        self::assertNull($this->session->get('php-censor-user-id'));
    }

    public function testRememberKeyIgnoredForPasswordLockedAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setId(5);
        $user->setProviderKey('authentik');
        $this->userStore->getByRememberKey('the-remember-key')->willReturn($user);

        $request  = new Request([], [], [], ['remember_key' => 'the-remember-key']);
        $response = $this->controller($request)->handleAction('login', []);

        self::assertNotInstanceOf(RedirectResponse::class, $response);
        self::assertStringContainsString('session/oidc-login/authentik', $response->getContent());
        self::assertNull($this->session->get('php-censor-user-id'));
    }

    public function testRememberKeyStillLogsInLocalAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setId(6);
        $user->setProviderKey('internal');
        $this->userStore->getByRememberKey('the-remember-key')->willReturn($user);

        $request  = new Request([], [], [], ['remember_key' => 'the-remember-key']);
        $internal = new Internal($this->storeRegistry, 'internal', ['type' => 'internal']);
        $response = $this->controller($request, ['internal' => $internal])->handleAction('login', []);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(6, $this->session->get('php-censor-user-id'));
    }

    public function testFailedProvisionedPasswordLoginDeletesProvisionedUser(): void
    {
        $provisioned = new User($this->storeRegistry);
        $provisioned->setId(42);
        $provisioned->setEmail('alice@example.com');
        $provisioned->setProviderKey('ldap');

        $ldap = $this->prophesize(LoginPasswordProviderInterface::class);
        $ldap->provisionUser('alice@example.com')->willReturn($provisioned);
        $ldap->verifyPassword($provisioned, 'wrong')->willReturn(false);

        $this->userStore->getByEmailOrName('alice@example.com')->willReturn(null);
        $this->userStore->getByRememberKey(Argument::cetera())->willReturn(null);
        $this->userStore->save(Argument::any())->shouldNotBeCalled();
        $this->userStore->delete($provisioned)->shouldBeCalledOnce()->willReturn(true);

        $this->session->set('csrf_tokens', ['login_form' => 'tok']);
        $request = $this->postRequest([
            'login_form' => 'tok',
            'email'      => 'alice@example.com',
            'password'   => 'wrong',
        ]);

        $response = $this->controller($request, ['ldap' => $ldap->reveal()])->handleAction('login', []);

        self::assertNotInstanceOf(RedirectResponse::class, $response);
        self::assertNull($this->session->get('php-censor-user-id'));
    }

    public function testFailedProvisionedPasswordLoginWithoutPersistedUserDeletesNothing(): void
    {
        $provisioned = new User($this->storeRegistry);
        $provisioned->setEmail('alice@example.com');
        $provisioned->setProviderKey('ldap');

        $ldap = $this->prophesize(LoginPasswordProviderInterface::class);
        $ldap->provisionUser('alice@example.com')->willReturn($provisioned);
        $ldap->verifyPassword($provisioned, 'wrong')->willReturn(false);

        $this->userStore->getByEmailOrName('alice@example.com')->willReturn(null);
        $this->userStore->getByRememberKey(Argument::cetera())->willReturn(null);
        $this->userStore->delete(Argument::any())->shouldNotBeCalled();

        $this->session->set('csrf_tokens', ['login_form' => 'tok']);
        $request = $this->postRequest([
            'login_form' => 'tok',
            'email'      => 'alice@example.com',
            'password'   => 'wrong',
        ]);

        $this->controller($request, ['ldap' => $ldap->reveal()])->handleAction('login', []);

        self::assertNull($this->session->get('php-censor-user-id'));
    }

    private function postRequest(array $post): Request
    {
        $request = new Request([], $post);
        $request->setMethod('POST');

        return $request;
    }

    public function testForgotPasswordForOidcAccountSendsNoEmail(): void
    {
        $user = new User($this->storeRegistry);
        $user->setId(7);
        $user->setEmail('jane@example.com');
        $user->setProviderKey('authentik');
        $user->setHash('h');
        $this->userStore->getByEmail('jane@example.com')->willReturn($user);

        $html = $this
            ->controller($this->postRequest(['email' => 'jane@example.com']))
            ->handleAction('forgotPassword', [])
            ->getContent();

        self::assertStringContainsString(\htmlspecialchars(Lang::get('reset_oidc_account')), $html);
        self::assertStringNotContainsString(Lang::get('reset_emailed'), $html);
    }

    public function testResetPasswordRefusedForOidcAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setId(7);
        $user->setProviderKey('authentik');
        $user->setHash('h');
        $this->userStore->getById(7)->willReturn($user);
        $this->userStore->save(Argument::any())->shouldNotBeCalled();

        $key  = \md5(\date('Y-m-d') . 'h');
        $html = $this
            ->controller($this->postRequest(['password' => 'newpass']))
            ->handleAction('resetPassword', ['userId' => 7, 'key' => $key])
            ->getContent();

        self::assertStringContainsString(\htmlspecialchars(Lang::get('reset_invalid')), $html);
        self::assertNull($this->session->get('php-censor-user-id'));
        self::assertSame('h', $user->getHash());
    }

    public function testResetPasswordUnknownUserDoesNotCrash(): void
    {
        $this->userStore->getById(999)->willReturn(null);

        $html = $this
            ->controller($this->postRequest(['password' => 'x']))
            ->handleAction('resetPassword', ['userId' => 999, 'key' => 'abc'])
            ->getContent();

        self::assertStringContainsString(\htmlspecialchars(Lang::get('reset_invalid')), $html);
        self::assertNull($this->session->get('php-censor-user-id'));
    }
}
