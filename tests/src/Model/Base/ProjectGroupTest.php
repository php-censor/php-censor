<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use DateTime;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\ProjectGroup;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class ProjectGroupTest extends TestCase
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
        $projectGroup = new ProjectGroup($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $projectGroup);
        $this->assertInstanceOf(ProjectGroup::class, $projectGroup);

        $this->assertSame([
            'id' => null,
            'title' => null,
            'create_date' => null,
            'user_id' => null,
        ], $projectGroup->getDataArray());
    }

    public function testId(): void
    {
        $projectGroup = new ProjectGroup($this->storeRegistry);

        $result = $projectGroup->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $projectGroup->getId());

        $result = $projectGroup->setId(100);
        $this->assertFalse($result);
    }

    public function testTitle(): void
    {
        $projectGroup = new ProjectGroup($this->storeRegistry);

        $result = $projectGroup->setTitle('title');
        $this->assertTrue($result);
        $this->assertSame('title', $projectGroup->getTitle());

        $result = $projectGroup->setTitle('title');
        $this->assertFalse($result);
    }

    public function testCreateDate(): void
    {
        $projectGroup = new ProjectGroup($this->storeRegistry);
        $this->assertNull($projectGroup->getCreateDate());

        $projectGroup = new ProjectGroup($this->storeRegistry);
        $createDate = new DateTime();

        $result = $projectGroup->setCreateDate($createDate);
        $this->assertTrue($result);
        $this->assertSame($createDate->getTimestamp(), $projectGroup->getCreateDate()->getTimestamp());

        $result = $projectGroup->setCreateDate($createDate);
        $this->assertFalse($result);

        $projectGroup = new ProjectGroup($this->storeRegistry, ['create_date' => $createDate->format('Y-m-d H:i:s')]);
        $this->assertSame($createDate->getTimestamp(), $projectGroup->getCreateDate()->getTimestamp());

        $projectGroup = new ProjectGroup($this->storeRegistry, ['create_date' => 'Invalid Data']);
        $this->assertNull($projectGroup->getCreateDate());
    }

    public function testUserId(): void
    {
        $projectGroup = new ProjectGroup($this->storeRegistry);

        $result = $projectGroup->setUserId(200);
        $this->assertTrue($result);
        $this->assertSame(200, $projectGroup->getUserId());

        $result = $projectGroup->setUserId(200);
        $this->assertFalse($result);
    }
}
