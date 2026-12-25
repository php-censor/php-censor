<?php

declare(strict_types=1);

namespace PHPCensor\Model\Build;

use Exception;
use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;

use function escapeshellarg;
use function is_file;
use function is_link;
use function parse_ini_file;
use function sprintf;
use function str_ends_with;
use function substr;
use function symlink;
use function unlink;

/**
 * Local Build Model.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class LocalBuild extends TypedBuild
{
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
        $reference = $this->getProject()->getReference();
        $reference = str_ends_with($reference, '/') ? substr($reference, 0, -1) : $reference;
        $buildPath = substr($buildPath, 0, -1);

        // If there's a /config file in the reference directory, it is probably a bare repository
        // which we'll extract into our build path directly.
        if (is_file($reference . '/config')
            && true === $this->handleBareRepository($builder, $reference, $buildPath)) {
            return $this->handleConfig($builder, $buildPath);
        }

        $configHandled = $this->handleConfig($builder, $reference);

        if (false === $configHandled) {
            return false;
        }

        $buildSettings = $builder->getConfig('build_settings');

        if (isset($buildSettings['prefer_symlink']) && true === $buildSettings['prefer_symlink']) {
            return $this->handleSymlink($builder, $reference, $buildPath);
        }
        $cmd = 'mkdir -p %s && cp -Rf %s %s';
        $builder->executeCommand(
            $cmd,
            escapeshellarg($buildPath),
            escapeshellarg($reference . '/.'),
            escapeshellarg($buildPath . '/'),
        );

        return true;
    }

    /**
     * Check if this is a "bare" git repository, and if so, unarchive it.
     *
     * @param string $reference
     * @param string $buildPath
     *
     * @return bool
     */
    protected function handleBareRepository(Builder $builder, $reference, $buildPath)
    {
        $gitConfig = parse_ini_file($reference . '/config', true);

        // If it is indeed a bare repository, then extract it into our build path:
        if ($gitConfig['core']['bare']) {
            // --end-of-options keeps the branch from being parsed as an option of git archive
            // (for example, --output=<path> would open an arbitrary file for writing);
            // it requires Git 2.24 or newer:
            $cmd = 'mkdir %2$s; git --git-dir=%1$s archive --end-of-options %3$s | tar -x -C %2$s';
            $builder->executeCommand(
                $cmd,
                escapeshellarg($reference),
                escapeshellarg($buildPath),
                escapeshellarg($this->getBranch())
            );

            return true;
        }

        return false;
    }

    /**
     * Create a symlink if required.
     *
     * @param string $reference
     * @param string $buildPath
     *
     * @return bool
     */
    protected function handleSymlink(Builder $builder, $reference, $buildPath)
    {
        if (is_link($buildPath) && is_file($buildPath)) {
            unlink($buildPath);
        }

        $builder->log(sprintf('Symlinking: %s to %s', $reference, $buildPath));

        if (!symlink($reference, $buildPath)) {
            $builder->logFailure('Failed to symlink.');

            return false;
        }

        return true;
    }
}
