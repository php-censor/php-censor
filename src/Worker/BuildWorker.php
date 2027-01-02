<?php

declare(strict_types=1);

namespace PHPCensor\Worker;

use DateTime;
use Monolog\Level;
use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\Job;
use Pheanstalk\Values\TubeName;
use PHPCensor\Builder;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\DatabaseManager;
use PHPCensor\Logging\BuildDBLogHandler;
use PHPCensor\Logging\BuildLogger;
use PHPCensor\Model\Build;
use PHPCensor\Service\BuildRecoveryService;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use Psr\Log\LoggerInterface;
use Throwable;

use function bin2hex;
use function gethostname;
use function getmypid;
use function is_array;
use function is_string;
use function json_decode;
use function max;
use function php_uname;
use function random_bytes;
use function sleep;
use function sprintf;
use function time;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BuildWorker
{
    final public const string JOB_TYPE_BUILD = 'php-censor.build';
    final public const string JOB_TYPE_STOP_FLAG = 'php-censor.stop-flag';

    /**
     * Delay (in seconds) before a postponed build is ready again in the queue.
     */
    private const int POSTPONE_DELAY = 5;

    /**
     * How many times a build is postponed in favor of an older pending build of its project. The older build may have no
     * job in the queue anymore, so it must not be waited for forever.
     */
    private const int MAX_POSTPONES_FOR_OLDER_BUILD = 12;

    /**
     * If this variable changes to false, the worker will stop after the current build.
     */
    private bool $canRun = true;

    private readonly PheanstalkManagerInterface&PheanstalkSubscriberInterface&PheanstalkPublisherInterface $pheanstalk;

    /**
     * Whether the current queue connection uses and watches the configured tube.
     */
    private bool $subscribed = false;

    private int $lastPeriodical = 0;

    private int $lastRecovery = 0;

    private readonly string $workerId;

    private readonly string $hostname;

    private readonly int $leaseSeconds;

    private readonly int $recoveryInterval;

    private readonly int $reserveTimeout;

    private readonly BuildRecoveryService $recoveryService;

    /**
     * Builds postponed by this worker, to log each of them only once.
     *
     * @var array<int, true>
     */
    private array $postponedBuilds = [];

    /**
     * Number of times this worker postponed a build in favor of an older one, by build ID.
     *
     * @var array<int, int>
     */
    private array $postponesForOlderBuild = [];

    public function __construct(
        private readonly ConfigurationInterface $configuration,
        private readonly DatabaseManager $databaseManager,
        private readonly StoreRegistry $storeRegistry,
        /**
         * The logger for builds to use.
         */
        private readonly LoggerInterface $logger,
        private readonly BuildService $buildService,
        private readonly BuildFactory $buildFactory,
        private readonly ProjectLock $projectLock,
        string $queueHost,
        int $queuePort,
        /**
         * beanstalkd queue to watch.
         */
        private readonly string $queueTube,
        private readonly bool $canPeriodicalWork,
    ) {
        $this->pheanstalk = Pheanstalk::create($queueHost, $queuePort);

        $this->hostname = $this->resolveHostname();
        $this->workerId = sprintf(
            '%s:%d:%s',
            $this->hostname,
            (int) getmypid(),
            bin2hex(random_bytes(4))
        );
        $this->leaseSeconds = max(5, (int) $this->configuration->get('php-censor.worker.lease_seconds', 120));
        $this->recoveryInterval = max(5, (int) $this->configuration->get('php-censor.worker.recovery_interval', 30));
        $this->reserveTimeout = max(1, (int) $this->configuration->get('php-censor.queue.reserve_timeout', 5));
        $this->recoveryService = new BuildRecoveryService(
            $this->configuration,
            $this->storeRegistry,
            $this->buildFactory,
            $this->buildService,
            $this->logger
        );
    }

    public function getWorkerId(): string
    {
        return $this->workerId;
    }

    public function stopWorker(): void
    {
        $this->canRun = false;
    }

    public function startWorker(): void
    {
        $this->canRun = true;

        $this->runWorker();
    }

    protected function runWorker(): void
    {
        $this->subscribe();
        $this->recoveryService->recover();
        $this->lastRecovery = time();

        while ($this->canRun) {
            if ($this->canRunRecovery()) {
                $this->recoveryService->recover();
            }

            if ($this->canPeriodicalWork
                && $this->canRunPeriodicalWork()) {
                $this->runPeriodicalWork();
            }

            if ($this->canForceRewindLoop()) {
                sleep(1);

                continue;
            }

            $job = $this->reserveJob();
            if (null === $job) {
                continue;
            }

            $jobData = json_decode($job->getData(), true);

            if (!$this->verifyJob($job)) {
                $this->deleteJob($job);

                continue;
            }

            $this->logger->notice(
                sprintf(
                    'Received build #%s from the queue tube "%s".',
                    $jobData['build_id'],
                    $this->queueTube
                )
            );

            $buildId = (int) $jobData['build_id'];
            $build = $this->buildFactory->getBuildById($buildId);
            if (!$build) {
                $this->logger->warning(
                    sprintf(
                        'Build #%s from the queue tube "%s" does not exist in the database!',
                        $jobData['build_id'],
                        $this->queueTube
                    )
                );

                $this->deleteJob($job);

                continue;
            }

            /** @var BuildStore $buildStore */
            $buildStore = $this->storeRegistry->get('Build');

            if ($build->isDeleted() || $build->isCancelRequested()) {
                $this->logger->notice(sprintf('Build #%d was deleted before it started.', $buildId));
                $this->recoveryService->stopBuildProcesses($buildId, $build->getProcessGroupId(), $build->getWorkerId());
                $this->buildService->deleteBuild($build);
                $this->deleteJob($job);

                continue;
            }

            if (Build::STATUS_PENDING !== $build->getStatus()) {
                if (Build::STATUS_RUNNING === $build->getStatus()) {
                    $this->logger->warning(
                        sprintf(
                            'Build #%d is already running in another worker; releasing the job.',
                            $buildId
                        )
                    );
                    $this->releaseJob($job, 10);
                } else {
                    $this->logger->warning(
                        sprintf(
                            'Invalid build #%s status "%s" from the queue tube "%s". ' .
                            'Build status should be "%s" (pending)!',
                            $build->getId(),
                            $build->getStatus(),
                            $this->queueTube,
                            Build::STATUS_PENDING
                        )
                    );

                    $this->deleteJob($job);
                }

                continue;
            }

            if (!$this->lockProject($build)) {
                $this->postponeJob($job);

                continue;
            }

            /** @var SecretStore $secretStore */
            $secretStore = $this->storeRegistry->get('Secret');

            $leaseToken = bin2hex(random_bytes(16));
            $claimedBuild = $buildStore->claimBuild($buildId, $this->workerId, $leaseToken, $this->leaseSeconds);
            if (null === $claimedBuild) {
                $this->projectLock->release();

                $freshBuild = $buildStore->getById($buildId, 'write');
                if ($freshBuild
                    && Build::STATUS_RUNNING === $freshBuild->getStatus()
                    && !$freshBuild->isDeleted()
                    && !$freshBuild->isCancelRequested()) {
                    $this->releaseJob($job, 10);
                } else {
                    $this->deleteJob($job);
                }

                continue;
            }

            $build = $this->buildFactory->getBuild($claimedBuild);

            $lease = new BuildLease(
                $buildStore,
                $buildId,
                $this->workerId,
                $leaseToken,
                $this->leaseSeconds,
                function () use ($job): void {
                    $this->touchJob($job);
                },
                $this->logger
            );

            // Logging relevant to this build should be stored against the build itself.
            $buildDbLog = new BuildDBLogHandler($secretStore, $buildStore, $build, Level::Debug);
            $buildDbLog->setSaveCallback(static fn (Build $build): bool => $lease->saveOwned($build));
            $this->logger->pushHandler($buildDbLog);

            $buildLogger = new BuildLogger($this->logger, $build);
            $builder = new Builder(
                $this->configuration,
                $this->databaseManager,
                $this->storeRegistry,
                $build,
                $buildLogger
            );
            $builder->setLease($lease);

            try {
                $this->executeBuild($build, $builder, $lease);
            } catch (Throwable $e) {
                if (!$lease->isCancelRequested() && !$lease->isLeaseLost()) {
                    $builder->getBuildLogger()->log('');
                    $builder->getBuildLogger()->logFailure(
                        sprintf(
                            'BUILD FAILED! Exception: %s',
                            $e->getMessage()
                        ),
                        $e
                    );

                    $build->setStatusFailed();
                    $build->setFinishDate(new DateTime());

                    $buildDbLog->flush();

                    $lease->saveOwned($build);

                    $build->sendStatusPostback();
                }
            } finally {
                // After execution we no longer want to record the information back to this specific build so the handler
                // should be flushed and removed.
                $buildDbLog->close();
                $this->logger->popHandler();
                unset($buildDbLog);
                $this->projectLock->release();
            }

            if ($lease->isCancelRequested()) {
                $this->logger->notice(sprintf('Build #%d was cancelled; deleting it.', $buildId));

                $freshBuild = $buildStore->getById($buildId, 'write');
                $this->recoveryService->stopBuildProcesses(
                    $buildId,
                    $freshBuild?->getProcessGroupId(),
                    $freshBuild?->getWorkerId() ?? $this->workerId
                );
                $lease->release();
                if ($freshBuild) {
                    $this->buildService->deleteBuild($freshBuild);
                }
                $this->deleteJob($job);
            } elseif ($lease->isLeaseLost()) {
                $this->logger->warning(
                    sprintf('Build #%d lease was lost; leaving the build to its new owner.', $buildId)
                );
                $this->handleLostLeaseJob($job, $buildId, $buildStore);
            } else {
                $lease->release();
                $this->deleteJob($job);
            }
        }
    }

    /**
     * Locks the project of the build when its parallel builds are disabled, so that its builds run one at a time and in
     * their creation order: otherwise a slow worker could deploy an old version over the newer one deployed by another
     * worker.
     *
     * @return bool false when the build must be postponed
     */
    protected function lockProject(Build $build): bool
    {
        if (!$build->getProject()?->getDisableParallelBuilds()) {
            return true;
        }

        $buildId = (int) $build->getId();
        $projectId = (int) $build->getProjectId();

        try {
            if (!$this->projectLock->acquire($projectId)) {
                $this->logPostponedBuild($buildId, sprintf('project #%d is already building', $projectId));

                return false;
            }
        } catch (RuntimeException $e) {
            $this->logger->error(sprintf('Build #%d is postponed: %s', $buildId, $e->getMessage()));

            return false;
        }

        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');

        $olderBuildId = $buildStore->getPreviousPendingBuildId($projectId, $buildId);
        $postpones = $this->postponesForOlderBuild[$buildId] ?? 0;
        if (null !== $olderBuildId && $postpones < self::MAX_POSTPONES_FOR_OLDER_BUILD) {
            $this->projectLock->release();
            $this->postponesForOlderBuild[$buildId] = $postpones + 1;
            $this->logPostponedBuild($buildId, sprintf('build #%d of the same project is older', $olderBuildId));

            return false;
        }

        if (null !== $olderBuildId) {
            $this->logger->warning(
                sprintf('Build #%d no longer waits for the older build #%d, still pending.', $buildId, $olderBuildId)
            );
        }

        unset($this->postponedBuilds[$buildId], $this->postponesForOlderBuild[$buildId]);

        return true;
    }

    private function logPostponedBuild(int $buildId, string $reason): void
    {
        if (isset($this->postponedBuilds[$buildId])) {
            return;
        }

        $this->postponedBuilds[$buildId] = true;
        $this->logger->notice(sprintf('Build #%d is postponed: %s.', $buildId, $reason));
    }

    /**
     * Puts the job back in the queue, with its priority, and lets the worker take the builds of other projects.
     */
    protected function postponeJob(Job $job): void
    {
        try {
            $this->pheanstalk->release($job, $this->pheanstalk->statsJob($job)->priority, self::POSTPONE_DELAY);
        } catch (Throwable $e) {
            $this->logger->warning($e->getMessage());

            // See deleteJob(). The queue makes the job ready again when the connection is closed.
            $this->subscribed = false;
        }
    }

    /**
     * Executes the build. This method can be overridden in tests to record builds instead of running them.
     */
    protected function executeBuild(Build $build, Builder $builder, BuildLease $lease): void
    {
        $builder->execute();
    }

    protected function touchJob(Job $job): void
    {
        try {
            $this->pheanstalk->touch($job);
        } catch (Throwable $e) {
            $this->logger->warning(sprintf('Unable to touch job #%s: %s', $job->getId(), $e->getMessage()));

            $this->subscribed = false;
        }
    }

    protected function releaseJob(Job $job, int $delay = 0): void
    {
        try {
            $this->pheanstalk->release($job, PheanstalkPublisherInterface::DEFAULT_PRIORITY, $delay);
        } catch (Throwable $e) {
            $this->logger->warning($e->getMessage());

            $this->subscribed = false;
        }
    }

    protected function handleLostLeaseJob(Job $job, int $buildId, BuildStore $buildStore): void
    {
        $freshBuild = $buildStore->getById($buildId, 'write');
        if (!$freshBuild) {
            $this->deleteJob($job);

            return;
        }

        if ($freshBuild->isDeleted() || $freshBuild->isCancelRequested()) {
            $this->recoveryService->stopBuildProcesses(
                $buildId,
                $freshBuild->getProcessGroupId(),
                $freshBuild->getWorkerId()
            );
            $this->buildService->deleteBuild($freshBuild);
            $this->deleteJob($job);

            return;
        }

        if (Build::STATUS_RUNNING === $freshBuild->getStatus()) {
            $this->releaseJob($job, 10);

            return;
        }

        $this->deleteJob($job);
    }

    protected function canRunRecovery(): bool
    {
        $currentTime = time();
        if (($this->lastRecovery + $this->recoveryInterval) > $currentTime) {
            return false;
        }

        $this->lastRecovery = $currentTime;

        return true;
    }

    private function resolveHostname(): string
    {
        $hostname = gethostname();
        if (!is_string($hostname) || '' === $hostname) {
            $hostname = (string) php_uname('n');
        }

        return '' !== (string) $hostname ? (string) $hostname : 'localhost';
    }

    protected function deleteJob(Job $job): void
    {
        try {
            $this->pheanstalk->delete($job);
        } catch (Throwable $e) {
            $this->logger->warning($e->getMessage());

            // The connection may have been lost: Pheanstalk would silently reconnect on the "default" tube.
            $this->subscribed = false;
        }
    }

    /**
     * Uses (for peeking) and watches (for reserving) only the configured queue tube.
     *
     * Must be called again after a lost connection: Pheanstalk reconnects transparently, but the new connection
     * is back on the "default" tube.
     */
    protected function subscribe(): void
    {
        $tube = new TubeName($this->queueTube);

        $this->pheanstalk->useTube($tube);
        $this->pheanstalk->watch($tube);
        if ((string) $tube !== (string) TubeName::default()) {
            $this->pheanstalk->ignore(TubeName::default());
        }

        $this->subscribed = true;
    }

    /**
     * Reserves the next job, or re-subscribes after a lost connection.
     */
    protected function reserveJob(): ?Job
    {
        try {
            return $this->pheanstalk->reserveWithTimeout($this->reserveTimeout);
        } catch (Throwable $e) {
            $this->logger->error(
                sprintf('Unable to reserve a job from the queue tube "%s": %s', $this->queueTube, $e->getMessage())
            );

            $this->resubscribe();

            return null;
        }
    }

    protected function resubscribe(): void
    {
        $this->subscribed = false;

        try {
            $this->pheanstalk->disconnect();
            $this->subscribe();
        } catch (Throwable $e) {
            $this->logger->error(sprintf('Unable to reconnect to the queue: %s', $e->getMessage()));

            sleep(5);
        }
    }

    /**
     * Rewinds the loop when no job is ready, so that reserve() does not block the periodical work.
     */
    protected function canForceRewindLoop(): bool
    {
        if (!$this->subscribed) {
            $this->resubscribe();
            if (!$this->subscribed) {
                return true;
            }
        }

        try {
            return null === $this->pheanstalk->peekReady();
        } catch (Throwable $e) {
            $this->logger->warning(sprintf('Unable to peek the queue tube "%s": %s', $this->queueTube, $e->getMessage()));

            $this->resubscribe();

            return true;
        }
    }

    protected function canRunPeriodicalWork(): bool
    {
        $currentTime = time();
        if (($this->lastPeriodical + 60) > $currentTime) {
            return false;
        }

        $this->lastPeriodical = $currentTime;

        return true;
    }

    /**
     * Only one worker at a time creates periodical builds (protected by a cross-process file lock).
     */
    protected function runPeriodicalWork(): void
    {
        $lockFile = RUNTIME_DIR . 'worker-periodical.lock';
        $lockHandle = @fopen($lockFile, 'c');
        if (false === $lockHandle) {
            $this->logger->warning(sprintf('Unable to open the periodical work lock file "%s".', $lockFile));

            return;
        }

        try {
            if (!flock($lockHandle, \LOCK_EX | \LOCK_NB)) {
                return;
            }

            try {
                $this->buildService->createPeriodicalBuilds($this->logger);
            } finally {
                flock($lockHandle, \LOCK_UN);
            }
        } finally {
            fclose($lockHandle);
        }
    }

    protected function verifyJob(Job $job): bool
    {
        $jobData = json_decode($job->getData(), true);

        if (empty($jobData) || !is_array($jobData)) {
            $this->logger->warning(
                sprintf('Empty job (#%s) from the queue tube "%s"!', $job->getId(), $this->queueTube)
            );

            return false;
        }

        $jobType = !empty($jobData['type'])
            ? $jobData['type']
            : '';

        if (self::JOB_TYPE_STOP_FLAG === $jobType) {
            $this->stopWorker(); // stop worker on next loop

            return false;
        }
        if (self::JOB_TYPE_BUILD !== $jobType) {
            $this->logger->warning(
                sprintf(
                    'Invalid job (#%s) type "%s" in the queue tube "%s"!',
                    $job->getId(),
                    $jobType,
                    $this->queueTube
                )
            );

            return false;
        }

        return true;
    }
}
