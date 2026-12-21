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
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use function file_put_contents;
use function password_hash;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * @internal
 */
class SessionControllerLoginThrottleTest extends TestCase
{
    use ProphecyTrait;

    private string $configurationPath;
    private Session $session;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

    /** @var ObjectProphecy<UserStore> */
    private $userStore;

    #[Override]
    protected function setUp(): void
    {
        $this->clearThrottle();

        $this->configurationPath = (string) tempnam(sys_get_temp_dir(), 'php-censor-config');
        file_put_contents(
            $this->configurationPath,
            "php-censor:\n  security:\n    login_throttle:\n      max_attempts: 2\n      window: 900\n"
        );
        $this->configuration = new Configuration($this->configurationPath);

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

        $user = new User($this->storeRegistry);
        $user->setId(7);
        $user->setName('Jane');
        $user->setEmail('jane@example.com');
        $user->setProviderKey('internal');
        $user->setHash(password_hash('secret', \PASSWORD_DEFAULT));
        $user->setIsAdmin(false);

        $this->userStore->getByEmailOrName('jane@example.com')->willReturn($user);
        $this->userStore->save(Argument::any())->willReturnArgument(0);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->clearThrottle();
        unlink($this->configurationPath);
    }

    private function clearThrottle(): void
    {
        new FilesystemAdapter('login-throttle', 0, RUNTIME_DIR . 'cache')->clear();
    }

    private function login(string $password, string $clientIp = '192.0.2.10'): mixed
    {
        $request = new Request([], [
            CsrfTokenManager::FIELD_NAME => new CsrfTokenManager($this->session)->getToken(),
            'email' => 'jane@example.com',
            'password' => $password,
        ], [], [], [], ['REMOTE_ADDR' => $clientIp]);
        $request->setMethod('POST');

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

        return $controller->handleAction('login', []);
    }

    public function testCorrectPasswordIsRefusedAfterTooManyFailures(): void
    {
        $this->login('wrong');
        $this->login('wrong');

        $response = $this->login('secret');

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertNull($this->session->get('php-censor-user-id'));

        $response = $this->login('secret', '192.0.2.11');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(7, $this->session->get('php-censor-user-id'));
    }

    public function testSuccessfulLoginResetsTheCounter(): void
    {
        $this->login('wrong');
        $this->login('secret');
        $this->session->remove('php-censor-user-id');
        $this->login('wrong');

        $response = $this->login('secret');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(7, $this->session->get('php-censor-user-id'));
    }
}
