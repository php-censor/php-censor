<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\Environment;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class EnvironmentTest extends TestCase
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
        $environment = new Environment($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $environment);
        $this->assertInstanceOf(Environment::class, $environment);

        $this->assertSame([
            'id' => null,
            'project_id' => null,
            'name' => null,
            'branches' => [],
        ], $environment->getDataArray());
    }

    public function testId(): void
    {
        $environment = new Environment($this->storeRegistry);

        $result = $environment->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $environment->getId());

        $result = $environment->setId(100);
        $this->assertFalse($result);
    }

    public function testProjectId(): void
    {
        $environment = new Environment($this->storeRegistry);

        $result = $environment->setProjectId(200);
        $this->assertTrue($result);
        $this->assertSame(200, $environment->getProjectId());

        $result = $environment->setProjectId(200);
        $this->assertFalse($result);
    }

    public function testName(): void
    {
        $environment = new Environment($this->storeRegistry);

        $result = $environment->setName('name');
        $this->assertTrue($result);
        $this->assertSame('name', $environment->getName());

        $result = $environment->setName('name');
        $this->assertFalse($result);
    }

    public function testBranches(): void
    {
        $environment = new Environment($this->storeRegistry);

        $result = $environment->setBranches(['branch-1', 'branch-2']);
        $this->assertTrue($result);
        $this->assertSame(['branch-1', 'branch-2'], $environment->getBranches());

        $result = $environment->setBranches(['branch-1', 'branch-2']);
        $this->assertFalse($result);

        $environment = new Environment($this->storeRegistry, ['branches' => "branch-1\nbranch-2\nbranch-3\n\nbranch-4"]);
        $this->assertSame(['branch-1', 'branch-2', 'branch-3', 'branch-4'], $environment->getBranches());
    }
}
