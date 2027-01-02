<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Worker;

use Closure;
use Exception;
use Monolog\Logger;
use Override;
use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Values\Job;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\JobState;
use Pheanstalk\Values\JobStats;
use Pheanstalk\Values\TubeName;
use PHPCensor\Builder;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Service\BuildRecoveryService;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPCensor\Worker\BuildLease;
use PHPCensor\Worker\BuildWorker;
use PHPCensor\Worker\ProjectLock;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use function bin2hex;
use function file_put_contents;
use function random_bytes;
use function sys_get_temp_dir;

/**
 * PHPUnit cannot double an intersection of interfaces that share a parent method (disconnect()).
 * A single interface extending all of them can be doubled and still satisfies the intersection type.
 */
interface PheanstalkMockInterface extends PheanstalkManagerInterface, PheanstalkSubscriberInterface, PheanstalkPublisherInterface
{
}

/**
 * Records the builds instead of running them, and stops after the first one.
 *
 * @internal
 */
class RecordingBuildWorker extends BuildWorker
{
    /**
     * @var list<int>
     */
    public array $executed = [];

    public ?Closure $onExecute = null;

    #[Override]
    protected function executeBuild(Build $build, Builder $builder, BuildLease $lease): void
    {
        $this->executed[] = $build->getId();
        $this->stopWorker();

        if (null !== $this->onExecute) {
            ($this->onExecute)();
        }
    }
}

/**
 * @internal
 */
class BuildWorkerTest extends TestCase
{
    private const int PROJECT_ID = 3;
    private const int BUILD_ID = 10;
    private const int JOB_PRIORITY = 42;

    private string $lockDirectory;

    #[Override]
    protected function setUp(): void
    {
        $this->lockDirectory = sys_get_temp_dir() . '/php-censor-worker-locks-' . bin2hex(random_bytes(6));
    }

