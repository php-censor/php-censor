<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Service;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\User;
use PHPCensor\Service\UserService;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use function password_hash;
use function password_verify;

/**
 * Unit tests for the ProjectService class.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 *
 * @internal
 */
#[CoversNothing]
class UserServiceTest extends TestCase
{
    private UserService $testedService;
    private UserStore $userStore;
    /**
     * @var ConfigurationInterface&Stub
     */
    private Stub $configuration;
    private DatabaseManager $databaseManager;
    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        $this->configuration = $this->createStub(ConfigurationInterface::class);
        $this->databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$this->databaseManager])
            ->getStub()
        ;

        $this->userStore = $this
            ->getStubBuilder(UserStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;
        $this->userStore
            ->method('save')
            ->willReturnArgument(0)
        ;

        $this->testedService = new UserService($this->storeRegistry, $this->userStore);
    }

    public function testExecuteCreateNonAdminUser(): void
    {
        $user = $this->testedService->createUser(
            'Test',
            'test@example.com',
            'internal',
            ['type' => 'internal'],
            'testing',
            false
        );

        $this->assertSame('Test', $user->getName());
        $this->assertSame('test@example.com', $user->getEmail());
        $this->assertFalse($user->getIsAdmin());
        $this->assertTrue(password_verify('testing', $user->getHash()));
    }

    public function testExecuteCreateAdminUser(): void
    {
        $user = $this->testedService->createUser(
            'Test',
            'test@example.com',
            'internal',
            ['type' => 'internal'],
            'testing',
            true
        );

        $this->assertTrue($user->getIsAdmin());
    }

    public function testExecuteRevokeAdminStatus(): void
    {
        $user = new User($this->storeRegistry);
        $user->setEmail('test@example.com');
        $user->setName('Test');
        $user->setIsAdmin(true);

        $user = $this->testedService->updateUser($user, 'Test', 'test@example.com', 'testing', false);
        $this->assertFalse($user->getIsAdmin());
    }

    public function testExecuteGrantAdminStatus(): void
    {
        $user = new User($this->storeRegistry);
        $user->setEmail('test@example.com');
        $user->setName('Test');
        $user->setIsAdmin(false);

        $user = $this->testedService->updateUser($user, 'Test', 'test@example.com', 'testing', true);
        $this->assertTrue($user->getIsAdmin());
    }

    public function testExecuteChangesPasswordIfNotEmpty(): void
    {
        $user = new User($this->storeRegistry);
        $user->setHash(password_hash('testing', \PASSWORD_DEFAULT));

        $user = $this->testedService->updateUser($user, 'Test', 'test@example.com', 'newpassword', false);
        $this->assertFalse(password_verify('testing', $user->getHash()));
        $this->assertTrue(password_verify('newpassword', $user->getHash()));
    }

    public function testExecuteDoesNotChangePasswordIfEmpty(): void
    {
        $user = new User($this->storeRegistry);
        $user->setHash(password_hash('testing', \PASSWORD_DEFAULT));

        $user = $this->testedService->updateUser($user, 'Test', 'test@example.com', '', false);
        $this->assertTrue(password_verify('testing', $user->getHash()));
    }

    public function testExecuteDeleteUser(): void
    {
        $store = $this
            ->getMockBuilder(UserStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getMock()
        ;
        $store->expects($this->once())
            ->method('delete')
            ->willReturn(true)
        ;

        $service = new UserService($this->storeRegistry, $store);
        $user = new User($this->storeRegistry);

        $this->assertFalse($service->deleteUser($user));

        $user->setId(11);
        $this->assertTrue($service->deleteUser($user));
    }
}
