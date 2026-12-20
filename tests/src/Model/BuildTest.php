<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Build;
use PHPCensor\Model\Build\GitBuild;
use PHPCensor\Model\Build\GithubBuild;
use PHPCensor\Model\Build\GitlabBuild;
use PHPCensor\Model\Build\GogsBuild;
use PHPCensor\Model\Project;
use PHPCensor\Service\ProjectService;
use PHPCensor\Store\ProjectStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Throwable;
use TypeError;

/**
 * Unit tests for the Build model class.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 *
 * @internal
 */
class BuildTest extends TestCase
{
    private StoreRegistry $storeRegistry;
    private DatabaseManager $databaseManager;
    private ProjectService $projectService;

    #[Override]
    protected function setUp(): void
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $this->databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$this->databaseManager])
            ->getStub()
        ;

        $projectStore = $this
            ->getStubBuilder(ProjectStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $this->projectService = new ProjectService($this->storeRegistry, $projectStore);
    }

    public function testConstruct(): void
    {
        $build = new Build($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $build);
        $this->assertInstanceOf(Build::class, $build);

        $build = new Build($this->storeRegistry, [
            'project_id' => 100,
            'branch' => 'master',
        ]);

        $this->assertSame([
            'id' => null,
            'parent_id' => null,
            'project_id' => 100,
            'commit_id' => null,
            'status' => null,
            'log' => null,
            'branch' => 'master',
            'tag' => null,
            'create_date' => null,
            'start_date' => null,
            'finish_date' => null,
            'committer_email' => null,
            'commit_message' => null,
            'extra' => [],
            'environment_id' => null,
            'source' => Build::SOURCE_UNKNOWN,
            'user_id' => null,
            'errors_total' => null,
            'errors_total_previous' => null,
            'errors_new' => null,
            'test_coverage' => null,
            'test_coverage_previous' => null,
            'worker_id' => null,
            'lease_token' => null,
            'heartbeat_at' => null,
            'lease_expires_at' => null,
            'cancel_requested_at' => null,
            'deleted_at' => null,
            'process_group_id' => null,
            'queued_at' => null,
        ], $build->getDataArray());

        try {
            new Build($this->storeRegistry, [
                'project_id' => 101,
                'branch' => 'dev',
                'unknown' => 'unknown',
            ]);
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'Model "PHPCensor\Model\Build" doesn\'t have field "unknown"',
                $e->getMessage()
            );
        }

        $build = new Build($this->storeRegistry);
        $build->setLog('log');
        $this->assertSame('log', $build->getLog());

        $build->setLog(null);
        $this->assertNull($build->getLog());

        try {
            $build->setLog([]);
        } catch (Throwable $e) {
            $this->assertInstanceOf(
                TypeError::class,
                $e
            );
        }

        $build->setSource(Build::SOURCE_WEBHOOK_PULL_REQUEST_CREATED);
        $this->assertSame(Build::SOURCE_WEBHOOK_PULL_REQUEST_CREATED, $build->getSource());

        try {
            $build->setSource(50);
        } catch (InvalidArgumentException $e) {
            $this->assertStringStartsWith(
                'Column "source" must be one of:',
                $e->getMessage()
            );
        }

        try {
            $build->setId(null);
        } catch (Throwable $e) {
            $this->assertInstanceOf(
                TypeError::class,
                $e
            );
        }
    }

    public function testExecuteTestBaseBuildDefaults(): void
    {
        $build = new Build($this->storeRegistry);
        $this->assertSame('#', $build->getCommitLink());
        $this->assertSame('#', $build->getBranchLink());
        $this->assertNull($build->getFileLinkTemplate());
    }

    public function testExecuteTestIsSuccessful(): void
    {
        $build = new Build($this->storeRegistry);
        $build->setStatusPending();
        $this->assertFalse($build->isSuccessful());

        $build->setStatusRunning();
        $this->assertFalse($build->isSuccessful());

        $build->setStatusFailed();
        $this->assertFalse($build->isSuccessful());

        $build->setStatusSuccess();
        $this->assertTrue($build->isSuccessful());
    }

    public function testExecuteTestBuildExtra(): void
    {
        $info = [
            'item1' => 'Item One',
            'item2' => 2,
        ];

        $build = new Build($this->storeRegistry);
        $build->setExtra($info);

        $this->assertSame('Item One', $build->getExtra('item1'));
        $this->assertSame(2, $build->getExtra('item2'));
        $this->assertNull($build->getExtra('item3'));
        $this->assertSame($info, $build->getExtra());

        $build->addExtraValue('item3', 'Item Three');

        $this->assertSame('Item One', $build->getExtra('item1'));
        $this->assertSame('Item Three', $build->getExtra('item3'));
    }

    public function testGitBuildLinks(): void
    {
        $project = new Project($this->storeRegistry);
        $project->setType(Project::TYPE_GIT);
        $project->setReference('https://git.repository/the-vendor/the-project.git');

        $configuration = $this->createStub(ConfigurationInterface::class);

        $stub = $this->getStubBuilder(GitBuild::class)
            ->setConstructorArgs([$configuration, $this->storeRegistry])
            ->onlyMethods(['getProject', 'getCommitId', 'getBranch'])
            ->getStub()
        ;

        $stub->method('getProject')
            ->willReturn($project)
        ;

        $stub->method('getCommitId')
            ->willReturn('abcdef')
        ;

        $stub->method('getBranch')
            ->willReturn('master')
        ;

        $this->assertSame('#', $stub->getCommitLink());

        $this->assertSame('#', $stub->getBranchLink());

        $this->assertNull($stub->getFileLinkTemplate());
    }

    public function testGitHubBuildLinks(): void
    {
        $project = new Project($this->storeRegistry);
        $project->setType(Project::TYPE_GITHUB);
        $project->setReference('git@github.com:php-censor/php-censor.git');
        $project = $this->projectService->processAccessInformation($project);

        $configuration = $this->createStub(ConfigurationInterface::class);

        $stub = $this->getStubBuilder(GithubBuild::class)
            ->setConstructorArgs([$configuration, $this->storeRegistry])
            ->onlyMethods(['getProject', 'getCommitId', 'getBranch', 'getTag'])
            ->getStub()
        ;

        $stub->method('getProject')
            ->willReturn($project)
        ;

        $stub->method('getCommitId')
            ->willReturn('abcdef')
        ;

        $stub->method('getBranch')
            ->willReturn('master')
        ;

        $stub->method('getTag')
            ->willReturn('2.0.7')
        ;

        $this->assertSame(
            '//github.com/php-censor/php-censor/commit/abcdef',
            $stub->getCommitLink()
        );

        $this->assertSame(
            '//github.com/php-censor/php-censor/tree/master',
            $stub->getBranchLink()
        );

        $this->assertSame(
            '//github.com/php-censor/php-censor/blob/abcdef/{FILE}#L{LINE}-L{LINE_END}',
            $stub->getFileLinkTemplate()
        );

        $this->assertSame(
            '//github.com/php-censor/php-censor/tree/2.0.7',
            $stub->getTagLink()
        );
    }

    public function testGitlabBuildLinks(): void
    {
        $project = new Project($this->storeRegistry);
        $project->setType(Project::TYPE_GITLAB);
        $project->setReference('git@gitlab.com:php-censor/php-censor.git');
        $project = $this->projectService->processAccessInformation($project);

        $configuration = $this->createStub(ConfigurationInterface::class);

        $stub = $this->getStubBuilder(GitlabBuild::class)
            ->setConstructorArgs([$configuration, $this->storeRegistry])
            ->onlyMethods(['getProject', 'getCommitId', 'getBranch'])
            ->getStub()
        ;

        $stub->method('getProject')
            ->willReturn($project)
        ;

        $stub->method('getCommitId')
            ->willReturn('abcdef')
        ;

        $stub->method('getBranch')
            ->willReturn('master')
        ;

        $this->assertSame(
            '//gitlab.com/php-censor/php-censor/commit/abcdef',
            $stub->getCommitLink()
        );

        $this->assertSame(
            '//gitlab.com/php-censor/php-censor/tree/master',
            $stub->getBranchLink()
        );

        $this->assertSame(
            '//gitlab.com/php-censor/php-censor/blob/abcdef/{FILE}#L{LINE}',
            $stub->getFileLinkTemplate()
        );
    }

    public function testGogsBuildLinks(): void
    {
        $project = new Project($this->storeRegistry);
        $project->setType(Project::TYPE_GOGS);
        $project->setReference('https://gogs.repository/the-vendor/the-project.git');

        $configuration = $this->createStub(ConfigurationInterface::class);

        $stub = $this->getStubBuilder(GogsBuild::class)
            ->setConstructorArgs([$configuration, $this->storeRegistry])
            ->onlyMethods(['getProject', 'getCommitId', 'getBranch'])
            ->getStub()
        ;

        $stub->method('getProject')
            ->willReturn($project)
        ;

        $stub->method('getCommitId')
            ->willReturn('abcdef')
        ;

        $stub->method('getBranch')
            ->willReturn('master')
        ;

        $this->assertSame(
            'https://gogs.repository/the-vendor/the-project/commit/abcdef',
            $stub->getCommitLink()
        );

        $this->assertSame(
            'https://gogs.repository/the-vendor/the-project/src/master',
            $stub->getBranchLink()
        );

        $this->assertSame(
            'https://gogs.repository/the-vendor/the-project/src/abcdef/{FILE}#L{LINE}',
            $stub->getFileLinkTemplate()
        );
    }
}
