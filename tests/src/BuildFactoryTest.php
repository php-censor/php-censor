<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Override;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Configuration;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\Build;
use PHPCensor\Model\Build\BitbucketBuild;
use PHPCensor\Model\Build\BitbucketHgBuild;
use PHPCensor\Model\Build\BitbucketServerBuild;
use PHPCensor\Model\Build\GitBuild;
use PHPCensor\Model\Build\GithubBuild;
use PHPCensor\Model\Build\GitlabBuild;
use PHPCensor\Model\Build\GogsBuild;
use PHPCensor\Model\Build\HgBuild;
use PHPCensor\Model\Build\LocalBuild;
use PHPCensor\Model\Build\SvnBuild;
use PHPCensor\Model\Project;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\ProjectStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class BuildFactoryTest extends TestCase
{
    private ConfigurationInterface $configuration;
    private DatabaseManager $databaseManager;
    private StoreRegistry $storeRegistry;
    private ProjectStore $projectStore;
    private BuildFactory $factory;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = new Configuration('');

        $this->databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;

        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$this->databaseManager])
            ->getStub()
        ;

        $this->projectStore = $this
            ->getStubBuilder(ProjectStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $this->factory = new BuildFactory($this->configuration, $this->storeRegistry);
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function testConstruct(): void
    {
        $this->assertInstanceOf(BuildFactory::class, $this->factory);
    }

    public function testGetBuildDefault(): void
    {
        $this->storeRegistry
            ->method('get')
            ->willReturnMap([['Project', $this->projectStore]])
        ;

        $rawBuild = new Build($this->storeRegistry, []);
        $build = $this->factory->getBuild($rawBuild);

        $this->assertInstanceOf(Build::class, $build);
    }

    #[DataProvider('provideGetBuildCases')]
    public function testGetBuild(string $buildType, string $expectedBuildClass): void
    {
        $this->storeRegistry
            ->method('get')
            ->willReturnMap([['Project', $this->projectStore]])
        ;

        $rawBuild = new Build($this->storeRegistry, ['project_id' => 10]);

        $this->projectStore
            ->method('getById')
            ->willReturnMap([[10, new Project($this->storeRegistry, ['type' => $buildType])]])
        ;

        $build = $this->factory->getBuild($rawBuild);

        $this->assertInstanceOf($expectedBuildClass, $build);
    }

    public static function provideGetBuildCases(): iterable
    {
        return [
            [Project::TYPE_LOCAL, LocalBuild::class],
            [Project::TYPE_GIT, GitBuild::class],
            [Project::TYPE_GITHUB, GithubBuild::class],
            [Project::TYPE_BITBUCKET, BitbucketBuild::class],
            [Project::TYPE_GITLAB, GitlabBuild::class],
            [Project::TYPE_GOGS, GogsBuild::class],
            [Project::TYPE_HG, HgBuild::class],
            [Project::TYPE_BITBUCKET_HG, BitbucketHgBuild::class],
            [Project::TYPE_BITBUCKET_SERVER, BitbucketServerBuild::class],
            [Project::TYPE_SVN, SvnBuild::class],
            ['unknown', Build::class],
        ];
    }

    public function testGetBuildById(): void
    {
        $rawBuild = new Build($this->storeRegistry, ['project_id' => 10]);

        $buildStore = $this
            ->getStubBuilder(BuildStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $build = new Build($this->storeRegistry, ['id' => 222]);

        $buildStore
            ->method('getById')
            ->willReturnMap([[20, $build]])
        ;

        $this->storeRegistry
            ->method('get')
            ->willReturnMap([['Build', $buildStore]])
        ;

        $buildByFactory = $this->factory->getBuildById(20);

        $this->assertSame($build, $buildByFactory);
    }

    public function testGetBuildByIdWithEmptyBuild(): void
    {
        $buildStore = $this
            ->getStubBuilder(BuildStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $buildStore
            ->method('getById')
            ->willReturnMap([[20, null]])
        ;

        $this->storeRegistry
            ->method('get')
            ->willReturnMap([['Build', $buildStore]])
        ;

        $buildByFactory = $this->factory->getBuildById(20);

        $this->assertNull($buildByFactory);
    }
}
