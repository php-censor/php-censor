<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Controller;

use Override;
use PHPCensor\BuildFactory;
use PHPCensor\Configuration;
use PHPCensor\Controller\BuildController;
use PHPCensor\Controller\GroupController;
use PHPCensor\Controller\ProjectController;
use PHPCensor\Controller\SecretController;
use PHPCensor\Controller\SessionController;
use PHPCensor\Controller\UserController;
use PHPCensor\DatabaseManager;
use PHPCensor\Exception\HttpException\ForbiddenException;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Model\ProjectGroup;
use PHPCensor\Model\Secret;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Security\CsrfTokenManager;
use PHPCensor\Service\BuildService;
use PHPCensor\Service\ProjectService;
use PHPCensor\Service\UserService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\ProjectGroupStore;
use PHPCensor\Store\ProjectStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPCensor\View;
use PHPUnit\Framework\Attributes\DataProvider;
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
 * Verifies #[RequirePost] and unified CSRF protection across all protected web controllers.
 *
 * @internal
 */
class ControllerCsrfProtectionTest extends TestCase
{
    use ProphecyTrait;

    private static ?string $passwordHash = null;

    private Session $session;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

    /** @var ObjectProphecy<UserStore> */
    private $userStore;

    /** @var ObjectProphecy<ProjectGroupStore> */
    private $groupStore;

    /** @var ObjectProphecy<SecretStore> */
    private $secretStore;

    /** @var ObjectProphecy<ProjectStore> */
    private $projectStore;

    /** @var ObjectProphecy<BuildStore> */
    private $buildStore;

    /** @var ObjectProphecy<BuildFactory> */
    private $buildFactory;

    /** @var ObjectProphecy<BuildService> */
    private $buildService;

    /** @var ObjectProphecy<ProjectService> */
    private $projectService;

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
        $this->groupStore = $this->prophesize(ProjectGroupStore::class);
        $this->secretStore = $this->prophesize(SecretStore::class);
        $this->projectStore = $this->prophesize(ProjectStore::class);
        $this->buildStore = $this->prophesize(BuildStore::class);
        $environmentStore = $this->prophesize(EnvironmentStore::class);
        $environmentStore->getByProjectId(Argument::any())->willReturn(['items' => []]);
        $this->buildFactory = $this->prophesize(BuildFactory::class);
        $this->buildService = $this->prophesize(BuildService::class);
        $this->projectService = $this->prophesize(ProjectService::class);

        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;
        $this->storeRegistry->method('get')->willReturnMap([
            ['User', $this->userStore->reveal()],
            ['ProjectGroup', $this->groupStore->reveal()],
            ['Secret', $this->secretStore->reveal()],
            ['Project', $this->projectStore->reveal()],
            ['Build', $this->buildStore->reveal()],
            ['Environment', $environmentStore->reveal()],
        ]);

