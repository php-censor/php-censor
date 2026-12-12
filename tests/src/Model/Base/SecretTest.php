<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use DateTime;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\Secret;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class SecretTest extends TestCase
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
        $secret = new Secret($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $secret);
        $this->assertInstanceOf(Secret::class, $secret);

        $this->assertSame([
            'id' => null,
            'name' => null,
            'value' => null,
            'create_date' => null,
            'user_id' => null,
        ], $secret->getDataArray());
    }

    public function testId(): void
    {
        $secret = new Secret($this->storeRegistry);

        $result = $secret->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $secret->getId());

        $result = $secret->setId(100);
        $this->assertFalse($result);
    }

    public function testName(): void
    {
        $secret = new Secret($this->storeRegistry);

        $result = $secret->setName('name');
        $this->assertTrue($result);
        $this->assertSame('name', $secret->getName());

        $result = $secret->setName('name');
        $this->assertFalse($result);
    }

    public function testValue(): void
    {
        $secret = new Secret($this->storeRegistry);

        $result = $secret->setValue('value');
        $this->assertTrue($result);
        $this->assertSame('value', $secret->getValue());

        $result = $secret->setValue('value');
        $this->assertFalse($result);
    }

    public function testCreateDate(): void
    {
        $secret = new Secret($this->storeRegistry);
        $this->assertNull($secret->getCreateDate());

        $secret = new Secret($this->storeRegistry);
        $createDate = new DateTime();

        $result = $secret->setCreateDate($createDate);
        $this->assertTrue($result);
        $this->assertSame($createDate->getTimestamp(), $secret->getCreateDate()->getTimestamp());

        $result = $secret->setCreateDate($createDate);
        $this->assertFalse($result);

        $secret = new Secret($this->storeRegistry, ['create_date' => $createDate->format('Y-m-d H:i:s')]);
        $this->assertSame($createDate->getTimestamp(), $secret->getCreateDate()->getTimestamp());

        $secret = new Secret($this->storeRegistry, ['create_date' => 'Invalid Data']);
        $this->assertNull($secret->getCreateDate());
    }

    public function testUserId(): void
    {
        $secret = new Secret($this->storeRegistry);

        $result = $secret->setUserId(300);
        $this->assertTrue($result);
        $this->assertSame(300, $secret->getUserId());

        $result = $secret->setUserId(300);
        $this->assertFalse($result);
    }
}
