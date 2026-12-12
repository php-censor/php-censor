<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use DateTime;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\UserIdentity;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class UserIdentityTest extends TestCase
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
        $identity = new UserIdentity($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $identity);
        $this->assertSame([
            'id' => null,
            'user_id' => null,
            'issuer' => null,
            'subject' => null,
            'create_date' => null,
            'last_login_date' => null,
        ], $identity->getDataArray());
    }

    public function testUserId(): void
    {
        $identity = new UserIdentity($this->storeRegistry);

        $this->assertTrue($identity->setUserId(300));
        $this->assertSame(300, $identity->getUserId());
        $this->assertFalse($identity->setUserId(300));

        $identity = new UserIdentity($this->storeRegistry, ['user_id' => '12']);
        $this->assertSame(12, $identity->getUserId());
    }

    public function testIssuerAndSubjectKeepCase(): void
    {
        $identity = new UserIdentity($this->storeRegistry);

        $this->assertTrue($identity->setIssuer('https://Issuer.example'));
        $this->assertSame('https://Issuer.example', $identity->getIssuer());
        $this->assertFalse($identity->setIssuer('https://Issuer.example'));

        $this->assertTrue($identity->setSubject('Alice'));
        $this->assertSame('Alice', $identity->getSubject());
        $this->assertFalse($identity->setSubject('Alice'));
    }

    public function testCreateDate(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        $this->assertNull($identity->getCreateDate());

        $date = new DateTime();
        $this->assertTrue($identity->setCreateDate($date));
        $this->assertSame($date->getTimestamp(), $identity->getCreateDate()->getTimestamp());

        $identity = new UserIdentity($this->storeRegistry, ['create_date' => $date->format('Y-m-d H:i:s')]);
        $this->assertSame($date->getTimestamp(), $identity->getCreateDate()->getTimestamp());
    }

    public function testLastLoginDate(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        $this->assertNull($identity->getLastLoginDate());

        $date = new DateTime();
        $this->assertTrue($identity->setLastLoginDate($date));
        $this->assertSame($date->getTimestamp(), $identity->getLastLoginDate()->getTimestamp());
        $this->assertFalse($identity->setLastLoginDate($date));

        $identity = new UserIdentity($this->storeRegistry, ['last_login_date' => $date->format('Y-m-d H:i:s')]);
        $this->assertSame($date->getTimestamp(), $identity->getLastLoginDate()->getTimestamp());

        $identity = new UserIdentity($this->storeRegistry, ['last_login_date' => null]);
        $this->assertNull($identity->getLastLoginDate());
    }
}
