<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Controller;

use Override;
use PHPCensor\Configuration;
use PHPCensor\Controller\SessionController;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\LoginPasswordProviderInterface;
use PHPCensor\Security\Authentication\Openid\AccessDeniedException;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use TypeError;

use function date;
use function htmlspecialchars;
use function md5;
use function password_hash;
use function str_contains;

class TestableSessionController extends SessionController
{
    public function setUp(UserStore $userStore, Service $authentication, LoggerInterface $logger): void
    {
        $this->userStore = $userStore;
        $this->authentication = $authentication;
        $this->logger = $logger;
        $this->className = 'Session';
    }

    #[Override]
    public function init(): void
    {
    }
}

/**
 * @internal
 */
#[CoversNothing]
class SessionControllerOpenidTest extends TestCase
{
    use ProphecyTrait;

    private Session $session;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

    /** @var ObjectProphecy<RedirectProviderInterface> */
    private $provider;

    /** @var ObjectProphecy<LoggerInterface> */
    private $logger;

    /** @var ObjectProphecy<UserStore> */
    private $userStore;

    #[Override]
    protected function setUp(): void
    {
        $this->configuration = new Configuration('');
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;

        Lang::init($this->configuration, $this->storeRegistry, 'en');

        $this->session = new Session(new MockArraySessionStorage());
        $this->provider = $this->prophesize(RedirectProviderInterface::class);
        $this->logger = $this->prophesize(LoggerInterface::class);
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
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(APP_URL . 'session/login', $response->getTargetUrl());
    }

    public function testOpenidLoginUnknownKeyRedirectsToLogin(): void
    {
        $this->provider->getAuthorizationUrl(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->openidLogin('nope'));
    }

    public function testOpenidLoginWithoutKeyRedirectsToLogin(): void
    {
        $this->assertRedirectsToLogin($this->controller()->openidLogin());
        $this->assertNull($this->session->get('php-censor-login-error'));
    }

    public function testOpenidLoginRedirectsToIdp(): void
    {
        $this->provider
            ->getAuthorizationUrl(APP_URL . 'session/openid-callback/authentik', $this->session)
            ->shouldBeCalledOnce()
            ->willReturn('https://idp.example/authorize?x=1')
        ;

        $response = $this->controller()->openidLogin('authentik');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('https://idp.example/authorize?x=1', $response->getTargetUrl());
    }

    public function testOpenidLoginFailureIsLoggedWithoutSecretsAndRedirectsToLogin(): void
    {
        $this->provider
            ->getAuthorizationUrl(Argument::cetera())
            ->willThrow(new OpenidException('discovery failed'))
        ;
        $this->logger
            ->error(Argument::that(static fn (string $m): bool => str_contains($m, 'authentik')
                && str_contains($m, 'discovery failed')), Argument::cetera())
            ->shouldBeCalledOnce()
        ;

        $this->assertRedirectsToLogin($this->controller()->openidLogin('authentik'));
        $this->assertSame(
            'Sign-in via Authentik failed. Please try again.',
            $this->session->get('php-censor-login-error')
        );
    }

    public function testOpenidLoginUnexpectedThrowableLogsOnlyClassName(): void
    {
        $this->provider
            ->getAuthorizationUrl(Argument::cetera())
            ->willThrow(new TypeError('secret detail'))
        ;
        $this->logger
            ->error(Argument::that(static fn (string $m): bool => str_contains($m, TypeError::class)
                && !str_contains($m, 'secret detail')), Argument::cetera())
            ->shouldBeCalledOnce()
        ;

        $this->assertRedirectsToLogin($this->controller()->openidLogin('authentik'));
    }

    public function testOpenidCallbackUnknownKeyRedirectsToLogin(): void
    {
        $this->assertRedirectsToLogin($this->controller()->openidCallback('nope'));
        $this->assertRedirectsToLogin($this->controller()->openidCallback());
        $this->assertNull($this->session->get('php-censor-login-error'));
    }

