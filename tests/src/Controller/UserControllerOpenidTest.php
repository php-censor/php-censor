<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Controller;

use PHPCensor\Configuration;
use PHPCensor\Controller\UserController;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Service\UserService;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPCensor\View;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class TestableUserController extends UserController
{
    public function setUp(UserStore $userStore, Service $authentication): void
    {
        $this->userStore      = $userStore;
        $this->authentication = $authentication;
        $this->userService    = new UserService($this->storeRegistry, $userStore);
        $this->className      = 'User';
        $this->layout         = new class ('layout') extends View {
            #[\Override]
            public function render(): string
            {
                return (string) $this->content;
            }
        };
    }

    #[\Override]
    public function init(): void
    {
    }

    /** @var array<int, \DateTime|null> */
    public array $fakeSsoLastLogins = [];

    #[\Override]
    protected function ssoLastLogins(): array
    {
        return $this->fakeSsoLastLogins;
    }
}

class UserControllerOpenidTest extends TestCase
{
    use ProphecyTrait;

    private Session $session;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

    /** @var \Prophecy\Prophecy\ObjectProphecy<UserStore> */
    private $userStore;

    #[\Override]
    protected function setUp(): void
    {
        $this->configuration = new Configuration('');
        $databaseManager     = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub();
        $this->userStore     = $this->prophesize(UserStore::class);
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub();
        $this->storeRegistry->method('get')->willReturn($this->userStore->reveal());

        Lang::init($this->configuration, $this->storeRegistry, 'en');

        $this->session = new Session(new MockArraySessionStorage());
        $this->userStore->save(Argument::any())->willReturnArgument(0);
    }

    private function user(int $id, string $providerKey, bool $admin = false): User
    {
        $user = new User($this->storeRegistry);
        $user->setId($id);
        $user->setName('Jane');
        $user->setEmail('jane@example.com');
        $user->setProviderKey($providerKey);
        $user->setHash('original-hash');
        $user->setIsAdmin($admin);
        $user->setLanguage('en');
        $user->setPerPage(25);

        $this->userStore->getById($id)->willReturn($user);

        return $user;
    }

    private function authService(): Service
    {
        $provider = $this->prophesize(RedirectProviderInterface::class);
        $provider->getKey()->willReturn('authentik');
        $provider->getLabel()->willReturn('Authentik');
        $provider->checkRequirements()->shouldBeCalled();

        return new Service($this->configuration, $this->storeRegistry, ['authentik' => $provider->reveal()]);
    }

    private function passwordOnlyAuthService(): Service
    {
        return new Service($this->configuration, $this->storeRegistry, [
            'internal' => new Internal($this->storeRegistry, 'internal', ['type' => 'internal']),
        ]);
    }

    private function controller(array $post, ?Service $authentication = null): TestableUserController
    {
        $request = new Request([], $post);
        $request->setMethod('POST');

        $controller = new TestableUserController(
            $this->configuration,
            $this->storeRegistry,
            $request,
            $this->session
        );
        $controller->setUp(
            $this->userStore->reveal(),
            $authentication ?? $this->authService()
        );

        return $controller;
    }

    public function testProfileIgnoresPasswordAndEmailForOpenidAccount(): void
    {
        $user = $this->user(1, 'authentik');
        $this->session->set('php-censor-user-id', 1);

        $response = $this->controller([
            'name'     => 'Jane Doe',
            'email'    => 'attacker@example.com',
            'password' => 'newpass',
            'language' => 'en',
            'per_page' => '50',
        ])->handleAction('profile', []);

        self::assertSame('original-hash', $user->getHash());
        self::assertSame('jane@example.com', $user->getEmail());
        self::assertSame('Jane Doe', $user->getName());
        self::assertSame(50, $user->getPerPage());

        $html = $response->getContent();
        self::assertStringNotContainsString('name="password"', $html);
        self::assertStringNotContainsString('name="email"', $html);
        self::assertStringContainsString('name="name"', $html);
    }

