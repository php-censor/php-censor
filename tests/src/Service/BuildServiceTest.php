<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Service;

use DateTime;
use Exception;
use Override;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\ProjectStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\Yaml\Exception\ParseException;

use function file_exists;
use function file_put_contents;
use function unlink;

/**
 * Unit tests for the ProjectService class.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 *
 * @internal
 */
class BuildServiceTest extends TestCase
{
    private BuildService $testedService;
    private BuildStore $buildStore;
    /**
     * @var ConfigurationInterface&Stub
     */
    private Stub $configuration;
    private DatabaseManager $databaseManager;
    private StoreRegistry $storeRegistry;
    private EnvironmentStore $environmentStore;
    private BuildFactory $buildFactory;

    #[Override]
    protected function setUp(): void
    {
        $this->configuration = $this->createStub(ConfigurationInterface::class);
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
        $this->buildStore = $this
            ->getStubBuilder(BuildStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;
        $this->buildStore
            ->method('save')
            ->willReturnArgument(0)
        ;

        $this->environmentStore = $this
            ->getStubBuilder(EnvironmentStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;
        $this->environmentStore
            ->method('getByProjectId')
            ->willReturn(['items' => [], 'count' => 0])
        ;

        $projectStore = $this
            ->getStubBuilder(ProjectStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $this->buildFactory = new BuildFactory(
            $this->configuration,
            $this->storeRegistry
        );

        $this->testedService = new BuildService(
            $this->configuration,
            $this->storeRegistry,
            $this->buildFactory,
            $this->buildStore,
            $projectStore
        );
    }

    public function testExecuteCreateBasicBuild(): void
    {
        $project = $this
            ->getStubBuilder(Project::class)
            ->setConstructorArgs([$this->storeRegistry])
            ->onlyMethods(['getEnvironmentStore'])
            ->getStub()
        ;

        $project
            ->method('getEnvironmentStore')
            ->willReturn($this->environmentStore)
        ;

        $project->setType('github');
        $project->setDefaultBranch('master');
        $project->setId(101);

        $returnValue = $this->testedService->createBuild($project, null);

        $this->assertSame(101, $returnValue->getProjectId());
        $this->assertSame(Build::STATUS_PENDING, $returnValue->getStatus());
        $this->assertNull($returnValue->getStartDate());
        $this->assertNull($returnValue->getFinishDate());
        $this->assertNull($returnValue->getLog());
        $this->assertNull($returnValue->getCommitMessage());
        $this->assertNull($returnValue->getCommitterEmail());
        $this->assertSame(['branches' => []], $returnValue->getExtra());
        $this->assertSame('master', $returnValue->getBranch());
        $this->assertInstanceOf('DateTime', $returnValue->getCreateDate());
        $this->assertSame('', $returnValue->getCommitId());
        $this->assertSame(Build::SOURCE_UNKNOWN, $returnValue->getSource());
    }

    public function testExecuteCreateBuildWithOptions(): void
    {
        $returnValue = $this->testedService->createBuild(
            $this->createProjectForCommitterTest(),
            null,
            '123',
            'testbranch',
            null,
            'test@example.com',
            'test'
        );

        $this->assertSame('testbranch', $returnValue->getBranch());
        $this->assertSame('123', $returnValue->getCommitId());
        $this->assertSame('test', $returnValue->getCommitMessage());
        $this->assertSame('test@example.com', $returnValue->getCommitterEmail());
    }

    #[DataProvider('provideExecuteCreateBuildWithInvalidCommitterEmailCases')]
    public function testExecuteCreateBuildWithInvalidCommitterEmail(string $committerEmail): void
    {
        $returnValue = $this->testedService->createBuild(
            $this->createProjectForCommitterTest(),
            null,
            '123',
            'testbranch',
            null,
            $committerEmail,
            'test'
        );

        $this->assertNull($returnValue->getCommitterEmail());
        $this->assertSame('testbranch', $returnValue->getBranch());
        $this->assertSame('123', $returnValue->getCommitId());
        $this->assertSame('test', $returnValue->getCommitMessage());
    }

    public static function provideExecuteCreateBuildWithInvalidCommitterEmailCases(): iterable
    {
        return [
            'html img onerror' => ['<img src=x onerror=alert(1)>'],
            'script tag' => ['<script>alert(1)</script>@example.com'],
            'email with html' => ['test@example.com<svg onload=alert(1)>'],
            'not an email' => ['John Doe'],
            'whitespace' => ['   '],
        ];
    }

    /**
     * A commit ID, a branch or a tag that starts with "-" would be read as an option by the
     * version control commands run by the worker (hg, git, svn), so it must be rejected.
     */
    #[DataProvider('provideExecuteCreateBuildRejectsOptionLikeValuesCases')]
    public function testExecuteCreateBuildRejectsOptionLikeValues(string $commitId, ?string $branch, ?string $tag): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->testedService->createBuild(
            $this->createProjectForCommitterTest(),
            null,
            $commitId,
            $branch,
            $tag
        );
    }

    public static function provideExecuteCreateBuildRejectsOptionLikeValuesCases(): iterable
    {
        yield 'branch with a config alias' => ['123', '--config=alias.clone=!id > /tmp/poc.txt', null];
        yield 'branch with an option' => ['123', '--end-of-options', null];
        yield 'tag with an option' => ['123', null, '--output=/tmp/victim.txt'];
        yield 'commit with an option' => ['--output=/tmp/victim.txt', null, null];
    }

    public function testExecuteCreateBuildAcceptsValuesThatDoNotStartWithDash(): void
    {
        $returnValue = $this->testedService->createBuild(
            $this->createProjectForCommitterTest(),
            null,
            '123abc',
            'feature/-rc1',
            'v1.0'
        );

        $this->assertSame('feature/-rc1', $returnValue->getBranch());
        $this->assertSame('v1.0', $returnValue->getTag());
        $this->assertSame('123abc', $returnValue->getCommitId());
    }

    private function createProjectForCommitterTest(): Project
    {
        $project = $this
            ->getStubBuilder(Project::class)
            ->setConstructorArgs([$this->storeRegistry])
            ->onlyMethods(['getEnvironmentStore'])
            ->getStub()
        ;

        $project
            ->method('getEnvironmentStore')
            ->willReturn($this->environmentStore)
        ;

        $project->setType('hg');
        $project->setId(101);

        return $project;
    }

    public function testExecuteCreateBuildWithExtra(): void
    {
        $project = $this
            ->getStubBuilder(Project::class)
            ->setConstructorArgs([$this->storeRegistry])
            ->onlyMethods(['getEnvironmentStore'])
            ->getStub()
        ;

        $project
            ->method('getEnvironmentStore')
            ->willReturn($this->environmentStore)
        ;

        $project->setType('bitbucket');
        $project->setDefaultBranch('master');
        $project->setId(101);

        $returnValue = $this->testedService->createBuild(
            $project,
            null,
            '',
            null,
            null,
            null,
            null,
            Build::SOURCE_UNKNOWN,
            0,
            ['item1' => 1001]
        );

        $this->assertSame(1001, $returnValue->getExtra('item1'));
    }

    /**
     * @throws Exception
     */
    public function testExecuteCreateDuplicateBuild(): void
    {
        $build = new Build($this->storeRegistry);
        $build->setId(1);
        $build->setProjectId(101);
        $build->setCommitId('abcde');
        $build->setStatusFailed();
        $build->setLog('Test');
        $build->setBranch('example_branch');
        $build->setStartDate(new DateTime());
        $build->setFinishDate(new DateTime());
        $build->setCommitMessage('test');
        $build->setCommitterEmail('test@example.com');
        $build->setExtra(['item1' => 1001]);
        $build->setSource(Build::SOURCE_MANUAL_CONSOLE);

        $returnValue = $this->testedService->createDuplicateBuild($build, Build::SOURCE_MANUAL_REBUILD_CONSOLE);

        $this->assertNotSame($build->getId(), $returnValue->getId());
        $this->assertSame($build->getProjectId(), $returnValue->getProjectId());
        $this->assertSame($build->getCommitId(), $returnValue->getCommitId());
        $this->assertNotSame($build->getStatus(), $returnValue->getStatus());
        $this->assertSame(Build::STATUS_PENDING, $returnValue->getStatus());
        $this->assertNull($returnValue->getLog());
        $this->assertSame($build->getBranch(), $returnValue->getBranch());
        $this->assertNotSame($build->getCreateDate(), $returnValue->getCreateDate());
        $this->assertNull($returnValue->getStartDate());
        $this->assertNull($returnValue->getFinishDate());
        $this->assertSame('test', $returnValue->getCommitMessage());
        $this->assertSame('test@example.com', $returnValue->getCommitterEmail());
        $this->assertSame($build->getExtra('item1'), $returnValue->getExtra('item1'));
        $this->assertSame(Build::SOURCE_MANUAL_REBUILD_CONSOLE, $returnValue->getSource());
        $this->assertSame($build->getId(), $returnValue->getParentId());
    }

    public function testExecuteDeleteBuild(): void
    {
        $store = $this
            ->getMockBuilder(BuildStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getMock()
        ;
        $store->expects($this->once())
            ->method('delete')
            ->willReturn(true)
        ;

        $projectStore = $this
            ->getStubBuilder(ProjectStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $service = new BuildService(
            $this->configuration,
            $this->storeRegistry,
            $this->buildFactory,
            $store,
            $projectStore
        );
        $build = new Build($this->storeRegistry);

        $this->assertFalse($service->deleteBuild($build));

        $build->setId(22);
        $this->assertTrue($service->deleteBuild($build));
    }

    public function testCreatePeriodicalBuildsWithInvalidConfigLogsError(): void
    {
        $configPath = APP_DIR . 'periodical.yml';
        if (file_exists($configPath)) {
            $this->markTestSkipped('"app/periodical.yml" already exists.');
        }

        file_put_contents($configPath, "projects: [invalid\n");

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger
                ->expects($this->once())
                ->method('error')
                ->with(
                    $this->stringContains('Invalid periodical builds config'),
                    $this->callback(
                        static fn (array $context): bool => ($context['exception'] ?? null) instanceof ParseException
                    )
                )
            ;

            $this->testedService->createPeriodicalBuilds($logger);
        } finally {
            unlink($configPath);
        }
    }

    public function testCreatePeriodicalBuildsWithEnvPlaceholders(): void
    {
        $configPath = APP_DIR . 'periodical.yml';
        if (file_exists($configPath)) {
            $this->markTestSkipped('"app/periodical.yml" already exists.');
        }

        file_put_contents($configPath, "projects:\n  1:\n    interval: '%env(PERIODICAL_INTERVAL)%'\n    branches:\n      - main\n      - '%env(BRANCH)%'\n");

        try {
            $_ENV['BRANCH'] = 'develop';
            $_ENV['PERIODICAL_INTERVAL'] = 'P1D';

            $logger = $this->createMock(LoggerInterface::class);
            $logger
                ->expects($this->never())
                ->method('error')
            ;
            $logger
                ->expects($this->once())
                ->method('warning')
                ->with(
                    $this->stringContains('Invalid/empty section for project #1')
                )
            ;
            $logger
                ->expects($this->once())
                ->method('notice')
                ->with(
                    $this->stringContains('Created 0 periodical builds')
                )
            ;

            $this->testedService->createPeriodicalBuilds($logger);
        } finally {
            unlink($configPath);
            unset($_ENV['BRANCH'], $_ENV['PERIODICAL_INTERVAL']);
        }
    }

    public function testCreatePeriodicalBuildsWithMissingEnvLogsError(): void
    {
        $configPath = APP_DIR . 'periodical.yml';
        if (file_exists($configPath)) {
            $this->markTestSkipped('"app/periodical.yml" already exists.');
        }

        file_put_contents($configPath, "projects:\n  1:\n    interval: '%env(MISSING_PERIODICAL_ENV)%'\n    branches:\n      - main\n");

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger
                ->expects($this->once())
                ->method('error')
                ->with(
                    $this->stringContains('Invalid periodical builds config'),
                    $this->callback(
                        static fn (array $context): bool => ($context['exception'] ?? null) instanceof EnvNotFoundException
                    )
                )
            ;

            $this->testedService->createPeriodicalBuilds($logger);
        } finally {
            unlink($configPath);
        }
    }
}