    #[DataProvider('provideNumericProviderKeyRedirectsToLoginCases')]
    public function testNumericProviderKeyRedirectsToLogin(string $action): void
    {
        $this->provider->getAuthorizationUrl(Argument::cetera())->shouldNotBeCalled();
        $this->provider->handleCallback(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->handleAction($action, [123]));
        $this->assertNull($this->session->get('php-censor-login-error'));
    }

    /**
     * The router casts numeric path segments to int ("session/openid-login/123").
     *
     * @return array<string, array{string}>
     */
    public static function provideNumericProviderKeyRedirectsToLoginCases(): iterable
    {
        return [
            'login' => ['openidLogin'],
            'callback' => ['openidCallback'],
        ];
    }

    public function testOpenidCallbackSuccessSetsSessionUser(): void
    {
        $user = $this->prophesize(User::class);
        $user->getId()->willReturn(42);

        $request = new Request(['code' => 'c', 'state' => 's']);
        $this->provider
            ->handleCallback($request, APP_URL . 'session/openid-callback/authentik', $this->session)
            ->shouldBeCalledOnce()
            ->willReturn($user->reveal())
        ;

        $this->session->set('php-censor-login-redirect', 'project/view/3');
        $this->session->start();
        $oldId = $this->session->getId();

        $response = $this->controller($request)->openidCallback('authentik');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(APP_URL . 'project/view/3', $response->getTargetUrl());
        $this->assertSame(42, $this->session->get('php-censor-user-id'));
        $this->assertNotSame($oldId, $this->session->getId(), 'session id must be regenerated');
        $this->assertNull($this->session->get('php-censor-login-error'));
    }