    public function testProfileStillEditableForLocalAccountWithoutRedirectProvider(): void
    {
        $user = $this->user(2, 'internal');
        $this->session->set('php-censor-user-id', 2);

        $response = $this->controller([
            'name'     => 'Jane Doe',
            'email'    => 'new@example.com',
            'password' => 'newpass',
            'language' => 'en',
            'per_page' => '50',
        ], $this->passwordOnlyAuthService())->handleAction('profile', []);

        self::assertSame('new@example.com', $user->getEmail());
        self::assertNotSame('original-hash', $user->getHash());
        self::assertTrue(\password_verify('newpass', $user->getHash()));
        self::assertSame('en', $user->getLanguage());
        self::assertSame(50, $user->getPerPage());

        $html = $response->getContent();
        self::assertStringContainsString('name="password"', $html);
        self::assertStringContainsString('name="email"', $html);
    }

    public function testProfileEmailLockedForLocalNonAdminWhileOpenidConfigured(): void
    {
        $user = $this->user(2, 'internal');
        $this->session->set('php-censor-user-id', 2);

        $response = $this->controller([
            'name'     => 'Jane Doe',
            'email'    => 'alice@example.com',
            'password' => 'newpass',
            'language' => 'en',
            'per_page' => '50',
        ])->handleAction('profile', []);

        self::assertSame('jane@example.com', $user->getEmail());
        self::assertTrue(\password_verify('newpass', $user->getHash()));
        self::assertSame('Jane Doe', $user->getName());
        self::assertSame(50, $user->getPerPage());

        $html = $response->getContent();
        self::assertStringContainsString('name="password"', $html);
        self::assertStringNotContainsString('name="email"', $html);
    }

    public function testProfileEmailLockedForLocalNonAdminWhileOpenidEntryIsBroken(): void
    {
        // A misconfigured OpenID Connect entry is skipped from the login page, but the email lock must not depend on it.
        $broken = $this->prophesize(RedirectProviderInterface::class);
        $broken->checkRequirements()->willThrow(new \RuntimeException('bad config'));
        $authentication = new Service($this->configuration, $this->storeRegistry, [
            'internal'  => new Internal($this->storeRegistry, 'internal', ['type' => 'internal']),
            'authentik' => $broken->reveal(),
        ], new \Psr\Log\NullLogger());
        self::assertSame([], $authentication->getRedirectProviders());

        $user = $this->user(2, 'internal');
        $this->session->set('php-censor-user-id', 2);

        $response = $this->controller([
            'name'     => 'Jane Doe',
            'email'    => 'alice@example.com',
            'language' => 'en',
            'per_page' => '50',
        ], $authentication)->handleAction('profile', []);

        self::assertSame('jane@example.com', $user->getEmail());
        self::assertSame('Jane Doe', $user->getName());
        self::assertStringNotContainsString('name="email"', $response->getContent());
    }

    public function testProfileEmailStillEditableForAdminWhileOpenidConfigured(): void
    {
        $user = $this->user(6, 'internal', true);
        $this->session->set('php-censor-user-id', 6);

        $response = $this->controller([
            'name'     => 'Jane',
            'email'    => 'admin@example.com',
            'language' => 'en',
            'per_page' => '50',
        ])->handleAction('profile', []);

        self::assertSame('admin@example.com', $user->getEmail());
        self::assertStringContainsString('name="email"', $response->getContent());
    }

    public function testAdminEditIgnoresPasswordForOpenidAccount(): void
    {
        $admin = $this->user(4, 'internal', true);
        $this->session->set('php-censor-user-id', 4);
        $this->session->set('csrf_tokens', ['user_form' => 'tok']);

        $target = $this->user(3, 'authentik');
        $response = $this->controller([
            'user_form' => 'tok',
            'name'      => 'Renamed',
            'email'     => 'jane@example.com',
            'password'  => 'newpass',
        ])->handleAction('edit', ['userId' => 3]);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('original-hash', $target->getHash());
        self::assertSame('Renamed', $target->getName());
        self::assertSame('original-hash', $admin->getHash());
    }

    public function testAdminEditFormHasNoPasswordFieldForOpenidAccount(): void
    {
        $this->user(3, 'authentik');
        $this->user(4, 'internal', true);
        $this->session->set('php-censor-user-id', 4);

        $request    = new Request();
        $controller = new TestableUserController(
            $this->configuration,
            $this->storeRegistry,
            $request,
            $this->session
        );
        $controller->setUp($this->userStore->reveal(), $this->authService());

        $html = $controller->handleAction('edit', ['userId' => 3])->getContent();

        self::assertStringNotContainsString('name="password"', $html);
        self::assertStringContainsString('name="email"', $html);
    }

