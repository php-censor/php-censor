<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Controller;

use Override;
use PHPCensor\Configuration;
use PHPCensor\Controller\SessionController;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Security\CsrfTokenManager;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPCensor\View;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use function date;
use function md5;
use function password_hash;

/**
 * The session id must change when a user logs in or out (session fixation).
 *
 * @internal
 */
class SessionControllerSessionIdTest extends TestCase
{
    use ProphecyTrait;

    private Session $session;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

    /** @var ObjectProphecy<UserStore> */
    private $userStore;

    private User $user;

    #[Override]
    protected function setUp(): void
    {
        $this->configuration = new Configuration('');
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;
        $this->userStore = $this->prophesize(UserStore::class);
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;
        $this->storeRegistry->method('get')->willReturn($this->userStore->reveal());

        Lang::init($this->configuration, $this->storeRegistry, 'en');

        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
        $this->userStore->save(Argument::any())->willReturnArgument(0);

        $this->user = new User($this->storeRegistry);
        $this->user->setId(7);
        $this->user->setName('Jane');
        $this->user->setEmail('jane@example.com');
        $this->user->setProviderKey('internal');
        $this->user->setHash(password_hash('secret', \PASSWORD_DEFAULT));
        $this->user->setIsAdmin(false);
    }

    private function controller(Request $request): SessionController
    {
        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session) extends SessionController {
            #[Override]
            public function init(): void
            {
                $this->userStore = $this->storeRegistry->get('User');
                $this->authentication = new Service($this->configuration, $this->storeRegistry, [
                    'internal' => new Internal($this->storeRegistry, 'internal', ['type' => 'internal']),
                ]);
                $this->className = 'Session';
                $this->layout = new class('layoutSession') extends View {
                    #[Override]
                    public function render(): string
                    {
                        return (string) $this->content;
                    }
                };
            }
        };
        $controller->init();

        return $controller;
    }

    private function loginPost(string $password): Request
    {
        $token = new CsrfTokenManager($this->session)->getToken();

        $request = new Request([], [
            CsrfTokenManager::FIELD_NAME => $token,
            'email' => 'jane@example.com',
            'password' => $password,
        ]);
        $request->setMethod('POST');

        return $request;
    }

    public function testFormLoginChangesTheSessionId(): void
    {
        $this->userStore->getByEmailOrName('jane@example.com')->willReturn($this->user);
        $request = $this->loginPost('secret');
        $sessionId = $this->session->getId();
        $csrfToken = $this->session->get(CsrfTokenManager::SESSION_KEY);

        $response = $this->controller($request)->handleAction('login', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(7, $this->session->get('php-censor-user-id'));
        $this->assertNotSame($sessionId, $this->session->getId());
        $this->assertIsString($this->session->get(CsrfTokenManager::SESSION_KEY));
        $this->assertNotSame('', $this->session->get(CsrfTokenManager::SESSION_KEY));
        $this->assertNotSame($csrfToken, $this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testFailedFormLoginKeepsTheSessionId(): void
    {
        $this->userStore->getByEmailOrName('jane@example.com')->willReturn($this->user);
        $request = $this->loginPost('wrong');
        $sessionId = $this->session->getId();
        $csrfToken = $this->session->get(CsrfTokenManager::SESSION_KEY);

        $response = $this->controller($request)->handleAction('login', []);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertNull($this->session->get('php-censor-user-id'));
        $this->assertSame($sessionId, $this->session->getId());
        $this->assertSame($csrfToken, $this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testLoginRedirectSurvivesTheSessionIdChange(): void
    {
        $this->userStore->getByEmailOrName('jane@example.com')->willReturn($this->user);
        $this->session->set('php-censor-login-redirect', 'project/view/3');

        $response = $this->controller($this->loginPost('secret'))->handleAction('login', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('project/view/3', $response->getTargetUrl());
    }

    public function testRememberMeLoginChangesTheSessionId(): void
    {
        $this->userStore->getByRememberKey('remember-key')->willReturn($this->user);
        $request = new Request([], [], [], ['remember_key' => 'remember-key']);
        $sessionId = $this->session->getId();
        $csrfToken = new CsrfTokenManager($this->session)->getToken();

        $response = $this->controller($request)->handleAction('login', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(7, $this->session->get('php-censor-user-id'));
        $this->assertNotSame($sessionId, $this->session->getId());
        $this->assertNotSame($csrfToken, $this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testPasswordResetLoginChangesTheSessionId(): void
    {
        $this->userStore->getById(7)->willReturn($this->user);
        $key = md5(date('Y-m-d') . $this->user->getHash());
        $csrfToken = new CsrfTokenManager($this->session)->getToken();

        $request = new Request([], [
            CsrfTokenManager::FIELD_NAME => $csrfToken,
            'password' => 'new-secret',
        ]);
        $request->setMethod('POST');
        $sessionId = $this->session->getId();

        $response = $this->controller($request)->handleAction('resetPassword', [7, $key]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(7, $this->session->get('php-censor-user-id'));
        $this->assertNotSame($sessionId, $this->session->getId());
        $this->assertNotSame($csrfToken, $this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testLogoutChangesTheSessionId(): void
    {
        $this->session->set('php-censor-user-id', 7);
        $sessionId = $this->session->getId();

        $this->controller(new Request())->handleAction('logout', []);

        $this->assertNull($this->session->get('php-censor-user-id'));
        $this->assertNotSame($sessionId, $this->session->getId());
    }
}