    #[Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->lockDirectory);
    }

    /**
     * @param PheanstalkMockInterface $pheanstalk queue which always has the job of the build ready
     */
    private function createWorker(
        PheanstalkMockInterface $pheanstalk,
        ?int $previousPendingBuildId = null,
        bool $disableParallelBuilds = true,
    ): RecordingBuildWorker {
        $job = new Job(new JobId(1), '{"type":"php-censor.build","build_id":' . self::BUILD_ID . '}');
        $pheanstalk->method('peekReady')->willReturn($job);
        $pheanstalk->method('reserveWithTimeout')->willReturn($job);
        $pheanstalk->method('statsJob')->willReturn(new JobStats(
            id: new JobId(1),
            tube: new TubeName('test'),
            state: JobState::RESERVED,
            priority: self::JOB_PRIORITY,
            age: 0,
            delay: 0,
            timeToRelease: 600,
            timeLeft: 600,
            file: 0,
            reserves: 1,
            timeouts: 0,
            releases: 0,
            buries: 0,
            kicks: 0
        ));

        $project = $this->createStub(Project::class);
        $project->method('getDisableParallelBuilds')->willReturn($disableParallelBuilds);

        $build = $this->createStub(Build::class);
        $build->method('getProject')->willReturn($project);
        $build->method('getId')->willReturn(self::BUILD_ID);
        $build->method('getProjectId')->willReturn(self::PROJECT_ID);
        $build->method('getStatus')->willReturn(Build::STATUS_PENDING);

        $buildFactory = $this->createStub(BuildFactory::class);
        $buildFactory->method('getBuildById')->willReturn($build);
        $buildFactory->method('getBuild')->willReturn($build);

        $buildStore = $this->createStub(BuildStore::class);
        $buildStore->method('getPreviousPendingBuildId')->willReturn($previousPendingBuildId);
        $buildStore->method('claimBuild')->willReturn($build);

        $secretStore = $this->createStub(SecretStore::class);
        $secretStore->method('getAll')->willReturn(['items' => [], 'count' => 0]);

        $environmentStore = $this->createStub(EnvironmentStore::class);

        $storeRegistry = $this->createStub(StoreRegistry::class);
        $storeRegistry->method('get')->willReturnCallback(static function (string $name) use ($buildStore, $secretStore, $environmentStore) {
            return match ($name) {
                'Build' => $buildStore,
                'Secret' => $secretStore,
                'Environment' => $environmentStore,
                default => null,
            };
        });

        $worker = new ReflectionClass(RecordingBuildWorker::class)->newInstanceWithoutConstructor();
        $projectLock = new ProjectLock($this->lockDirectory);

        $configuration = $this->createStub(ConfigurationInterface::class);
        $configuration->method('get')->willReturn(120);

        $databaseManager = $this->createStub(DatabaseManager::class);

        $buildService = $this->createStub(BuildService::class);

        $recoveryService = $this->createStub(BuildRecoveryService::class);
        $recoveryService->method('recover')->willReturn(0);

        (function () use (
            $pheanstalk,
            $buildFactory,
            $storeRegistry,
            $projectLock,
            $configuration,
            $databaseManager,
            $buildService,
            $recoveryService
        ): void {
            $this->pheanstalk = $pheanstalk;
            $this->buildFactory = $buildFactory;
            $this->storeRegistry = $storeRegistry;
            $this->projectLock = $projectLock;
            $this->logger = new Logger('test');
            $this->queueTube = 'test';
            $this->canPeriodicalWork = false;
            $this->configuration = $configuration;
            $this->databaseManager = $databaseManager;
            $this->buildService = $buildService;
            $this->workerId = 'test-worker';
            $this->hostname = 'test-host';
            $this->leaseSeconds = 120;
            $this->recoveryInterval = 30;
            $this->reserveTimeout = 5;
            $this->lastRecovery = 0;
            $this->recoveryService = $recoveryService;
        })->bindTo($worker, BuildWorker::class)();

        return $worker;
    }

    public function testBuildIsExecutedAndItsJobDeleted(): void
    {
        $pheanstalk = $this->createMock(PheanstalkMockInterface::class);
        $pheanstalk->expects($this->once())->method('delete');
        $pheanstalk->expects($this->never())->method('release');

        $worker = $this->createWorker($pheanstalk);
        $worker->startWorker();

        $this->assertSame([self::BUILD_ID], $worker->executed);
    }

    public function testProjectIsLockedOnlyDuringTheBuild(): void
    {
        $otherWorkerLock = new ProjectLock($this->lockDirectory);
        $lockedDuringBuild = null;

        $worker = $this->createWorker($this->createStub(PheanstalkMockInterface::class));
        $worker->onExecute = static function () use ($otherWorkerLock, &$lockedDuringBuild): void {
            $lockedDuringBuild = !$otherWorkerLock->acquire(self::PROJECT_ID);
        };
        $worker->startWorker();

        $this->assertTrue($lockedDuringBuild);
        $this->assertTrue($otherWorkerLock->acquire(self::PROJECT_ID));
    }

    public function testParallelBuildsAreAllowedByTheProject(): void
    {
        // Neither the lock of another worker nor an older pending build postpones the build.
        $otherWorkerLock = new ProjectLock($this->lockDirectory);
        $otherWorkerLock->acquire(self::PROJECT_ID);

        $pheanstalk = $this->createMock(PheanstalkMockInterface::class);
        $pheanstalk->expects($this->never())->method('release');

        $worker = $this->createWorker($pheanstalk, self::BUILD_ID - 1, false);
        $worker->startWorker();

        $this->assertSame([self::BUILD_ID], $worker->executed);
    }

    public function testProjectIsUnlockedWhenTheBuildThrows(): void
    {
        $worker = $this->createWorker($this->createStub(PheanstalkMockInterface::class));
        $worker->onExecute = static fn () => throw new RuntimeException('Database is gone');

        try {
            $worker->startWorker();
            $this->fail('The exception must not be hidden.');
        } catch (RuntimeException) {
        }

        $this->assertTrue(new ProjectLock($this->lockDirectory)->acquire(self::PROJECT_ID));
    }

    public function testBuildIsPostponedWithItsPriorityWhenTheProjectIsBuilding(): void
    {
        $otherWorkerLock = new ProjectLock($this->lockDirectory);
        $otherWorkerLock->acquire(self::PROJECT_ID);

        $pheanstalk = $this->createMock(PheanstalkMockInterface::class);
        $worker = $this->createWorker($pheanstalk);

        $pheanstalk->expects($this->never())->method('delete');
        $pheanstalk->expects($this->once())
            ->method('release')
            ->with($this->anything(), self::JOB_PRIORITY, $this->greaterThan(0))
            ->willReturnCallback(static fn () => $worker->stopWorker())
        ;

        $worker->startWorker();

        $this->assertSame([], $worker->executed);
    }

    public function testBuildIsPostponedWhenTheProjectCannotBeLocked(): void
    {
        file_put_contents($this->lockDirectory, '');

        $pheanstalk = $this->createMock(PheanstalkMockInterface::class);
        $worker = $this->createWorker($pheanstalk);

        $pheanstalk->expects($this->once())
            ->method('release')
            ->willReturnCallback(static fn () => $worker->stopWorker())
        ;

        $worker->startWorker();

        $this->assertSame([], $worker->executed);
    }

    public function testBuildIsPostponedAndTheProjectUnlockedWhenAnOlderBuildIsPending(): void
    {
        $pheanstalk = $this->createMock(PheanstalkMockInterface::class);
        $worker = $this->createWorker($pheanstalk, self::BUILD_ID - 1);

        $pheanstalk->expects($this->once())
            ->method('release')
            ->willReturnCallback(static fn () => $worker->stopWorker())
        ;

        $worker->startWorker();

        $this->assertSame([], $worker->executed);
        $this->assertTrue(new ProjectLock($this->lockDirectory)->acquire(self::PROJECT_ID));
    }

    public function testBuildDoesNotWaitForeverForAnOlderBuildMissingFromTheQueue(): void
    {
        // An older build can be pending without any job in the queue (the queue was down when it was created).
        $pheanstalk = $this->createMock(PheanstalkMockInterface::class);
        $pheanstalk->expects($this->exactly(12))->method('release');

        $worker = $this->createWorker($pheanstalk, self::BUILD_ID - 1);
        $worker->startWorker();

        $this->assertSame([self::BUILD_ID], $worker->executed);
    }

    private function canForceRewindLoop(
        PheanstalkManagerInterface&PheanstalkSubscriberInterface&PheanstalkPublisherInterface $pheanstalk,
    ): bool {
        $reflection = new ReflectionClass(BuildWorker::class);
        $worker = $reflection->newInstanceWithoutConstructor();

        (function (
            PheanstalkManagerInterface&PheanstalkSubscriberInterface&PheanstalkPublisherInterface $pheanstalk,
        ): void {
            $this->pheanstalk = $pheanstalk;
            $this->queueTube = 'test';
            $this->logger = new NullLogger();
        })->call($worker, $pheanstalk);

        return $reflection->getMethod('canForceRewindLoop')->invoke($worker);
    }

    public function testCanForceRewindLoopWhenNoJobIsReady(): void
    {
        // The loop must be rewound when the queue is empty, otherwise reserve() blocks and the periodical builds are
        // never created while the worker is idle.
        $pheanstalk = $this->createStub(PheanstalkMockInterface::class);
        $pheanstalk->method('peekReady')->willReturn(null);

        $this->assertTrue($this->canForceRewindLoop($pheanstalk));
    }

    public function testCanForceRewindLoopWhenJobIsReady(): void
    {
        $pheanstalk = $this->createStub(PheanstalkMockInterface::class);
        $pheanstalk->method('peekReady')->willReturn(new Job(new JobId(1), '{}'));

        $this->assertFalse($this->canForceRewindLoop($pheanstalk));
    }

    public function testCanForceRewindLoopWhenQueueIsUnavailable(): void
    {
        $pheanstalk = $this->createStub(PheanstalkMockInterface::class);
        $pheanstalk->method('peekReady')->willThrowException(new Exception('Connection refused'));

        $this->assertTrue($this->canForceRewindLoop($pheanstalk));
    }
}
