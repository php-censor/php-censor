<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\BuildMeta;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class BuildMetaTest extends TestCase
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
        $buildMeta = new BuildMeta($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $buildMeta);
        $this->assertInstanceOf(BuildMeta::class, $buildMeta);

        $this->assertSame([
            'id' => null,
            'build_id' => null,
            'meta_key' => null,
            'meta_value' => null,
        ], $buildMeta->getDataArray());
    }

    public function testId(): void
    {
        $buildMeta = new BuildMeta($this->storeRegistry);

        $result = $buildMeta->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $buildMeta->getId());

        $result = $buildMeta->setId(100);
        $this->assertFalse($result);
    }

    public function testBuildId(): void
    {
        $buildMeta = new BuildMeta($this->storeRegistry);

        $result = $buildMeta->setBuildId(200);
        $this->assertTrue($result);
        $this->assertSame(200, $buildMeta->getBuildId());

        $result = $buildMeta->setBuildId(200);
        $this->assertFalse($result);
    }

    public function testMetaKey(): void
    {
        $buildMeta = new BuildMeta($this->storeRegistry);

        $result = $buildMeta->setMetaKey('key');
        $this->assertTrue($result);
        $this->assertSame('key', $buildMeta->getMetaKey());

        $result = $buildMeta->setMetaKey('key');
        $this->assertFalse($result);
    }

    public function testMetaValue(): void
    {
        $buildMeta = new BuildMeta($this->storeRegistry);

        $result = $buildMeta->setMetaValue('value');
        $this->assertTrue($result);
        $this->assertSame('value', $buildMeta->getMetaValue());

        $result = $buildMeta->setMetaValue('value');
        $this->assertFalse($result);
    }
}