    public function testAdminEditStillChangesPasswordForLocalAccount(): void
    {
        $target = $this->user(5, 'internal');
        $this->user(4, 'internal', true);
        $this->session->set('php-censor-user-id', 4);
        $this->session->set('csrf_tokens', ['user_form' => 'tok']);

        $this->controller([
            'user_form' => 'tok',
            'name'      => 'Jane',
            'email'     => 'jane@example.com',
            'password'  => 'newpass',
        ])->handleAction('edit', ['userId' => 5]);

        self::assertTrue(\password_verify('newpass', $target->getHash()));
    }

    public function testProfileLockedForUnknownProviderKey(): void
    {
        $user = $this->user(8, 'removed-idp');
        $this->session->set('php-censor-user-id', 8);

        $this->controller(['name' => 'Jane', 'email' => 'x@example.com', 'password' => 'p'])
            ->handleAction('profile', []);

        self::assertSame('original-hash', $user->getHash());
        self::assertSame('jane@example.com', $user->getEmail());
    }

    /**
     * @param array<int, \DateTime|null> $lastLogins
     */
    private function userList(int $currentUserId, array $lastLogins): string
    {
        $sso = $this->user(3, 'authentik');
        $sso->setEmail('sso@example.com');
        $linked = $this->user(5, 'internal');
        $linked->setEmail('linked@example.com');
        $admin = $this->user(4, 'internal', true);
        $admin->setEmail('admin@example.com');
        $this->userStore->getWhere([], 1000, 0, ['email' => 'ASC'])
            ->willReturn(['items' => [$admin, $linked, $sso], 'count' => 3]);
        $this->session->set('php-censor-user-id', $currentUserId);

        $controller = new TestableUserController(
            $this->configuration,
            $this->storeRegistry,
            new Request(),
            $this->session
        );
        $controller->setUp($this->userStore->reveal(), $this->authService());
        $controller->fakeSsoLastLogins = $lastLogins;

        return $controller->handleAction('index', [])->getContent();
    }

    public function testUserListShowsSignInMethodAndLastSsoSignInToAdmins(): void
    {
        $html = $this->userList(4, [
            3 => new \DateTime('2026-12-08 21:55:00'),
            5 => new \DateTime('2026-12-01 08:00:00'),
        ]);

        self::assertStringContainsString('Sign-in method', $html);
        self::assertStringContainsString('Last SSO sign-in', $html);
        // Account created by the OpenID Connect provider: provider label and last sign-in.
        self::assertMatchesRegularExpression('~SSO</span>\s*Authentik\s*</td>\s*<td class="user-last-sso">2026-12-08 21:55~', $html);
        // Local account linked to an identity keeps its key and is flagged as linked.
        self::assertMatchesRegularExpression('~internal\s*<span class="label label-default">SSO linked</span>~', $html);
        self::assertStringContainsString('2026-12-01 08:00', $html);
        // Local account without identity.
        self::assertSame(1, \substr_count($html, 'SSO linked'));
        self::assertSame(1, \substr_count($html, '&ndash;'));
    }

    public function testUserListHidesSignInColumnsFromNonAdmins(): void
    {
        $html = $this->userList(5, [3 => new \DateTime('2026-12-08 21:55:00')]);

        self::assertStringNotContainsString('Sign-in method', $html);
        self::assertStringNotContainsString('user-last-sso', $html);
        self::assertStringNotContainsString('2026-12-08', $html);
    }

    public function testUserListEscapesEmails(): void
    {
        $evil = $this->user(9, 'internal');
        $evil->setEmail('"<img/src=x>"@example.com');
        $admin = $this->user(4, 'internal', true);
        $this->userStore->getWhere([], 1000, 0, ['email' => 'ASC'])
            ->willReturn(['items' => [$admin, $evil], 'count' => 2]);
        $this->session->set('php-censor-user-id', 4);

        $controller = new TestableUserController(
            $this->configuration,
            $this->storeRegistry,
            new Request(),
            $this->session
        );
        $controller->setUp($this->userStore->reveal(), $this->authService());

        $html = $controller->handleAction('index', [])->getContent();

        self::assertStringNotContainsString('<img/src=x>', $html);
    }
}
