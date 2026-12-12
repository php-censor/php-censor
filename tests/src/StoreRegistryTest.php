<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\DatabaseManager;
use PHPCensor\Store\BuildStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class StoreRegistryTest extends TestCase
{
    public function testConstructor(): void
    {
        /** @var DatabaseManager $databaseManager */
        $databaseManager = $this->createStub(DatabaseManager::class);

        $storeRegistry = new StoreRegistry($databaseManager);

        $this->assertInstanceOf(StoreRegistry::class, $storeRegistry);
    }

    public function testGetSuccess(): void
    {
        /** @var DatabaseManager $databaseManager */
        $databaseManager = $this->createStub(DatabaseManager::class);

        $storeRegistry = new StoreRegistry($databaseManager);
        $buildStore = $storeRegistry->get('Build');

        $this->assertInstanceOf(BuildStore::class, $buildStore);
    }

    public function testGetSuccessFromCache(): void
    {
        /** @var DatabaseManager $databaseManager */
        $databaseManager = $this->createStub(DatabaseManager::class);

        $storeRegistry = new StoreRegistry($databaseManager);
        $buildStore = $storeRegistry->get('Build');
        $buildStore2 = $storeRegistry->get('Build');

        $this->assertInstanceOf(BuildStore::class, $buildStore2);
        $this->assertSame($buildStore, $buildStore2);
    }

    public function testGetNotFound(): void
    {
        self::expectException(RuntimeException::class);

        /** @var DatabaseManager $databaseManager */
        $databaseManager = $this->createStub(DatabaseManager::class);

        $storeRegistry = new StoreRegistry($databaseManager);
        $buildStore = $storeRegistry->get('NotExists');
    }
}
