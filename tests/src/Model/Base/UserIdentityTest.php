<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\UserIdentity;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;

class UserIdentityTest extends TestCase
{
    private StoreRegistry $storeRegistry;

    #[\Override]
    protected function setUp(): void
    {
        $configuration   = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub();
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub();
    }

    public function testConstruct(): void
    {
        $identity = new UserIdentity($this->storeRegistry);

        self::assertInstanceOf(Model::class, $identity);
        self::assertEquals([
            'id'              => null,
            'user_id'         => null,
            'issuer'          => null,
            'subject'         => null,
            'create_date'     => null,
            'last_login_date' => null,
        ], $identity->getDataArray());
    }

    public function testUserId(): void
    {
        $identity = new UserIdentity($this->storeRegistry);

        self::assertTrue($identity->setUserId(300));
        self::assertSame(300, $identity->getUserId());
        self::assertFalse($identity->setUserId(300));

        $identity = new UserIdentity($this->storeRegistry, ['user_id' => '12']);
        self::assertSame(12, $identity->getUserId());
    }

    public function testIssuerAndSubjectKeepCase(): void
    {
        $identity = new UserIdentity($this->storeRegistry);

        self::assertTrue($identity->setIssuer('https://Issuer.example'));
        self::assertSame('https://Issuer.example', $identity->getIssuer());
        self::assertFalse($identity->setIssuer('https://Issuer.example'));

        self::assertTrue($identity->setSubject('Alice'));
        self::assertSame('Alice', $identity->getSubject());
        self::assertFalse($identity->setSubject('Alice'));
    }

    public function testCreateDate(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        self::assertNull($identity->getCreateDate());

        $date = new \DateTime();
        self::assertTrue($identity->setCreateDate($date));
        self::assertSame($date->getTimestamp(), $identity->getCreateDate()->getTimestamp());

        $identity = new UserIdentity($this->storeRegistry, ['create_date' => $date->format('Y-m-d H:i:s')]);
        self::assertSame($date->getTimestamp(), $identity->getCreateDate()->getTimestamp());
    }

    public function testLastLoginDate(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        self::assertNull($identity->getLastLoginDate());

        $date = new \DateTime();
        self::assertTrue($identity->setLastLoginDate($date));
        self::assertSame($date->getTimestamp(), $identity->getLastLoginDate()->getTimestamp());
        self::assertFalse($identity->setLastLoginDate($date));

        $identity = new UserIdentity($this->storeRegistry, ['last_login_date' => $date->format('Y-m-d H:i:s')]);
        self::assertSame($date->getTimestamp(), $identity->getLastLoginDate()->getTimestamp());

        $identity = new UserIdentity($this->storeRegistry, ['last_login_date' => null]);
        self::assertNull($identity->getLastLoginDate());
    }
}
