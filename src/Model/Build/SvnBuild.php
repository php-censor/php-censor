<?php

declare(strict_types=1);

namespace PHPCensor\Model\Build;

use Exception;
use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;

use function escapeshellarg;
use function is_array;
use function ltrim;
use function rtrim;
use function str_contains;
use function trim;

/**
 * Remote Subversion Build Model.
 *
 * @author Nadir Dzhilkibaev <imam.sharif@gmail.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class SvnBuild extends TypedBuild
{
    protected string $svnCommand = 'svn export -q --non-interactive ';

    /**
     * Get the URL to be used to clone this remote repository.
     *
     * @return string
     */
    protected function getCloneUrl()
    {
        $url = rtrim($this->getProject()->getReference(), '/') . '/';
        $branch = ltrim($this->getBranch(), '/');

        // For empty default branch or default branch name like "/trunk" or "trunk" (-> "trunk")
        if (empty($branch) || 'trunk' === $branch) {
            $url .= 'trunk';
        // For default branch with standard default branch directory ("branches") like "/branch-1" or "branch-1"
        // (-> "branches/branch-1")
        } elseif (!str_contains($branch, '/')) {
            $url .= 'branches/' . $branch;
        // For default branch with non-standard branch directory like "/branch/branch-1" or "branch/branch-1"
        // (-> "branch/branch-1")
        } else {
            $url .= $branch;
        }

        return $url;
    }

    protected function extendSvnCommandFromConfig(Builder $builder): void
    {
        $cmd = $this->svnCommand;

        $buildSettings = $builder->getConfig('build_settings');
        if ($buildSettings) {
            if (isset($buildSettings['svn']) && is_array($buildSettings['svn'])) {
                foreach ($buildSettings['svn'] as $key => $value) {
                    $cmd .= " --{$key} {$value} ";
                }
            }

            if (isset($buildSettings['clone_depth']) && 0 < (int) $buildSettings['clone_depth']) {
                $cmd .= ' --depth ' . (int) $buildSettings['clone_depth'] . ' ';
            }
        }

        $this->svnCommand = $cmd;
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
        $this->extendSvnCommandFromConfig($builder);

        $key = trim($this->getProject()->getSshPrivateKey());

        if (!empty($key)) {
            $success = $this->cloneBySsh($builder, $buildPath);
        } else {
            $success = $this->cloneByHttp($builder, $buildPath);
        }

        if (!$success) {
            $builder->logFailure('Failed to export remote subversion repository.');

            return false;
        }

        return $this->handleConfig($builder, $buildPath);
    }

    /**
     * Use an HTTP-based svn export.
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function cloneByHttp(Builder $builder, $cloneTo)
    {
        $cmd = $this->svnCommand;

        if (!empty($this->getCommitId())) {
            $cmd .= ' -r %s %s %s';
            $success = $builder->executeCommand(
                $cmd,
                escapeshellarg($this->getCommitId()),
                escapeshellarg($this->getCloneUrl()),
                escapeshellarg($cloneTo)
            );
        } else {
            $cmd .= ' %s %s';
            $success = $builder->executeCommand(
                $cmd,
                escapeshellarg($this->getCloneUrl()),
                escapeshellarg($cloneTo)
            );
        }

        return $success;
    }

    /**
     * Use an SSH-based svn export.
     *
     * @param string $cloneTo
     *
     * @return bool
     */
    protected function cloneBySsh(Builder $builder, $cloneTo)
    {
        $keyFile = $this->writeSshKey();
        $sshWrapper = null;

        try {
            $sshWrapper = $this->writeSshWrapper($keyFile);
            $cmd = 'export SVN_SSH="' . $sshWrapper . '" && ' . $this->svnCommand . ' %s %s';

            $success = $builder->executeCommand(
                $cmd,
                escapeshellarg($this->getCloneUrl()),
                escapeshellarg($cloneTo)
            );
        } finally {
            // Remove the key file and svn wrapper, even when the export throws:
            $this->removeTemporaryFiles($keyFile, $sshWrapper);
        }

        return $success;
    }
}
