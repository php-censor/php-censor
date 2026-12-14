<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Controller;

use Override;
use PHPCensor\Configuration;
use PHPCensor\Controller\UserController;
use PHPCensor\DatabaseManager;
use PHPCensor\Form\Element\Csrf;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Service\UserService;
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

/**
 * @internal
 */
class UserControllerEditTest extends TestCase
{
    use ProphecyTrait;

    private Session $session;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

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
        $this->userStore = $this->prophesize(UserStore::class);
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;
        $this->storeRegistry->method('get')->willReturn($this->userStore->reveal());

        Lang::init($this->configuration, $this->storeRegistry, 'en');

        $this->session = new Session(new MockArraySessionStorage());
        $this->userStore->save(Argument::any())->willReturnArgument(0);
    }

    private function user(int $id, bool $admin): User
    {
        $user = new User($this->storeRegistry);
        $user->setId($id);
        $user->setName('Jane');
        $user->setEmail('jane' . $id . '@example.com');
        $user->setProviderKey('internal');
        $user->setHash('original-hash');
        $user->setIsAdmin($admin);
        $user->setLanguage('fr');
        $user->setPerPage(50);

        $this->userStore->getById($id)->willReturn($user);

        return $user;
    }

    private function controller(array $post): UserController
    {
        $request = new Request([], $post);
        $request->setMethod('POST');

        $userStore = $this->userStore->reveal();

        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session) extends UserController {
            #[Override]
            public function init(): void
            {
                $this->userStore = $this->storeRegistry->get('User');
                $this->userService = new UserService($this->storeRegistry, $this->userStore);
                $this->authentication = new Service($this->configuration, $this->storeRegistry, [
                    'internal' => new Internal($this->storeRegistry, 'internal', ['type' => 'internal']),
                ]);
                $this->className = 'User';
                $this->layout = new class('layout') extends View {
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

    private function csrfToken(string $formName): string
    {
        // Rendering the field stores a token in the session, as the edit form does.
        $csrf = new Csrf($this->session, $formName);
        $csrf->render();

        return (string) $csrf->getValue();
    }

    public function testAdminEditKeepsTheUserPreferences(): void
    {
        $this->user(1, true);
        $edited = $this->user(2, false);
        $this->session->set('php-censor-user-id', 1);

        $response = $this->controller([
            'user_form' => $this->csrfToken('user_form'),
            'name' => 'Jane Doe',
            'email' => 'jane2@example.com',
            'password' => '',
        ])->handleAction('edit', [2]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('Jane Doe', $edited->getName());
        $this->assertSame('fr', $edited->getLanguage());
        $this->assertSame(50, $edited->getPerPage());
    }

    public function testUserEditingOwnAccountKeepsPreferences(): void
    {
        $edited = $this->user(2, false);
        $this->session->set('php-censor-user-id', 2);

        $response = $this->controller([
            'user_form' => $this->csrfToken('user_form'),
            'name' => 'Jane Doe',
            'email' => 'jane2@example.com',
            'password' => '',
        ])->handleAction('edit', [2]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('fr', $edited->getLanguage());
        $this->assertSame(50, $edited->getPerPage());
    }
}
