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
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use Psr\Log\LoggerInterface;
use Throwable;

use function is_array;
use function json_decode;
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

        while ($this->canRun) {
            if ($this->canPeriodicalWork
                && $this->canRunPeriodicalWork()) {
                $this->buildService->createPeriodicalBuilds($this->logger);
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

            $build = $this->buildFactory->getBuildById((int) $jobData['build_id']);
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

            if (Build::STATUS_PENDING !== $build->getStatus()) {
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

                continue;
            }

            if (!$this->lockProject($build)) {
                $this->postponeJob($job);

                continue;
            }

            $this->logger->notice(
                sprintf(
                    'Received build #%s from the queue tube "%s".',
                    $jobData['build_id'],
                    $this->queueTube
                )
            );

            try {
                $this->executeBuild($build);
            } finally {
                $this->projectLock->release();
            }

            $this->deleteJob($job);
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

    protected function executeBuild(Build $build): void
    {
        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');

        /** @var SecretStore $secretStore */
        $secretStore = $this->storeRegistry->get('Secret');

        // Logging relevant to this build should be stored against the build itself.
        $buildDbLog = new BuildDBLogHandler($secretStore, $buildStore, $build, Level::Debug);
        $this->logger->pushHandler($buildDbLog);

        $buildLogger = new BuildLogger($this->logger, $build);
        $builder = new Builder(
            $this->configuration,
            $this->databaseManager,
            $this->storeRegistry,
            $build,
            $buildLogger
        );

        try {
            $builder->execute();
        } catch (Throwable $e) {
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

            $buildStore->save($build);

            $build->sendStatusPostback();
        } finally {
            // After execution we no longer want to record the information back to this specific build so the handler
            // should be flushed and removed.
            $buildDbLog->close();
            $this->logger->popHandler();
            unset($buildDbLog);
        }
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
            return $this->pheanstalk->reserve();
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
