<?php

declare(strict_types=1);

namespace PHPCensor\Model\Build;

use Exception;
use Override;
use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build;
use PHPCensor\StoreRegistry;

use function escapeshellarg;
use function trim;

/**
 * Mercurial Build Model.
 *
 * @author Pavel Gopanenko <pavelgopanenko@gmail.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class HgBuild extends Build
{
    public function __construct(
        protected ConfigurationInterface $configuration,
        StoreRegistry $storeRegistry,
        array $initialData = [],
    ) {
        parent::__construct($storeRegistry, $initialData);
    }

    /**
     * Get the URL to be used to clone this remote repository.
     *
     * @return string
     */
    protected function getCloneUrl()
    {
        return $this->getProject()->getReference();
    }

    /**
     * Create a working copy by cloning, copying, or similar.
     *
     * @param string $buildPath
     *
     * @return bool
     *
     * @throws Exception
     */
    #[Override]
    public function createWorkingCopy(Builder $builder, $buildPath)
    {
        $key = trim($this->getProject()->getSshPrivateKey());

        if (!empty($key)) {
            $success = $this->cloneBySsh($builder, $buildPath);
        } else {
            $success = $this->cloneByHttp($builder, $buildPath);
        }

        if (!$success) {
            $builder->logFailure('Failed to clone remote hg repository.');

            return false;
        }

        return $this->handleConfig($builder, $buildPath);
    }

    /**
     * Use a HTTP-based hg clone.
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function cloneByHttp(Builder $builder, $cloneTo)
    {
        // Mercurial scans every argument for --config before it reads the command, so a branch
        // like "--config=alias.clone=!<shell command>" would be applied as a config option and
        // its alias would replace the clone command. The branch is passed as the value of
        // --rev= (consumed as a value, never parsed as an option), and -- ends the option
        // parsing for the positional arguments:
        return $builder->executeCommand(
            'hg clone --rev=%s -- %s %s',
            escapeshellarg($this->getBranch()),
            escapeshellarg($this->getCloneUrl()),
            escapeshellarg($cloneTo)
        );
    }

    /**
     * Use an SSH-based hg clone.
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function cloneBySsh(Builder $builder, $cloneTo)
    {
        $keyFile = $this->writeSshKey();

        try {
            // Not the git/svn wrapper: its StrictHostKeyChecking=no would drop the host key checking hg relies on.
            // The branch is passed as the value of --rev= and -- ends the option parsing (see cloneByHttp):
            $success = $builder->executeCommand(
                'hg clone --ssh %s --rev=%s -- %s %s',
                escapeshellarg('ssh -i ' . escapeshellarg($keyFile)),
                escapeshellarg($this->getBranch()),
                escapeshellarg($this->getCloneUrl()),
                escapeshellarg($cloneTo)
            );

            if ($success) {
                $success = $this->postCloneSetup($builder, $cloneTo);
            }
        } finally {
            // Remove the key file, even when the clone throws:
            $this->removeTemporaryFiles($keyFile);
        }

        return $success;
    }

    /**
     * Handle post-clone tasks (switching branch, etc.).
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function postCloneSetup(Builder $builder, $cloneTo, ?array $extra = null)
    {
        $success = true;
        $commitId = $this->getCommitId();

        // Allow switching to a specific branch:
        if (!empty($commitId)) {
            // --rev= keeps the branch from being parsed as an option or a config alias (see cloneByHttp):
            $cmd = 'cd %s && hg checkout --rev=%s';
            $success = $builder->executeCommand(
                $cmd,
                escapeshellarg($cloneTo),
                escapeshellarg($this->getBranch())
            );
        }

        return $success;
    }
}
