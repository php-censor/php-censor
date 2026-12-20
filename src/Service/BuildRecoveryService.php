<?php

declare(strict_types=1);

namespace PHPCensor\Service;

use DateTime;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Store\BuildStore;
use PHPCensor\StoreRegistry;
use Psr\Log\LoggerInterface;

use function ctype_digit;
use function explode;
use function file_get_contents;
use function function_exists;
use function gethostname;
use function getmypid;
use function in_array;
use function is_dir;
use function is_string;
use function json_encode;
use function max;
use function microtime;
use function php_uname;
use function scandir;
use function sprintf;
use function str_starts_with;
use function usleep;

/**
 * Recovers builds abandoned by dead workers and finishes deletion of cancelled builds.
 */
class BuildRecoveryService
{
    private readonly string $hostname;

    private readonly int $recoveryGraceSeconds;

    private readonly string $recoveryPolicy;

    private readonly int $recoveryMaxAttempts;

    private readonly int $pendingRequeueAfter;

    public function __construct(
        private readonly ConfigurationInterface $configuration,
        private readonly StoreRegistry $storeRegistry,
        private readonly BuildFactory $buildFactory,
        private readonly BuildService $buildService,
        private readonly LoggerInterface $logger,
    ) {
        $this->hostname = $this->resolveHostname();

        $leaseSeconds = max(5, (int) $this->configuration->get('php-censor.worker.lease_seconds', 120));
        $this->recoveryGraceSeconds = max(
            $leaseSeconds,
            (int) $this->configuration->get('php-censor.worker.recovery_grace_seconds', 3600)
        );
        $this->recoveryPolicy = (string) $this->configuration->get('php-censor.worker.recovery_policy', 'fail');
        $this->recoveryMaxAttempts = max(
            0,
            (int) $this->configuration->get('php-censor.worker.recovery_max_attempts', 1)
        );
        $this->pendingRequeueAfter = (int) $this->configuration->get('php-censor.worker.pending_requeue_after', 300);
    }

    /**
     * @return int Number of recovered/deleted builds
     */
    public function recover(): int
    {
        $recovered = 0;

        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');

        $expiredBuilds = $buildStore->getExpiredRunningBuilds($this->recoveryGraceSeconds);
        foreach ($expiredBuilds as $build) {
            $buildId = (int) $build->getId();
            $this->logger->warning(sprintf('Recovering build #%d with an expired lease.', $buildId));

            $this->stopBuildProcesses($buildId, $build->getProcessGroupId(), $build->getWorkerId());

            if ($build->isDeleted() || $build->isCancelRequested()) {
                $this->deleteRecoveredBuild($build);
                ++$recovered;

                continue;
            }

            $attempts = (int) $build->getExtra('recovery_attempts');
            if ('requeue' === $this->recoveryPolicy && $attempts < $this->recoveryMaxAttempts) {
                $extra = $build->getExtra() ?? [];
                $extra['recovery_attempts'] = $attempts + 1;
                if ($buildStore->requeueExpiredBuild($buildId, $build->getLeaseToken(), (string) json_encode($extra))) {
                    $this->logger->notice(
                        sprintf('Build #%d was returned to the queue (attempt %d).', $buildId, $attempts + 1)
                    );

                    $requeuedBuild = $buildStore->getById($buildId, 'write');
                    if ($requeuedBuild) {
                        $typedBuild = $this->buildFactory->getBuild($requeuedBuild);
                        $project = $typedBuild->getProject();
                        $this->buildService->addBuildToQueue(
                            $typedBuild,
                            (null !== $project) ? $project->getBuildPriority() : Project::DEFAULT_BUILD_PRIORITY
                        );
                    }
                    ++$recovered;
                }

                continue;
            }

            $reason = \PHP_EOL . '[recovery] Build lease expired: the worker stopped responding or died. ' .
                'The build was marked as failed.' . \PHP_EOL;
            if ($buildStore->failExpiredBuild($buildId, $build->getLeaseToken(), $reason)) {
                $build->setStatusFailed();
                $build->setFinishDate(new DateTime());

                $typedBuild = $this->buildFactory->getBuild($build);
                $typedBuild->sendStatusPostback();
                ++$recovered;
            }
        }

        $deletedBuilds = $buildStore->getBuildsPendingDeletion();
        foreach ($deletedBuilds as $build) {
            $buildId = (int) $build->getId();
            $this->logger->notice(sprintf('Deleting cancelled build #%d.', $buildId));

            $this->stopBuildProcesses($buildId, $build->getProcessGroupId(), $build->getWorkerId());
            $this->deleteRecoveredBuild($build);
            ++$recovered;
        }

        if ($this->pendingRequeueAfter > 0) {
            $recovered += $this->requeueStalePendingBuilds();
        }

        return $recovered;
    }

