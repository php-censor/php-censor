<?php

declare(strict_types=1);

namespace PHPCensor\Worker;

use Closure;
use PHPCensor\Model\Build;
use PHPCensor\Store\BuildStore;
use Psr\Log\LoggerInterface;

use function max;
use function sprintf;
use function time;

/**
 * Owns the lease of a single build for a worker.
 *
 * The lease is the source of truth of ownership: the worker must periodically renew it and check
 * that the build has not been cancelled/deleted or taken over by another worker (fencing).
 */
class BuildLease
{
    private int $lastHeartbeatAt;

    private int $lastControlCheck = 0;

    private bool $stopped = false;

    private bool $cancelRequested = false;

    private bool $leaseLost = false;

    public function __construct(
        private readonly BuildStore $buildStore,
        private readonly int $buildId,
        private readonly string $workerId,
        private readonly string $leaseToken,
        private readonly int $leaseSeconds,
        private readonly ?Closure $onHeartbeat = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly int $controlCheckInterval = 1,
    ) {
        $this->lastHeartbeatAt = time();
    }

    public function getBuildId(): int
    {
        return $this->buildId;
    }

    public function getWorkerId(): string
    {
        return $this->workerId;
    }

    public function getLeaseToken(): string
    {
        return $this->leaseToken;
    }

    public function getLeaseSeconds(): int
    {
        return $this->leaseSeconds;
    }

    public function isCancelRequested(): bool
    {
        return $this->cancelRequested;
    }

    public function isLeaseLost(): bool
    {
        return $this->leaseLost;
    }

    /**
     * Runs one iteration of the build control loop.
     *
     * @return bool true if the build may continue
     */
    public function tick(): bool
    {
        if ($this->stopped) {
            return false;
        }

        $now = time();

        if (($now - $this->lastControlCheck) >= $this->controlCheckInterval) {
            $this->lastControlCheck = $now;
            if (!$this->checkControl()) {
                return false;
            }
        }

        if (($now - $this->lastHeartbeatAt) >= $this->getHeartbeatInterval()) {
            if (!$this->heartbeat()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Immediately renews the lease (for example, after a long non-interruptible operation).
     */
    public function forceHeartbeat(): bool
    {
        return $this->heartbeat();
    }

    /**
     * Persists the process group ID of the currently running command (for recovery).
     */
    public function setProcessGroupId(?int $processGroupId): void
    {
        if ($this->stopped) {
            return;
        }

        if (!$this->buildStore->updateProcessGroupId($this->buildId, $this->workerId, $this->leaseToken, $processGroupId)) {
            $this->leaseLost = true;
            $this->stopped = true;
            $this->logger?->warning(
                sprintf('Build #%d lease was lost while updating the process group.', $this->buildId)
            );
        }
    }

    /**
     * Saves the build only if this worker still owns the lease.
     */
    public function saveOwned(Build $build): bool
    {
        if ($this->buildStore->saveOwned($build, $this->workerId, $this->leaseToken)) {
            return true;
        }

        $this->leaseLost = true;
        $this->stopped = true;
        $this->logger?->warning(
            sprintf('Build #%d lease was lost before the changes were saved.', $this->buildId)
        );

        return false;
    }

    public function release(): void
    {
        $this->buildStore->releaseLease($this->buildId, $this->workerId, $this->leaseToken);
    }

    public function getHeartbeatInterval(): int
    {
        return max(1, (int) ($this->leaseSeconds / 3));
    }

    private function checkControl(): bool
    {
        $build = $this->buildStore->getOwnedBuild($this->buildId, $this->workerId, $this->leaseToken);
        if (null === $build) {
            $this->leaseLost = true;
            $this->stopped = true;
            $this->logger?->warning(
                sprintf('Build #%d lease was lost (the build was taken over or deleted).', $this->buildId)
            );

            return false;
        }

        if ($build->isCancelRequested() || $build->isDeleted()) {
            $this->cancelRequested = true;
            $this->stopped = true;
            $this->logger?->notice(
                sprintf('Build #%d cancellation was requested.', $this->buildId)
            );

            return false;
        }

        if (Build::STATUS_RUNNING !== $build->getStatus()) {
            $this->leaseLost = true;
            $this->stopped = true;
            $this->logger?->warning(
                sprintf(
                    'Build #%d status changed from "running" to "%s" while the lease was active.',
                    $this->buildId,
                    (string) $build->getStatus()
                )
            );

            return false;
        }

        return true;
    }

    private function heartbeat(): bool
    {
        if (!$this->buildStore->renewLease($this->buildId, $this->workerId, $this->leaseToken, $this->leaseSeconds)) {
            $this->leaseLost = true;
            $this->stopped = true;
            $this->logger?->warning(
                sprintf('Unable to renew the lease of build #%d.', $this->buildId)
            );

            return false;
        }

        $this->lastHeartbeatAt = time();

        if (null !== $this->onHeartbeat) {
            ($this->onHeartbeat)();
        }

        return true;
    }
}