    public function testOpenidCallbackAccessDeniedShowsDedicatedMessage(): void
    {
        $this->provider
            ->handleCallback(Argument::cetera())
            ->willThrow(new AccessDeniedException('openid_error_not_allowed', 'group mismatch'))
        ;
        // already logged by the provider: the controller must stay silent
        $this->logger->error(Argument::cetera())->shouldNotBeCalled();
        $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->openidCallback('authentik'));
        $this->assertSame(
            'Your account is not allowed to access PHP Censor.',
            $this->session->get('php-censor-login-error')
        );
        $this->assertNull($this->session->get('php-censor-user-id'));
    }

    public function testOpenidCallbackUnexpectedThrowableShowsGenericMessage(): void
    {
        $this->provider
            ->handleCallback(Argument::cetera())
            ->willThrow(new TypeError('boom'))
        ;
        $this->logger->error(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->openidCallback('authentik'));
        $this->assertSame(
            'Sign-in via Authentik failed. Please try again.',
            $this->session->get('php-censor-login-error')
        );
        $this->assertNull($this->session->get('php-censor-user-id'));
    }

    public function testOpenidCallbackOpenidExceptionShowsGenericMessage(): void
    {
        $this->provider->handleCallback(Argument::cetera())->willThrow(new OpenidException('bad state'));
        $this->logger->error(Argument::cetera())->shouldNotBeCalled();
        $this->logger->warning(Argument::cetera())->shouldNotBeCalled();

        $this->assertRedirectsToLogin($this->controller()->openidCallback('authentik'));
        $this->assertSame(
            'Sign-in via Authentik failed. Please try again.',
            $this->session->get('php-censor-login-error')
        );
    }

    public function testLoginShowsAndClearsErrorAndRendersButtons(): void
    {
        $this->session->set('php-censor-login-error', 'Bad <thing>');
        $this->provider->getLabel()->willReturn('Auth<entik>');

        $html = $this->controller()->handleAction('login', [])->getContent();

        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('Bad &lt;thing&gt;', $html);
        $this->assertStringNotContainsString('Bad <thing>', $html);
        $this->assertStringContainsString('href="' . APP_URL . 'session/openid-login/authentik"', $html);
        $this->assertStringContainsString('Sign in with Auth&lt;entik&gt;', $html);
        $this->assertNull($this->session->get('php-censor-login-error'));

        $again = $this->controller()->handleAction('login', [])->getContent();
        $this->assertStringNotContainsString('Bad &lt;thing&gt;', $again);
    }

    public function testFormLoginRefusedForOpenidAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setProviderKey('authentik');
        $user->setHash(password_hash('secret', \PASSWORD_DEFAULT));
        $this->userStore->getByEmailOrName('jane@example.com')->willReturn($user);
        $this->userStore->getByRememberKey(Argument::cetera())->willReturn(null);

        $this->session->set('csrf_tokens', ['login_form' => 'tok']);
        $request = new Request([], [
            'login_form' => 'tok',
            'email' => 'jane@example.com',
            'password' => 'secret',
        ]);
        $request->setMethod('POST');

        $internal = new Internal($this->storeRegistry, 'internal', ['type' => 'internal']);
        $controller = $this->controller($request, ['internal' => $internal]);
        $response = $controller->handleAction('login', []);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('alert-danger', $response->getContent());
        $this->assertNull($this->session->get('php-censor-user-id'));
    }

    public function testRememberKeyIgnoredForPasswordLockedAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setId(5);
        $user->setProviderKey('authentik');
        $this->userStore->getByRememberKey('the-remember-key')->willReturn($user);

        $request = new Request([], [], [], ['remember_key' => 'the-remember-key']);
        $response = $this->controller($request)->handleAction('login', []);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('session/openid-login/authentik', $response->getContent());
        $this->assertNull($this->session->get('php-censor-user-id'));
    }

    public function testRememberKeyStillLogsInLocalAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setId(6);
        $user->setProviderKey('internal');
        $this->userStore->getByRememberKey('the-remember-key')->willReturn($user);

        $request = new Request([], [], [], ['remember_key' => 'the-remember-key']);
        $internal = new Internal($this->storeRegistry, 'internal', ['type' => 'internal']);
        $response = $this->controller($request, ['internal' => $internal])->handleAction('login', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(6, $this->session->get('php-censor-user-id'));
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
            'email' => 'alice@example.com',
            'password' => 'wrong',
        ]);

        $response = $this->controller($request, ['ldap' => $ldap->reveal()])->handleAction('login', []);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertNull($this->session->get('php-censor-user-id'));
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
            'email' => 'alice@example.com',
            'password' => 'wrong',
        ]);

        $this->controller($request, ['ldap' => $ldap->reveal()])->handleAction('login', []);

        $this->assertNull($this->session->get('php-censor-user-id'));
    }

    private function postRequest(array $post): Request
    {
        $request = new Request([], $post);
        $request->setMethod('POST');

        return $request;
    }

    public function testForgotPasswordForOpenidAccountSendsNoEmail(): void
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
            ->getContent()
        ;

        $this->assertStringContainsString(htmlspecialchars(Lang::get('reset_openid_account')), $html);
        $this->assertStringNotContainsString(Lang::get('reset_emailed'), $html);
    }

    public function testResetPasswordRefusedForOpenidAccount(): void
    {
        $user = new User($this->storeRegistry);
        $user->setId(7);
        $user->setProviderKey('authentik');
        $user->setHash('h');
        $this->userStore->getById(7)->willReturn($user);
        $this->userStore->save(Argument::any())->shouldNotBeCalled();

        $key = md5(date('Y-m-d') . 'h');
        $html = $this
            ->controller($this->postRequest(['password' => 'newpass']))
            ->handleAction('resetPassword', ['userId' => 7, 'key' => $key])
            ->getContent()
        ;

        $this->assertStringContainsString(htmlspecialchars(Lang::get('reset_invalid')), $html);
        $this->assertNull($this->session->get('php-censor-user-id'));
        $this->assertSame('h', $user->getHash());
    }

    public function testResetPasswordUnknownUserDoesNotCrash(): void
    {
        $this->userStore->getById(999)->willReturn(null);

        $html = $this
            ->controller($this->postRequest(['password' => 'x']))
            ->handleAction('resetPassword', ['userId' => 999, 'key' => 'abc'])
            ->getContent()
        ;

        $this->assertStringContainsString(htmlspecialchars(Lang::get('reset_invalid')), $html);
        $this->assertNull($this->session->get('php-censor-user-id'));
    }
}
