<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Controller;

use Override;
use PHPCensor\Configuration;
use PHPCensor\Controller\UserController;
use PHPCensor\DatabaseManager;
use PHPCensor\Exception\HttpException\ForbiddenException;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Security\CsrfTokenManager;
use PHPCensor\Service\UserService;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPCensor\View;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use function array_merge;

/**
 * @internal
 */
class UserControllerProfileTest extends TestCase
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

        $this->user = new User($this->storeRegistry);
        $this->user->setId(1);
        $this->user->setName('Jane');
        $this->user->setEmail('jane@example.com');
        $this->user->setProviderKey('internal');
        $this->user->setHash('original-hash');
        $this->user->setIsAdmin(false);
        $this->user->setLanguage('fr');
        $this->user->setPerPage(50);

        $this->userStore->getById(1)->willReturn($this->user);
        $this->session->set('php-censor-user-id', 1);
    }

    private function controller(array $post): UserController
    {
        $request = new Request([], $post);
        $request->setMethod('POST');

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

    private function issueToken(): string
    {
        return new CsrfTokenManager($this->session)->getToken();
    }

    private function post(array $extra): array
    {
        return array_merge([
            'name' => 'Mallory',
            'email' => 'mallory@example.com',
            'password' => 'pwned',
            'language' => 'en',
            'per_page' => '10',
        ], $extra);
    }

    public function testProfileIsUpdatedWithAValidToken(): void
    {
        $this->userStore->save(Argument::any())->shouldBeCalled()->willReturnArgument(0);

        $html = $this->controller($this->post([CsrfTokenManager::FIELD_NAME => $this->issueToken()]))
            ->handleAction('profile', [])
            ->getContent()
        ;

        $this->assertSame('Mallory', $this->user->getName());
        $this->assertSame('mallory@example.com', $this->user->getEmail());
        $this->assertSame(10, $this->user->getPerPage());
        $this->assertStringContainsString(Lang::get('your_details_updated'), $html);
    }

    public function testProfileIsNotUpdatedWithoutToken(): void
    {
        $this->userStore->save(Argument::any())->shouldNotBeCalled();

        try {
            $this->controller($this->post([]))->handleAction('profile', []);
            $this->fail('Expected ForbiddenException was not thrown.');
        } catch (ForbiddenException) {
            $this->assertUserUnchanged();
        }
    }

    public function testProfileIsNotUpdatedWithAForgedToken(): void
    {
        $this->issueToken();
        $this->userStore->save(Argument::any())->shouldNotBeCalled();

        try {
            $this->controller($this->post([CsrfTokenManager::FIELD_NAME => 'forged']))->handleAction('profile', []);
            $this->fail('Expected ForbiddenException was not thrown.');
        } catch (ForbiddenException) {
            $this->assertUserUnchanged();
        }
    }

    private function assertUserUnchanged(): void
    {
        $this->assertSame('Jane', $this->user->getName());
        $this->assertSame('jane@example.com', $this->user->getEmail());
        $this->assertSame('original-hash', $this->user->getHash());
        $this->assertSame('fr', $this->user->getLanguage());
        $this->assertSame(50, $this->user->getPerPage());
    }
}