    protected function requeueStalePendingBuilds(): int
    {
        $requeued = 0;

        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');

        $builds = $buildStore->getStalePendingBuilds($this->pendingRequeueAfter);
        foreach ($builds as $build) {
            $typedBuild = $this->buildFactory->getBuild($build);
            $project = $typedBuild->getProject();

            $this->logger->notice(sprintf('Re-queueing stale pending build #%d.', (int) $build->getId()));
            $this->buildService->addBuildToQueue(
                $typedBuild,
                (null !== $project) ? $project->getBuildPriority() : Project::DEFAULT_BUILD_PRIORITY
            );
            ++$requeued;
        }

        return $requeued;
    }

    protected function deleteRecoveredBuild(Build $build): void
    {
        $this->buildService->deleteBuild($build);
    }

    public function stopBuildProcesses(int $buildId, ?int $processGroupId, ?string $workerId): void
    {
        if (null !== $processGroupId
            && null !== $workerId
            && str_starts_with($workerId, $this->hostname . ':')) {
            $this->signalProcessGroup($processGroupId);
        }

        $this->killProcessesByEnvironment($buildId, $workerId);
    }

    protected function signalProcessGroup(int $processGroupId): void
    {
        if (!function_exists('posix_kill')) {
            return;
        }

        @posix_kill(-$processGroupId, 15);

        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            if (!@posix_kill(-$processGroupId, 0)) {
                return;
            }
            usleep(100000);
        }

        if (@posix_kill(-$processGroupId, 0)) {
            @posix_kill(-$processGroupId, 9);
        }
    }

    /**
     * Fallback: finds orphaned child processes by the PHPCENSOR_* environment variables.
     */
    protected function killProcessesByEnvironment(int $buildId, ?string $expectedWorkerId): void
    {
        if (!function_exists('posix_kill') || !is_dir('/proc')) {
            return;
        }

        $entries = @scandir('/proc');
        if (false === $entries) {
            return;
        }

        $selfPid = getmypid();
        $pids = [];
        foreach ($entries as $entry) {
            if (!ctype_digit($entry)) {
                continue;
            }

            $pid = (int) $entry;
            if ($pid === $selfPid) {
                continue;
            }

            $environ = @file_get_contents('/proc/' . $entry . '/environ');
            if (false === $environ || '' === $environ) {
                continue;
            }

            $vars = explode("\0", $environ);
            if (!in_array('PHPCENSOR_BUILD_ID=' . $buildId, $vars, true)) {
                continue;
            }
            if (null !== $expectedWorkerId && !in_array('PHPCENSOR_WORKER_ID=' . $expectedWorkerId, $vars, true)) {
                continue;
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            @posix_kill($pid, 15);
        }

        if (!empty($pids)) {
            usleep(500000);
            foreach ($pids as $pid) {
                if (@posix_kill($pid, 0)) {
                    @posix_kill($pid, 9);
                }
            }
        }
    }

    private function resolveHostname(): string
    {
        $hostname = gethostname();
        if (!is_string($hostname) || '' === $hostname) {
            $hostname = (string) php_uname('n');
        }

        return '' !== (string) $hostname ? (string) $hostname : 'localhost';
    }
}
