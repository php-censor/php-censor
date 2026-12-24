<?php

declare(strict_types=1);

namespace PHPCensor\Model;

use DateTime;
use DirectoryIterator;
use Exception;
use PHPCensor\Builder;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\Exception\HttpException;
use PHPCensor\Helper\Lang;
use PHPCensor\Helper\SshKey;
use PHPCensor\Model\Base\Build as BaseBuild;
use PHPCensor\Plugin\PhpParallelLint;
use PHPCensor\Store\BuildErrorStore;
use PHPCensor\Store\ProjectStore;
use PHPCensor\ZeroConfigPluginInterface;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Parser as YamlParser;
use Throwable;

use function array_filter;
use function array_replace_recursive;
use function array_values;
use function bccomp;
use function bcsub;
use function chmod;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function json_encode;
use function md5;
use function realpath;
use function rtrim;
use function sprintf;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Build extends BaseBuild
{
    final public const string STAGE_SETUP = 'setup';
    final public const string STAGE_TEST = 'test';
    final public const string STAGE_DEPLOY = 'deploy';
    final public const string STAGE_COMPLETE = 'complete';
    final public const string STAGE_SUCCESS = 'success';
    final public const string STAGE_FAILURE = 'failure';
    final public const string STAGE_FIXED = 'fixed';
    final public const string STAGE_BROKEN = 'broken';

    public static array $pullRequestSources = [
        self::SOURCE_WEBHOOK_PULL_REQUEST_CREATED,
        self::SOURCE_WEBHOOK_PULL_REQUEST_UPDATED,
        self::SOURCE_WEBHOOK_PULL_REQUEST_APPROVED,
        self::SOURCE_WEBHOOK_PULL_REQUEST_MERGED,
    ];

    public static array $webhookSources = [
        self::SOURCE_WEBHOOK_PUSH,
        self::SOURCE_WEBHOOK_PULL_REQUEST_CREATED,
        self::SOURCE_WEBHOOK_PULL_REQUEST_UPDATED,
        self::SOURCE_WEBHOOK_PULL_REQUEST_APPROVED,
        self::SOURCE_WEBHOOK_PULL_REQUEST_MERGED,
    ];

    /**
     * In-repository config files, by priority.
     */
    private const array REPOSITORY_CONFIG_FILES = [
        '.php-censor.yaml',
        '.php-censor.yml',
    ];

    protected array $totalErrorsCount = [];

    protected string $buildDirectory;

    protected string $buildBranchDirectory;

    /**
     * @return Project|null
     *
     * @throws HttpException
     */
    public function getProject()
    {
        $projectId = $this->getProjectId();
        if (!$projectId) {
            return null;
        }

        /** @var ProjectStore $projectStore */
        $projectStore = $this->storeRegistry->get('Project');

        return $projectStore->getById($projectId);
    }

    /**
     * Get BuildError models by BuildId for this Build.
     *
     * @return BuildError[]
     */
    public function getBuildBuildErrors()
    {
        return $this->storeRegistry->get('BuildError')->getByBuildId($this->getId());
    }

    /**
     * Get BuildMeta models by BuildId for this Build.
     *
     * @return BuildMeta[]
     */
    public function getBuildBuildMetas()
    {
        return $this->storeRegistry->get('BuildMeta')->getByBuildId($this->getId());
    }

    /**
     * Get link to commit from another source (i.e. Github).
     */
    public function getCommitLink()
    {
        return '#';
    }

    /**
     * Get link to branch from another source (i.e. Github).
     */
    public function getBranchLink()
    {
        return '#';
    }

    /**
     * Get remote branch (from pull request) from another source (i.e. Github).
     */
    public function getRemoteBranch()
    {
        return $this->getExtra('remote_branch');
    }

    /**
     * Get link to remote branch (from pull request) from another source (i.e. Github).
     */
    public function getRemoteBranchLink()
    {
        return '#';
    }

    /**
     * Get link to tag from another source (i.e. Github).
     */
    public function getTagLink()
    {
        return '#';
    }

    /**
     * Return a template to use to generate a link to a specific file.
     *
     * @return string|null
     */
    public function getFileLinkTemplate()
    {
        return null;
    }

    /**
     * Send status updates to any relevant third parties (i.e. Github).
     */
    public function sendStatusPostback()
    {
        return false;
    }

    /**
     * @return string
     *
     * @throws HttpException
     */
    public function getProjectTitle()
    {
        $project = $this->getProject();

        return $project ? $project->getTitle() : '';
    }

    /**
     * Store build metadata.
     *
     * @param string $key
     */
    public function storeMeta($key, mixed $value): void
    {
        $value = json_encode($value);

        $this->storeRegistry->get('Build')->setMeta($this->getId(), $key, $value);
    }

    /**
     * Is this build successful?
     */
    public function isSuccessful()
    {
        return self::STATUS_SUCCESS === $this->getStatus();
    }

    /**
     * @return bool
     *
     * @throws Exception
     */
    public function handleConfigBeforeClone(Builder $builder)
    {
        $buildConfig = $this->getProject()->getBuildConfig();

        if ($buildConfig) {
            $yamlParser = new YamlParser();
            $buildConfig = $yamlParser->parse($buildConfig);

            if ($buildConfig && is_array($buildConfig)) {
                $builder->logDebug('Config before repository clone (DB): ' . json_encode($buildConfig));

                $builder->setConfig($buildConfig);
                if (!empty($buildConfig['build_settings']['php'])) {
                    $builder->setPhpExecutable($buildConfig['build_settings']['php']);
                }
            }
        }

        return true;
    }

    /**
     * @throws Exception
     */
    protected function handleConfig(Builder $builder, string $buildPath): bool
    {
        $yamlParser = new YamlParser();
        $overwriteBuildConfig = $this->getProject()->getOverwriteBuildConfig();
        $buildConfig = $builder->getConfig();

        $repositoryConfig = $this->getZeroConfigPlugins();
        $repositoryConfigFrom = '<empty config>';

        $repositoryConfigFiles = array_values(array_filter(
            self::REPOSITORY_CONFIG_FILES,
            static fn (string $file): bool => is_file($buildPath . '/' . $file)
        ));

        if (isset($repositoryConfigFiles[1])
            && realpath($buildPath . '/' . $repositoryConfigFiles[0]) !== realpath($buildPath . '/' . $repositoryConfigFiles[1])
        ) {
            $builder->logWarning(sprintf(
                'Both "%1$s" and "%2$s" exist in the repository: "%1$s" takes precedence.',
                $repositoryConfigFiles[0],
                $repositoryConfigFiles[1]
            ));
        }

        if ($repositoryConfigFiles) {
            $parsedConfig = $yamlParser->parse(
                file_get_contents($buildPath . '/' . $repositoryConfigFiles[0])
            );

            if (is_array($parsedConfig)) {
                $repositoryConfigFrom = $repositoryConfigFiles[0];
                $repositoryConfig = $parsedConfig;
            } else {
                $builder->logWarning(sprintf(
                    'In-repository config file "%s" is empty or invalid: the default config is used instead.',
                    $repositoryConfigFiles[0]
                ));
            }
        }

        if (isset($repositoryConfig['build_settings']['clone_depth'])) {
            $builder->logWarning(sprintf(
                'Option "build_settings.clone_depth" supported only in additional DB project config.' .
                ' Please move this option to DB config from your in-repository config file ("%s").',
                $repositoryConfigFrom
            ));
        }

        if (!$buildConfig) {
            $builder->logDebug(
                sprintf('Build config from repository (%s)', $repositoryConfigFrom)
            );

            $buildConfig = $repositoryConfig;
        } elseif ($buildConfig && !$overwriteBuildConfig) {
            $builder->logDebug(
                sprintf('Build config from project (DB) + config from repository (%s)', $repositoryConfigFrom)
            );

            $buildConfig = array_replace_recursive($repositoryConfig, $buildConfig);
        } elseif ($buildConfig) {
            $builder->logDebug('Build config from project (DB)');
        }

        if ($buildConfig && is_array($buildConfig)) {
            $builder->logDebug('Final config: ' . json_encode($buildConfig));

            $builder->setConfig($buildConfig);
            if (!empty($buildConfig['build_settings']['php'])) {
                $builder->setPhpExecutable($buildConfig['build_settings']['php']);
            }
        }

        return true;
    }

    /**
     * Get an array of plugins to run if there's no .php-censor.yml (or .php-censor.yaml) file.
     *
     * @return array
     *
     * @throws ReflectionException
     */
    protected function getZeroConfigPlugins()
    {
        $pluginDir = SRC_DIR . 'Plugin/';
        $dir = new DirectoryIterator($pluginDir);

        $config = [
            'build_settings' => [
                'ignore' => [
                    'vendor',
                ],
            ],
        ];

        foreach ($dir as $item) {
            if ($item->isDot()) {
                continue;
            }

            if (!$item->isFile()) {
                continue;
            }

            if ('php' !== $item->getExtension()) {
                continue;
            }

            $className = 'PHPCensor\Plugin\\' . $item->getBasename('.php');

            $reflectedPlugin = new ReflectionClass($className);

            if (!$reflectedPlugin->implementsInterface(ZeroConfigPluginInterface::class)) {
                continue;
            }

            foreach ([self::STAGE_SETUP, self::STAGE_TEST] as $stage) {
                if ($className::canExecuteOnStage($stage, $this)) {
                    $pluginName = $className::pluginName();
                    $stepName = sprintf('%s_step', $pluginName);

                    $pluginConfig = [
                        'plugin' => $pluginName,
                        'zero_config' => true,
                    ];

                    if (PhpParallelLint::pluginName() === $pluginName) {
                        $pluginConfig['allow_failures'] = true;
                    }

                    $config[$stage][$stepName] = $pluginConfig;
                }
            }
        }

        return $config;
    }

    /**
     * Allows specific build types (e.g. Github) to report violations back to their respective services.
     */
    public function reportError(
        Builder $builder,
        string $plugin,
        string $message,
        int $severity = BuildError::SEVERITY_NORMAL,
        ?string $file = null,
        ?int $lineStart = null,
        ?int $lineEnd = null,
    ): void {
        $writer = $builder->getBuildErrorWriter();
        $writer->write(
            $plugin,
            $message,
            $severity,
            $file,
            $lineStart,
            $lineEnd
        );
    }

    /**
     * @return string|null
     */
    public function getBuildDirectory()
    {
        if (!$this->getId()) {
            return null;
        }

        $createDate = $this->getCreateDate();
        if (empty($this->buildDirectory)) {
            $this->buildDirectory = $this->getProjectId() . '/' . $this->getId() . '_' . substr(
                md5(
                    $this->getId() . '_' . ($createDate ? $createDate->format('Y-m-d H:i:s') : null)
                ),
                0,
                8
            );
        }

        return $this->buildDirectory;
    }

    /**
     * @return string|null
     */
    public function getBuildBranchDirectory()
    {
        if (!$this->getId()) {
            return null;
        }

        $createDate = $this->getCreateDate();
        if (empty($this->buildBranchDirectory)) {
            $this->buildBranchDirectory = $this->getProjectId() . '/' . $this->getBranch() . '_' . substr(
                md5(
                    $this->getBranch() . '_' . ($createDate ? $createDate->format('Y-m-d H:i:s') : null)
                ),
                0,
                8
            );
        }

        return $this->buildBranchDirectory;
    }

    /**
     * @return string|null
     */
    public function getBuildPath()
    {
        if (!$this->getId()) {
            return null;
        }

        return rtrim(
            realpath(RUNTIME_DIR . 'builds'),
            '/\\'
        ) . '/' . $this->getBuildDirectory() . '/';
    }

    /**
     * Removes the build directory.
     */
    public function removeBuildDirectory(bool $withArtifacts = false): void
    {
        // Get the path and remove the trailing slash as this may prompt PHP
        // to see this as a directory even if it's a link.
        $buildPath = rtrim($this->getBuildPath(), '/');

        if (!$buildPath || !is_dir($buildPath)) {
            return;
        }

        try {
            $fileSystem = new Filesystem();

            if (is_link($buildPath)) {
                // Remove the symlink without using recursive.
                exec(sprintf('rm "%s"', $buildPath));
            } else {
                $fileSystem->remove($buildPath);
            }

            if ($withArtifacts) {
                $buildDirectory = $this->getBuildDirectory();

                $fileSystem->remove(PUBLIC_DIR . 'artifacts/pdepend/' . $buildDirectory);
                $fileSystem->remove(PUBLIC_DIR . 'artifacts/phpunit/' . $buildDirectory);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Get the number of seconds a build has been running for.
     *
     * @return int
     */
    public function getDuration()
    {
        $start = $this->getStartDate();

        if (empty($start)) {
            return 0;
        }

        $end = $this->getFinishDate();

        if (empty($end)) {
            $end = new DateTime();
        }

        return $end->getTimestamp() - $start->getTimestamp();
    }

    /**
     * Create a working copy by cloning, copying, or similar.
     *
     * @param string $buildPath
     *
     * @return bool
     */
    public function createWorkingCopy(Builder $builder, $buildPath)
    {
        return false;
    }

    /**
     * Create an SSH key file on disk for this build.
     *
     * @return string
     *
     * @throws HttpException
     */
    protected function writeSshKey()
    {
        $tempKeyFile = tempnam(sys_get_temp_dir(), 'key_');

        // tempnam() creates the file with 0600 permissions, as required by ssh.
        file_put_contents($tempKeyFile, SshKey::normalizePrivateKey($this->getProject()->getSshPrivateKey()));

        return $tempKeyFile;
    }

    /**
     * Remove the SSH key file and wrapper script written for a clone.
     */
    protected function removeTemporaryFiles(?string ...$files): void
    {
        foreach ($files as $file) {
            if (null !== $file && is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Create an SSH wrapper script for git and svn to use, to disable host key checking, etc.
     *
     * @param string $keyFile
     *
     * @return string
     */
    protected function writeSshWrapper($keyFile)
    {
        $sshFlags = '-o CheckHostIP=no -o IdentitiesOnly=yes -o StrictHostKeyChecking=no -o PasswordAuthentication=no';

        // -i rather than "-o IdentityFile=": ssh would split a path with spaces in an -o option.
        $identityFile = escapeshellarg($keyFile);

        // Write out the wrapper script for this build ("$@" keeps the arguments of git/hg/svn as they are):
        $script = <<<OUT
            #!/bin/sh
            exec ssh {$sshFlags} -i {$identityFile} "\$@"

            OUT;
        $tempShFile = tempnam(sys_get_temp_dir(), 'sh_');

        file_put_contents($tempShFile, $script);
        chmod($tempShFile, 0o700);

        return $tempShFile;
    }

    /**
     * @return string
     */
    public function getSourceHumanize()
    {
        $parentId = $this->getParentId();
        $parentLink = '<a href="' . APP_URL . 'build/view/' . $parentId . '">#' . $parentId . '</a>';

        return match ($this->getSource()) {
            self::SOURCE_WEBHOOK_PUSH => Lang::get('source_webhook_push'),
            self::SOURCE_WEBHOOK_PULL_REQUEST_CREATED => Lang::get('source_webhook_pull_request_created'),
            self::SOURCE_WEBHOOK_PULL_REQUEST_UPDATED => Lang::get('source_webhook_pull_request_updated'),
            self::SOURCE_WEBHOOK_PULL_REQUEST_APPROVED => Lang::get('source_webhook_pull_request_approved'),
            self::SOURCE_WEBHOOK_PULL_REQUEST_MERGED => Lang::get('source_webhook_pull_request_merged'),
            self::SOURCE_MANUAL_WEB => Lang::get('source_manual_web'),
            self::SOURCE_MANUAL_REBUILD_WEB => Lang::get('source_manual_rebuild_web', $parentLink),
            self::SOURCE_MANUAL_CONSOLE => Lang::get('source_manual_console'),
            self::SOURCE_MANUAL_REBUILD_CONSOLE => Lang::get('source_manual_rebuild_console', $parentLink),
            self::SOURCE_PERIODICAL => Lang::get('source_periodical'),
            default => Lang::get('source_unknown'),
        };
    }

    /**
     * Gets the total number of errors for a given build.
     *
     * @param string|null $plugin
     * @param int|null    $severity
     * @param string|null $isNew
     *
     * @return int
     *
     * @throws Exception
     */
    public function getTotalErrorsCount($plugin = null, $severity = null, $isNew = null)
    {
        if (null === $plugin && null === $severity && null === $isNew) {
            return (int) $this->getErrorsTotal();
        }

        $key =
            $plugin . ':' .
            ((null === $severity) ? 'null' : (int) $severity) . ':' .
            $isNew;

        if (!isset($this->totalErrorsCount[$key])) {
            /** @var BuildErrorStore $store */
            $store = $this->storeRegistry->get('BuildError');

            $this->totalErrorsCount[$key] = $store->getErrorTotalForBuild(
                $this->getId(),
                $plugin,
                $severity,
                $isNew
            );
        }

        return $this->totalErrorsCount[$key];
    }

    /**
     * @throws InvalidArgumentException
     * @throws HttpException
     */
    public function getErrorsTrend(): array
    {
        $total = (int) $this->getErrorsTotal();
        $previous = (int) $this->getErrorsTotalPrevious();

        if ($previous > $total) {
            return [
                'trend' => 1,
                'delta' => $total - $previous,
            ];
        }
        if ($previous < $total) {
            return [
                'trend' => -1,
                'delta' => $total - $previous,
            ];
        }

        return [
            'trend' => 0,
            'delta' => 0,
        ];
    }

    /**
     * @throws InvalidArgumentException
     * @throws HttpException
     */
    public function getTestCoverageTrend(): array
    {
        $total = $this->getTestCoverage();
        $previous = $this->getTestCoveragePrevious();

        $total ??= '0.00';

        $previous ??= '0.00';

        return [
            'trend' => bccomp($previous, $total, 2),
            'delta' => bcsub($total, $previous, 2),
        ];
    }
}