        Lang::init($this->configuration, $this->storeRegistry, 'en');

        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
    }

    private function createUser(int $id, bool $isAdmin): User
    {
        $user = new User($this->storeRegistry);
        $user->setId($id);
        $user->setName('User ' . $id);
        $user->setEmail('user' . $id . '@example.com');
        $user->setProviderKey('internal');
        self::$passwordHash ??= password_hash('secret', \PASSWORD_DEFAULT);
        $user->setHash(self::$passwordHash);
        $user->setIsAdmin($isAdmin);

        $this->userStore->getById($id)->willReturn($user);

        return $user;
    }

    private function logInAdmin(): User
    {
        $admin = $this->createUser(1, true);
        $this->session->set('php-censor-user-id', 1);

        return $admin;
    }

    /**
     * @param array<string, mixed>  $post
     * @param array<string, string> $headers
     */
    private function makeRequest(string $method, array $post = [], array $headers = []): Request
    {
        $request = new Request([], $post);
        $request->setMethod($method);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    private function makeLayout(): View
    {
        return new class('layout') extends View {
            #[Override]
            public function render(): string
            {
                return (string) $this->content;
            }
        };
    }

    private function userController(Request $request): UserController
    {
        $layout = $this->makeLayout();
        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session, $layout) extends UserController {
            public function __construct(
                Configuration $configuration,
                StoreRegistry $storeRegistry,
                Request $request,
                Session $session,
                private readonly View $testLayout,
            ) {
                parent::__construct($configuration, $storeRegistry, $request, $session);
            }

            #[Override]
            public function init(): void
            {
                $this->userStore = $this->storeRegistry->get('User');
                $this->userService = new UserService($this->storeRegistry, $this->userStore);
                $this->authentication = new Service($this->configuration, $this->storeRegistry, []);
                $this->className = 'User';
                $this->layout = $this->testLayout;
            }
        };
        $controller->init();

        return $controller;
    }

    private function groupController(Request $request): GroupController
    {
        $layout = $this->makeLayout();
        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session, $layout) extends GroupController {
            public function __construct(
                Configuration $configuration,
                StoreRegistry $storeRegistry,
                Request $request,
                Session $session,
                private readonly View $testLayout,
            ) {
                parent::__construct($configuration, $storeRegistry, $request, $session);
            }

            #[Override]
            public function init(): void
            {
                $this->groupStore = $this->storeRegistry->get('ProjectGroup');
                $this->className = 'Group';
                $this->layout = $this->testLayout;
            }
        };
        $controller->init();

        return $controller;
    }

    private function secretController(Request $request): SecretController
    {
        $layout = $this->makeLayout();
        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session, $layout) extends SecretController {
            public function __construct(
                Configuration $configuration,
                StoreRegistry $storeRegistry,
                Request $request,
                Session $session,
                private readonly View $testLayout,
            ) {
                parent::__construct($configuration, $storeRegistry, $request, $session);
            }

            #[Override]
            public function init(): void
            {
                $this->secretStore = $this->storeRegistry->get('Secret');
                $this->className = 'Secret';
                $this->layout = $this->testLayout;
            }
        };
        $controller->init();

        return $controller;
    }

    private function buildController(Request $request): BuildController
    {
        $layout = $this->makeLayout();
        $buildFactory = $this->buildFactory->reveal();
        $buildService = $this->buildService->reveal();
        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session, $layout, $buildFactory, $buildService) extends BuildController {
            public function __construct(
                Configuration $configuration,
                StoreRegistry $storeRegistry,
                Request $request,
                Session $session,
                private readonly View $testLayout,
                private readonly BuildFactory $testBuildFactory,
                private readonly BuildService $testBuildService,
            ) {
                parent::__construct($configuration, $storeRegistry, $request, $session);
            }

            #[Override]
            public function init(): void
            {
                $this->buildStore = $this->storeRegistry->get('Build');
                $this->projectStore = $this->storeRegistry->get('Project');
                $this->buildFactory = $this->testBuildFactory;
                $this->buildService = $this->testBuildService;
                $this->className = 'Build';
                $this->layout = $this->testLayout;
            }
        };
        $controller->init();

        return $controller;
    }

    private function projectController(Request $request): ProjectController
    {
        $layout = $this->makeLayout();
        $buildFactory = $this->buildFactory->reveal();
        $buildService = $this->buildService->reveal();
        $projectService = $this->projectService->reveal();
        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session, $layout, $buildFactory, $buildService, $projectService) extends ProjectController {
            public function __construct(
                Configuration $configuration,
                StoreRegistry $storeRegistry,
                Request $request,
                Session $session,
                private readonly View $testLayout,
                private readonly BuildFactory $testBuildFactory,
                private readonly BuildService $testBuildService,
                private readonly ProjectService $testProjectService,
            ) {
                parent::__construct($configuration, $storeRegistry, $request, $session);
            }

            #[Override]
            public function init(): void
            {
                $this->buildStore = $this->storeRegistry->get('Build');
                $this->projectStore = $this->storeRegistry->get('Project');
                $this->buildFactory = $this->testBuildFactory;
                $this->buildService = $this->testBuildService;
                $this->projectService = $this->testProjectService;
                $this->className = 'Project';
                $this->layout = $this->testLayout;
            }
        };
        $controller->init();

        return $controller;
    }

    private function sessionController(Request $request): SessionController
    {
        $layout = $this->makeLayout();
        $controller = new class($this->configuration, $this->storeRegistry, $request, $this->session, $layout) extends SessionController {
            public function __construct(
                Configuration $configuration,
                StoreRegistry $storeRegistry,
                Request $request,
                Session $session,
                private readonly View $testLayout,
            ) {
                parent::__construct($configuration, $storeRegistry, $request, $session);
            }

            #[Override]
            public function init(): void
            {
                $this->userStore = $this->storeRegistry->get('User');
                $this->authentication = new Service($this->configuration, $this->storeRegistry, [
                    'internal' => new Internal($this->storeRegistry, 'internal', ['type' => 'internal']),
                ]);
                $this->className = 'Session';
                $this->layout = $this->testLayout;
            }
        };
        $controller->init();

        return $controller;
    }

    // --- UserController::delete ---

    public function testUserDeleteRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->createUser(2, false);
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->userStore->delete(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->userController($this->makeRequest('GET'))->handleAction('delete', ['userId' => 2]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testUserDeleteRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        $this->createUser(2, false);
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->userStore->delete(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->userController($this->makeRequest($method, $post, $headers))->handleAction('delete', ['userId' => 2]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testUserDeleteAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $target = $this->createUser(2, false);
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->userStore->delete($target)->willReturn(true)->shouldBeCalledOnce();

        $response = $this->userController($this->makeRequest('POST', $post, $headers))->handleAction('delete', ['userId' => 2]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    #[DataProvider('addFormInvalidCsrfProvider')]
    public function testUserAddPostRejectsInvalidCsrf(array $post): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->userStore->save(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->userController(
            $this->makeRequest('POST', $post + [
                'email' => 'newuser@example.com',
                'name' => 'New User',
                'password' => 'secret123',
            ])
        )->handleAction('add', []);
    }

    public function testUserAddPostAcceptsValidCsrf(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->userStore->save(
            Argument::that(static fn (User $user): bool => 'newuser@example.com' === $user->getEmail() && 'New User' === $user->getName())
        )->willReturnArgument(0)->shouldBeCalledOnce();

        $response = $this->userController(
            $this->makeRequest('POST', [
                CsrfTokenManager::FIELD_NAME => 'valid-token',
                'email' => 'newuser@example.com',
                'name' => 'New User',
                'password' => 'secret123',
            ])
        )->handleAction('add', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('user', $response->getTargetUrl());
    }

    // --- GroupController::delete & edit ---

    public function testGroupDeleteRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->groupStore->getById(Argument::any())->shouldNotBeCalled();
        $this->groupStore->delete(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->groupController($this->makeRequest('GET'))->handleAction('delete', ['groupId' => 5]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testGroupDeleteRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->groupStore->delete(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->groupController($this->makeRequest($method, $post, $headers))->handleAction('delete', ['groupId' => 5]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testGroupDeleteAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $group = new ProjectGroup($this->storeRegistry);
        $group->setId(5);
        $this->groupStore->getById(5)->willReturn($group);
        $this->groupStore->delete($group)->willReturn(true)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->groupController($this->makeRequest('POST', $post, $headers))->handleAction('delete', ['groupId' => 5]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testGroupEditPostRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->groupStore->save(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->groupController($this->makeRequest($method, $post + ['title' => 'New Group'], $headers))->handleAction('edit', []);
    }

    public function testGroupEditPostAcceptsValidCsrf(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->groupStore->save(Argument::type(ProjectGroup::class))->willReturnArgument(0)->shouldBeCalledOnce();

        $response = $this->groupController(
            $this->makeRequest('POST', [CsrfTokenManager::FIELD_NAME => 'valid-token', 'title' => 'New Group'])
        )->handleAction('edit', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testGroupEditGetRendersUnifiedCsrfField(): void
    {
        $this->logInAdmin();

        $html = (string) $this->groupController($this->makeRequest('GET'))->handleAction('edit', [])->getContent();
        $token = (string) $this->session->get(CsrfTokenManager::SESSION_KEY);

        $this->assertNotSame('', $token);
        $this->assertStringContainsString('name="_csrf"', $html);
        $this->assertStringContainsString($token, $html);
    }

    // --- SecretController::delete & edit ---

    public function testSecretDeleteRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->secretStore->getById(Argument::any())->shouldNotBeCalled();
        $this->secretStore->delete(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->secretController($this->makeRequest('GET'))->handleAction('delete', ['secretId' => 8]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testSecretDeleteRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->secretStore->delete(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->secretController($this->makeRequest($method, $post, $headers))->handleAction('delete', ['secretId' => 8]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testSecretDeleteAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $secret = new Secret($this->storeRegistry);
        $secret->setId(8);
        $this->secretStore->getById(8)->willReturn($secret);
        $this->secretStore->delete($secret)->willReturn(true)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->secretController($this->makeRequest('POST', $post, $headers))->handleAction('delete', ['secretId' => 8]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testSecretEditPostRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->secretStore->save(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->secretController(
            $this->makeRequest($method, $post + ['name' => 'API_KEY', 'value' => '123'], $headers)
        )->handleAction('edit', []);
    }

    public function testSecretEditPostAcceptsValidCsrf(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->secretStore->save(Argument::type(Secret::class))->willReturnArgument(0)->shouldBeCalledOnce();

        $response = $this->secretController(
            $this->makeRequest('POST', [CsrfTokenManager::FIELD_NAME => 'valid-token', 'name' => 'API_KEY', 'value' => '123'])
        )->handleAction('edit', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testSecretEditGetRendersUnifiedCsrfField(): void
    {
        $this->logInAdmin();

        $html = (string) $this->secretController($this->makeRequest('GET'))->handleAction('edit', [])->getContent();
        $token = (string) $this->session->get(CsrfTokenManager::SESSION_KEY);

        $this->assertNotSame('', $token);
        $this->assertStringContainsString('name="_csrf"', $html);
        $this->assertStringContainsString($token, $html);
    }

    // --- BuildController::delete & rebuild ---

    public function testBuildDeleteRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->buildFactory->getBuildById(Argument::any())->shouldNotBeCalled();
        $this->buildService->deleteBuild(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->buildController($this->makeRequest('GET'))->handleAction('delete', ['buildId' => 11]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testBuildDeleteRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->buildService->deleteBuild(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->buildController($this->makeRequest($method, $post, $headers))->handleAction('delete', ['buildId' => 11]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testBuildDeleteAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $build = new Build($this->storeRegistry);
        $build->setId(11);
        $build->setProjectId(3);
        $this->buildFactory->getBuildById(11)->willReturn($build);
        $this->buildService->deleteBuild($build)->willReturn(true)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->buildController($this->makeRequest('POST', $post, $headers))->handleAction('delete', ['buildId' => 11]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testBuildRebuildRemainsAccessibleViaGet(): void
    {
        $this->logInAdmin();
        $project = new Project($this->storeRegistry);
        $project->setId(3);
        $project->setArchived(false);

        $copy = new Build($this->storeRegistry);
        $copy->setId(11);
        $copy->setProjectId(3);
        $duplicate = new Build($this->storeRegistry);
        $duplicate->setId(12);

        $this->projectStore->getById(3)->willReturn($project);
        $this->buildFactory->getBuildById(11)->willReturn($copy);
        $this->buildService->createDuplicateBuild($copy, Build::SOURCE_MANUAL_REBUILD_WEB)->willReturn($duplicate)->shouldBeCalledOnce();

        $response = $this->buildController($this->makeRequest('GET'))->handleAction('rebuild', ['buildId' => 11]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('build/view/12', $response->getTargetUrl());
    }

    // --- ProjectController::delete, deleteAllBuilds, deleteOldBuilds, clone, build ---

    public function testProjectDeleteRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->projectStore->getById(Argument::any())->shouldNotBeCalled();
        $this->projectService->deleteProject(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest('GET'))->handleAction('delete', ['projectId' => 3]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testProjectDeleteRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->projectService->deleteProject(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest($method, $post, $headers))->handleAction('delete', ['projectId' => 3]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testProjectDeleteAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $project = new Project($this->storeRegistry);
        $project->setId(3);
        $this->projectStore->getById(3)->willReturn($project);
        $this->projectService->deleteProject($project)->willReturn(true)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->projectController($this->makeRequest('POST', $post, $headers))->handleAction('delete', ['projectId' => 3]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testProjectDeleteAllBuildsRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->buildService->deleteAllByProject(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest('GET'))->handleAction('deleteAllBuilds', ['projectId' => 3]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testProjectDeleteAllBuildsRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->buildService->deleteAllByProject(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest($method, $post, $headers))->handleAction('deleteAllBuilds', ['projectId' => 3]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testProjectDeleteAllBuildsAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $this->buildService->deleteAllByProject(3)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->projectController($this->makeRequest('POST', $post, $headers))->handleAction('deleteAllBuilds', ['projectId' => 3]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testProjectDeleteOldBuildsRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->buildService->deleteOldByProject(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest('GET'))->handleAction('deleteOldBuilds', ['projectId' => 3]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testProjectDeleteOldBuildsRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->buildService->deleteOldByProject(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest($method, $post, $headers))->handleAction('deleteOldBuilds', ['projectId' => 3]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testProjectDeleteOldBuildsAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $this->buildService->deleteOldByProject(3)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->projectController($this->makeRequest('POST', $post, $headers))->handleAction('deleteOldBuilds', ['projectId' => 3]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testProjectCloneRejectsGetBeforeSideEffects(): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->projectStore->getById(Argument::any())->shouldNotBeCalled();
        $this->projectStore->save(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest('GET'))->handleAction('clone', ['projectId' => 3]);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testProjectCloneRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $this->logInAdmin();
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->projectStore->save(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController($this->makeRequest($method, $post, $headers))->handleAction('clone', ['projectId' => 3]);
    }

    #[DataProvider('validCsrfProvider')]
    public function testProjectCloneAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->logInAdmin();
        $project = new Project($this->storeRegistry);
        $project->setId(3);
        $project->setTitle('Demo');
        $cloned = new Project($this->storeRegistry);
        $cloned->setId(99);

        $this->projectStore->getById(3)->willReturn($project);
        $this->projectStore->save($project)->willReturn($cloned)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->projectController($this->makeRequest('POST', $post, $headers))->handleAction('clone', ['projectId' => 3]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('project/view/99', $response->getTargetUrl());
    }

    private function stubDefaultProjectGroup(): void
    {
        $group = new ProjectGroup($this->storeRegistry);
        $group->setId(1);
        $group->setTitle('Default');
        $this->groupStore->getWhere([], 100, 0, ['title' => 'ASC'])->willReturn(['items' => [$group]]);
    }

    public function testProjectAddGetRendersUnifiedCsrfField(): void
    {
        $this->logInAdmin();
        $this->stubDefaultProjectGroup();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->projectController($this->makeRequest('GET'))->handleAction('add', []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('name="' . CsrfTokenManager::FIELD_NAME . '"', (string) $response->getContent());
        $this->assertStringContainsString('value="valid-token"', (string) $response->getContent());
    }

    #[DataProvider('addFormInvalidCsrfProvider')]
    public function testProjectAddPostRejectsInvalidCsrf(array $post): void
    {
        $this->logInAdmin();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->projectService->createProject(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->projectController(
            $this->makeRequest('POST', $post + [
                'type' => Project::TYPE_GIT,
                'reference' => 'https://example.com/repo.git',
                'title' => 'New Project',
                'group_id' => '1',
                'ssh_key_action' => ProjectController::SSH_KEY_KEEP,
            ])
        )->handleAction('add', []);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function addFormInvalidCsrfProvider(): iterable
    {
        return [
            'missing token' => [[]],
            'forged body token' => [[CsrfTokenManager::FIELD_NAME => 'forged-token']],
            'array body token' => [[CsrfTokenManager::FIELD_NAME => ['valid-token']]],
        ];
    }

    public function testProjectAddPostAcceptsValidCsrf(): void
    {
        $this->logInAdmin();
        $this->stubDefaultProjectGroup();
        $created = new Project($this->storeRegistry);
        $created->setId(42);

        $this->projectService->createProject(
            'New Project',
            Project::TYPE_GIT,
            'https://example.com/repo.git',
            1,
            Argument::type('array')
        )->willReturn($created)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->projectController(
            $this->makeRequest('POST', [
                CsrfTokenManager::FIELD_NAME => 'valid-token',
                'type' => Project::TYPE_GIT,
                'reference' => 'https://example.com/repo.git',
                'title' => 'New Project',
                'group_id' => '1',
                'ssh_key_action' => ProjectController::SSH_KEY_KEEP,
            ])
        )->handleAction('add', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('project/view/42', $response->getTargetUrl());
    }

    public function testProjectEditPostAcceptsValidCsrf(): void
    {
        $this->logInAdmin();
        $this->stubDefaultProjectGroup();
        $project = new Project($this->storeRegistry);
        $project->setId(3);
        $project->setTitle('Old Project');
        $project->setType(Project::TYPE_GIT);
        $project->setReference('https://example.com/old.git');
        $project->setGroupId(1);

        $this->projectStore->getById(3)->willReturn($project);
        $this->projectService->updateProject(
            $project,
            'Updated Project',
            Project::TYPE_GIT,
            'https://example.com/updated.git',
            Argument::type('array')
        )->willReturn($project)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->projectController(
            $this->makeRequest('POST', [
                CsrfTokenManager::FIELD_NAME => 'valid-token',
                'type' => Project::TYPE_GIT,
                'reference' => 'https://example.com/updated.git',
                'title' => 'Updated Project',
                'group_id' => '1',
                'ssh_key_action' => ProjectController::SSH_KEY_KEEP,
            ])
        )->handleAction('edit', ['projectId' => 3]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('project/view/3', $response->getTargetUrl());
    }

    public function testProjectBuildRemainsAccessibleViaGet(): void
    {
        $admin = $this->logInAdmin();
        $project = new Project($this->storeRegistry);
        $project->setId(3);
        $project->setArchived(false);
        $project->setDefaultBranch('main');

        $build = new Build($this->storeRegistry);
        $build->setId(55);

        $this->projectStore->getById(3)->willReturn($project);
        $this->buildService->createBuild(
            $project,
            null,
            '',
            'main',
            null,
            $admin->getEmail(),
            null,
            Build::SOURCE_MANUAL_WEB,
            $admin->getId(),
            null
        )->willReturn($build)->shouldBeCalledOnce();

        $response = $this->projectController($this->makeRequest('GET'))->handleAction('build', ['projectId' => 3]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('build/view/55', $response->getTargetUrl());
    }

    // --- SessionController::login, forgotPassword, resetPassword, logout ---

    public function testSessionLoginGetRendersUnifiedCsrfField(): void
    {
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->sessionController($this->makeRequest('GET'))->handleAction('login', []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('name="' . CsrfTokenManager::FIELD_NAME . '"', (string) $response->getContent());
        $this->assertStringContainsString('value="valid-token"', (string) $response->getContent());
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testSessionLoginPostRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->userStore->getByEmailOrName(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->sessionController(
            $this->makeRequest($method, $post + ['email' => 'user1@example.com', 'password' => 'secret'], $headers)
        )->handleAction('login', []);
    }

    public function testSessionLoginRotatesCsrfTokenOnSuccess(): void
    {
        $user = $this->createUser(7, false);
        $this->userStore->getByEmailOrName('user7@example.com')->willReturn($user);
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->sessionController(
            $this->makeRequest('POST', [
                CsrfTokenManager::FIELD_NAME => 'valid-token',
                'email' => 'user7@example.com',
                'password' => 'secret',
            ])
        )->handleAction('login', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(7, $this->session->get('php-censor-user-id'));
        $newToken = $this->session->get(CsrfTokenManager::SESSION_KEY);
        $this->assertIsString($newToken);
        $this->assertNotSame('', $newToken);
        $this->assertNotSame('valid-token', $newToken);
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testSessionForgotPasswordPostRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->userStore->getByEmail(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->sessionController(
            $this->makeRequest($method, $post + ['email' => 'user1@example.com'], $headers)
        )->handleAction('forgotPassword', []);
    }

    #[DataProvider('validCsrfProvider')]
    public function testSessionForgotPasswordPostAcceptsValidCsrf(array $post, array $headers): void
    {
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        $this->userStore->getByEmail('missing@example.com')->willReturn(null)->shouldBeCalledOnce();

        $response = $this->sessionController(
            $this->makeRequest('POST', $post + ['email' => 'missing@example.com'], $headers)
        )->handleAction('forgotPassword', []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(Lang::get('reset_no_user_exists'), (string) $response->getContent());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, string>}>
     */
    public static function validCsrfProvider(): iterable
    {
        return [
            'body _csrf field' => [[CsrfTokenManager::FIELD_NAME => 'valid-token'], []],
            'X-CSRF-Token header' => [[], [CsrfTokenManager::HEADER_NAME => 'valid-token']],
        ];
    }

    #[DataProvider('invalidCsrfProvider')]
    public function testSessionResetPasswordPostRejectsInvalidCsrf(string $method, array $post, array $headers, bool $withSessionToken): void
    {
        $user = $this->createUser(7, false);
        $key = md5(date('Y-m-d') . $user->getHash());
        if ($withSessionToken) {
            $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');
        }
        $this->userStore->save(Argument::any())->shouldNotBeCalled();

        $this->expectException(ForbiddenException::class);
        $this->sessionController(
            $this->makeRequest($method, $post + ['password' => 'new-secret'], $headers)
        )->handleAction('resetPassword', ['userId' => 7, 'key' => $key]);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, string>, 3: bool}>
     */
    public static function invalidCsrfProvider(): iterable
    {
        return [
            'missing token' => ['POST', [], [], true],
            'forged body token' => ['POST', [CsrfTokenManager::FIELD_NAME => 'forged-token'], [], true],
            'array body token' => ['POST', [CsrfTokenManager::FIELD_NAME => ['valid-token']], [], true],
            'empty body token without session token' => ['POST', [CsrfTokenManager::FIELD_NAME => ''], [], false],
            'forged header token' => ['POST', [], [CsrfTokenManager::HEADER_NAME => 'forged-token'], true],
            'forged body overrides valid header' => ['POST', [CsrfTokenManager::FIELD_NAME => 'forged'], [CsrfTokenManager::HEADER_NAME => 'valid-token'], true],
        ];
    }

    public function testSessionResetPasswordPostAcceptsValidCsrfAndRotatesToken(): void
    {
        $user = $this->createUser(7, false);
        $key = md5(date('Y-m-d') . $user->getHash());
        $this->userStore->save($user)->willReturn($user)->shouldBeCalledOnce();
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->sessionController(
            $this->makeRequest('POST', [
                CsrfTokenManager::FIELD_NAME => 'valid-token',
                'password' => 'new-secret',
            ])
        )->handleAction('resetPassword', ['userId' => 7, 'key' => $key]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(7, $this->session->get('php-censor-user-id'));
        $this->assertNotSame('valid-token', $this->session->get(CsrfTokenManager::SESSION_KEY));
    }

    public function testSessionLogoutRemainsAccessibleViaGetAndClearsCsrfToken(): void
    {
        $this->session->set('php-censor-user-id', 7);
        $this->session->set(CsrfTokenManager::SESSION_KEY, 'valid-token');

        $response = $this->sessionController($this->makeRequest('GET'))->handleAction('logout', []);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertNull($this->session->get('php-censor-user-id'));
        $this->assertNull($this->session->get(CsrfTokenManager::SESSION_KEY));
    }
}
