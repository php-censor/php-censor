<?php

declare(strict_types=1);

namespace PHPCensor\Model\Build;

use Exception;
use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use Psr\Log\LogLevel;

use function escapeshellarg;
use function in_array;
use function trim;

/**
 * Remote Git Build Model.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class GitBuild extends TypedBuild
{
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

        if ($success) {
            $success = $this->mergeBranches($builder, $buildPath);
        }

        if (!$success) {
            $builder->logFailure('Failed to clone remote git repository.');

            return false;
        }

        return $this->handleConfig($builder, $buildPath);
    }

    /**
     * @param string $buildPath
     *
     * @return bool
     */
    protected function mergeBranches(Builder $builder, $buildPath)
    {
        $branches = $this->getExtra('branches');
        if (!empty($branches)) {
            $cmd = 'cd %s && git merge --quiet %s';
            foreach ($branches as $branch) {
                $success = $builder->executeCommand(
                    $cmd,
                    escapeshellarg($buildPath),
                    escapeshellarg('origin/' . $branch)
                );
                if (!$success) {
                    $builder->log('Fail merge branch origin/' . $branch, LogLevel::ERROR);

                    return false;
                }
                $builder->log('Merged branch origin/' . $branch, LogLevel::INFO);
            }
        }

        return true;
    }

    /**
     * Use an HTTP-based git clone.
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function cloneByHttp(Builder $builder, $cloneTo)
    {
        $cmd = 'cd .. && git clone --recursive ';

        $buildSettings = $builder->getConfig('build_settings');
        if ($buildSettings && isset($buildSettings['clone_depth']) && (0 < (int) $buildSettings['clone_depth'])) {
            $cmd .= ' --depth ' . (int) $buildSettings['clone_depth'] . ' ';
        }

        $cmd .= ' -b %s %s %s';
        $success = $builder->executeCommand(
            $cmd,
            escapeshellarg($this->getBranch()),
            escapeshellarg($this->getCloneUrl()),
            escapeshellarg($cloneTo)
        );

        if ($success) {
            $success = $this->postCloneSetup($builder, $cloneTo);
        }

        return $success;
    }

    /**
     * Use an SSH-based git clone.
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function cloneBySsh(Builder $builder, $cloneTo)
    {
        $keyFile = $this->writeSshKey();
        $gitSshWrapper = null;

        try {
            $gitSshWrapper = $this->writeSshWrapper($keyFile);

            // Do the git clone:
            $cmd = 'cd .. && git clone --recursive ';

            $buildSettings = $builder->getConfig('build_settings');
            if ($buildSettings && isset($buildSettings['clone_depth']) && (0 < (int) $buildSettings['clone_depth'])) {
                $cmd .= ' --depth ' . (int) $buildSettings['clone_depth'] . ' ';
            }

            $cmd .= ' -b %s %s %s';
            $cmd = 'export GIT_SSH="' . $gitSshWrapper . '" && ' . $cmd;

            $success = $builder->executeCommand(
                $cmd,
                escapeshellarg($this->getBranch()),
                escapeshellarg($this->getCloneUrl()),
                escapeshellarg($cloneTo),
            );

            if ($success) {
                $extra = [
                    'git_ssh_wrapper' => $gitSshWrapper,
                ];

                $success = $this->postCloneSetup($builder, $cloneTo, $extra);
            }
        } finally {
            // Remove the key file and git wrapper, even when the clone throws:
            $this->removeTemporaryFiles($keyFile, $gitSshWrapper);
        }

        return $success;
    }

    /**
     * Handle any post-clone tasks, like switching branches.
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function postCloneSetup(Builder $builder, $cloneTo, ?array $extra = null)
    {
        $success = true;
        $commitId = $this->getCommitId();
        $chdir = 'cd %s';

        // A fresh environment build stays on its branch head: its commit may belong to one of the merged branches.
        // A rebuild always checks out the commit of the build it copies, which is the head its parent built.
        $isRebuild = null !== $this->getParentId();

        if (!empty($commitId) && (empty($this->getEnvironmentId()) || $isRebuild)) {
            $branch = (string) $this->getBranch();

            if ('' !== $branch && !in_array($this->getSource(), Build::$pullRequestSources, true)) {
                // Stay on the branch, moved to the commit: deploy tools (Magallanes) read the current branch and
                // check it out again, which on a detached HEAD would deploy the branch head instead of the commit.
                $success = $builder->executeCommand(
                    $chdir . ' && git checkout --quiet -B %s %s',
                    escapeshellarg($cloneTo),
                    escapeshellarg($branch),
                    escapeshellarg($commitId)
                );
            } else {
                // A pull request build is on its own local branch, which the base branch must not replace.
                $success = $builder->executeCommand(
                    $chdir . ' && git checkout --quiet %s',
                    escapeshellarg($cloneTo),
                    escapeshellarg($commitId)
                );
            }
        }

        // Always update the commit hash with the actual HEAD hash
        if ($builder->executeCommand($chdir . ' && git rev-parse HEAD', escapeshellarg($cloneTo))) {
            $commitId = trim($builder->getLastOutput());

            $this->setCommitId($commitId);

            if ($builder->executeCommand($chdir . ' && git log -1 --pretty=format:%%s %s', $cloneTo, escapeshellarg($commitId))) {
                $this->setCommitMessage(trim($builder->getLastOutput()));
            }

            if ($builder->executeCommand($chdir . ' && git log -1 --pretty=format:%%ae %s', $cloneTo, escapeshellarg($commitId))) {
                $this->setCommitterEmail(trim($builder->getLastOutput()));
            }
        }

        return $success;
    }
}
