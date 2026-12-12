<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\User;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class UserTest extends TestCase
{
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
    }

    public function testConstruct(): void
    {
        $user = new User($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $user);
        $this->assertInstanceOf(User::class, $user);

        $this->assertSame([
            'id' => null,
            'email' => null,
            'hash' => null,
            'is_admin' => 0,
            'name' => null,
            'language' => null,
            'per_page' => null,
            'provider_key' => 'internal',
            'provider_data' => null,
            'remember_key' => null,
        ], $user->getDataArray());
    }

    public function testId(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $user->getId());

        $result = $user->setId(100);
        $this->assertFalse($result);
    }

    public function testEmail(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setEmail('email@email.com');
        $this->assertTrue($result);
        $this->assertSame('email@email.com', $user->getEmail());

        $result = $user->setEmail('email@email.com');
        $this->assertFalse($result);
    }

    public function testHash(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setHash('hash');
        $this->assertTrue($result);
        $this->assertSame('hash', $user->getHash());

        $result = $user->setHash('hash');
        $this->assertFalse($result);
    }

    public function testIsAdmin(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setIsAdmin(true);
        $this->assertTrue($result);
        $this->assertTrue($user->getIsAdmin());

        $result = $user->setIsAdmin(true);
        $this->assertFalse($result);
    }

    public function testName(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setName('name');
        $this->assertTrue($result);
        $this->assertSame('name', $user->getName());

        $result = $user->setName('name');
        $this->assertFalse($result);
    }

    public function testLanguage(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setLanguage('la');
        $this->assertTrue($result);
        $this->assertSame('la', $user->getLanguage());

        $result = $user->setLanguage('la');
        $this->assertFalse($result);
    }

    public function testPerPage(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setPerPage(10);
        $this->assertTrue($result);
        $this->assertSame(10, $user->getPerPage());

        $result = $user->setPerPage(10);
        $this->assertFalse($result);
    }

    public function testProviderKey(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setProviderKey('key');
        $this->assertTrue($result);
        $this->assertSame('key', $user->getProviderKey());

        $result = $user->setProviderKey('key');
        $this->assertFalse($result);
    }

    public function testProviderData(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setProviderData(['key-1' => 'value-1', 'key-2' => 'value-2']);
        $this->assertTrue($result);
        $this->assertSame(['key-1' => 'value-1', 'key-2' => 'value-2'], $user->getProviderData());
        $this->assertSame('value-1', $user->getProviderData('key-1'));
        $this->assertNull($user->getProviderData('key-3'));

        $result = $user->setProviderData(['key-1' => 'value-1', 'key-2' => 'value-2']);
        $this->assertFalse($result);
    }

    public function testRememberKey(): void
    {
        $user = new User($this->storeRegistry);

        $result = $user->setRememberKey('remember');
        $this->assertTrue($result);
        $this->assertSame('remember', $user->getRememberKey());

        $result = $user->setRememberKey('remember');
        $this->assertFalse($result);
    }
}
