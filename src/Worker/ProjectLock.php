<?php

declare(strict_types=1);

namespace PHPCensor\Worker;

use PHPCensor\Common\Exception\RuntimeException;

use function error_get_last;
use function fclose;
use function flock;
use function fopen;
use function is_dir;
use function mkdir;
use function sprintf;

/**
 * Prevents the workers of a same host from running several builds of a same project at the same time.
 *
 * The system releases the lock when the worker dies, so a crash never leaves a project locked. The lock files are kept
 * on purpose: removing one while another worker opens it would let two workers lock the same project.
 */
class ProjectLock
{
    /**
     * @var resource|null
     */
    private $handle;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Locks a project without waiting.
     *
     * @return bool false when the project is locked by another worker
     *
     * @throws RuntimeException when the lock file cannot be used
     */
    public function acquire(int $projectId): bool
    {
        $this->release();

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Unable to create the lock directory "%s".', $this->directory));
        }

        // "e" (close-on-exec): the commands run by the build must not inherit the lock.
        $path = sprintf('%s/project-%d.lock', $this->directory, $projectId);
        $handle = @fopen($path, 'ce');
        if (false === $handle) {
            throw new RuntimeException(sprintf('Unable to open the lock file "%s": %s', $path, error_get_last()['message'] ?? 'unknown error'));
        }

        if (!flock($handle, \LOCK_EX | \LOCK_NB, $wouldBlock)) {
            fclose($handle);

            if (1 !== $wouldBlock) {
                throw new RuntimeException(sprintf('Unable to lock the file "%s".', $path));
            }

            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if (null === $this->handle) {
            return;
        }

        flock($this->handle, \LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
