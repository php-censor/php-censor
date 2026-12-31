<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use DateTime;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\Project;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class ProjectTest extends TestCase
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
        $project = new Project($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $project);
        $this->assertInstanceOf(Project::class, $project);

        $this->assertSame([
            'id' => null,
            'title' => null,
            'reference' => null,
            'default_branch' => null,
            'default_branch_only' => 0,
            'ssh_private_key' => null,
            'ssh_public_key' => null,
            'type' => null,
            'access_information' => null,
            'build_config' => null,
            'overwrite_build_config' => 1,
            'allow_public_status' => 0,
            'archived' => 0,
            'disable_parallel_builds' => 0,
            'group_id' => 1,
            'create_date' => null,
            'user_id' => null,
        ], $project->getDataArray());
    }

    public function testId(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $project->getId());

        $result = $project->setId(100);
        $this->assertFalse($result);
    }

    public function testTitle(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setTitle('title');
        $this->assertTrue($result);
        $this->assertSame('title', $project->getTitle());

        $result = $project->setTitle('title');
        $this->assertFalse($result);
    }

    public function testReference(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setReference('git://reference');
        $this->assertTrue($result);
        $this->assertSame('git://reference', $project->getReference());

        $result = $project->setReference('git://reference');
        $this->assertFalse($result);
    }

    public function testBranch(): void
    {
        $project = new Project($this->storeRegistry);

        $this->assertNull($project->getDefaultBranch());

        $result = $project->setDefaultBranch('branch');
        $this->assertTrue($result);
        $this->assertSame('branch', $project->getDefaultBranch());

        $result = $project->setDefaultBranch('branch');
        $this->assertFalse($result);
    }

    public function testDefaultBranchOnly(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setDefaultBranchOnly(true);
        $this->assertTrue($result);
        $this->assertTrue($project->getDefaultBranchOnly());

        $result = $project->setDefaultBranchOnly(true);
        $this->assertFalse($result);
    }

    public function testSshPrivateKey(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setSshPrivateKey('private-key');
        $this->assertTrue($result);
        $this->assertSame('private-key', $project->getSshPrivateKey());

        $result = $project->setSshPrivateKey('private-key');
        $this->assertFalse($result);
    }

    public function testSshPublicKey(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setSshPublicKey('public-key');
        $this->assertTrue($result);
        $this->assertSame('public-key', $project->getSshPublicKey());

        $result = $project->setSshPublicKey('public-key');
        $this->assertFalse($result);
    }

    public function testType(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setType('git');
        $this->assertTrue($result);
        $this->assertSame('git', $project->getType());

        $result = $project->setType('git');
        $this->assertFalse($result);

        self::expectException(InvalidArgumentException::class);
        $project->setType('invalid-type');
    }

    public function testAccessInformation(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setAccessInformation(['key-1' => 'value-1', 'key-2' => 'value-2']);
        $this->assertTrue($result);
        $this->assertSame(['key-1' => 'value-1', 'key-2' => 'value-2'], $project->getAccessInformation());
        $this->assertSame('value-1', $project->getAccessInformation('key-1'));
        $this->assertNull($project->getAccessInformation('key-3'));

        $result = $project->setAccessInformation(['key-1' => 'value-1', 'key-2' => 'value-2']);
        $this->assertFalse($result);
    }

    public function testBuildConfig(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setBuildConfig('config');
        $this->assertTrue($result);
        $this->assertSame('config', $project->getBuildConfig());

        $result = $project->setBuildConfig('config');
        $this->assertFalse($result);
    }

    public function testOverwriteBuildConfig(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setOverwriteBuildConfig(false);
        $this->assertTrue($result);
        $this->assertFalse($project->getOverwriteBuildConfig());

        $result = $project->setOverwriteBuildConfig(false);
        $this->assertFalse($result);
    }

    public function testAllowPublicStatus(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setAllowPublicStatus(true);
        $this->assertTrue($result);
        $this->assertTrue($project->getAllowPublicStatus());

        $result = $project->setAllowPublicStatus(true);
        $this->assertFalse($result);
    }

    public function testDisableParallelBuilds(): void
    {
        $project = new Project($this->storeRegistry);
        $this->assertFalse($project->getDisableParallelBuilds());

        $result = $project->setDisableParallelBuilds(true);
        $this->assertTrue($result);
        $this->assertTrue($project->getDisableParallelBuilds());

        $result = $project->setDisableParallelBuilds(true);
        $this->assertFalse($result);
    }

    public function testArchived(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setArchived(true);
        $this->assertTrue($result);
        $this->assertTrue($project->getArchived());

        $result = $project->setArchived(true);
        $this->assertFalse($result);
    }

    public function testGroupId(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setGroupId(200);
        $this->assertTrue($result);
        $this->assertSame(200, $project->getGroupId());

        $result = $project->setGroupId(200);
        $this->assertFalse($result);
    }

    public function testCreateDate(): void
    {
        $project = new Project($this->storeRegistry);
        $this->assertNull($project->getCreateDate());

        $project = new Project($this->storeRegistry);
        $createDate = new DateTime();

        $result = $project->setCreateDate($createDate);
        $this->assertTrue($result);
        $this->assertSame($createDate->getTimestamp(), $project->getCreateDate()->getTimestamp());

        $result = $project->setCreateDate($createDate);
        $this->assertFalse($result);

        $project = new Project($this->storeRegistry, ['create_date' => $createDate->format('Y-m-d H:i:s')]);
        $this->assertSame($createDate->getTimestamp(), $project->getCreateDate()->getTimestamp());

        $project = new Project($this->storeRegistry, ['create_date' => 'Invalid Data']);
        $this->assertNull($project->getCreateDate());
    }

    public function testUserId(): void
    {
        $project = new Project($this->storeRegistry);

        $result = $project->setUserId(300);
        $this->assertTrue($result);
        $this->assertSame(300, $project->getUserId());

        $result = $project->setUserId(300);
        $this->assertFalse($result);
    }
}
