<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\UserProvider;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function password_hash;

/**
 * @internal
 */
#[CoversNothing]
class InternalTest extends TestCase
{
    private Internal $provider;
    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;

        $this->provider = new Internal($this->storeRegistry, 'internal', [
            'type' => 'internal',
        ]);
    }

    public function testVerifyPassword(): void
    {
        $user = new User($this->storeRegistry);
        $password = 'bla';
        $user->setHash(password_hash($password, \PASSWORD_DEFAULT));

        $this->assertTrue($this->provider->verifyPassword($user, $password));
    }

    public function testVerifyInvalidPassword(): void
    {
        $user = new User($this->storeRegistry);
        $password = 'foo';
        $user->setHash(password_hash($password, \PASSWORD_DEFAULT));

        $this->assertFalse($this->provider->verifyPassword($user, 'bar'));
    }

    public function testProvisionUser(): void
    {
        $this->assertNull($this->provider->provisionUser('john@doe.com'));
    }
}
