<?php

declare(strict_types=1);

namespace PHPCensor;

use DateTime;
use Exception;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Exception\BuildCancelledException;
use PHPCensor\Exception\BuildLeaseLostException;
use PHPCensor\Helper\BuildInterpolator;
use PHPCensor\Helper\CommandExecutor;
use PHPCensor\Helper\CommandExecutorInterface;
use PHPCensor\Logging\BuildLogger;
use PHPCensor\Model\Build;
use PHPCensor\Plugin\Util\Executor;
use PHPCensor\Plugin\Util\Factory as PluginFactory;
use PHPCensor\Store\BuildErrorWriter;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\Worker\BuildLease;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

use function chdir;
use function file_get_contents;
use function in_array;
use function is_dir;
use function json_decode;
use function rtrim;
use function sprintf;
use function str_replace;
use function trim;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Builder
{
    final public const string PHP_CLI_TAG = '%PHP%';

    protected string $phpExecutable = 'php';

    public string $buildPath = '';

    /**
     * @var string[]
     */
    public array $ignore = [];

    public string $binaryPath = '';

    public string $priorityPath = 'local';

    public string $directory = '';

    protected ?string $currentStage = null;

    protected bool $verbose = true;

    protected LoggerInterface $logger;

    protected array $config = [];

    protected BuildInterpolator $interpolator;

    protected BuildStore $store;

    protected Executor $pluginExecutor;

    protected CommandExecutorInterface $commandExecutor;

    protected BuildErrorWriter $buildErrorWriter;

    protected ?BuildLease $lease = null;

    public function __construct(
        protected ConfigurationInterface $configuration,
        protected DatabaseManager $databaseManager,
        protected StoreRegistry $storeRegistry,
        protected Build $build,
        protected BuildLogger $buildLogger,
    ) {
        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');
        /** @var SecretStore $secretStore */
        $secretStore = $this->storeRegistry->get('Secret');
        /** @var EnvironmentStore $environmentStore */
        $environmentStore = $this->storeRegistry->get('Environment');

        $this->store = $buildStore;

        $pluginFactory = new PluginFactory($this, $build);

        $this->pluginExecutor = new Executor(
            $this->storeRegistry,
            $pluginFactory,
            $this->buildLogger,
            $buildStore
        );
        $this->pluginExecutor->setTickCallback(fn () => $this->tick());

        $executorClass = CommandExecutor::class;
        $this->commandExecutor = new $executorClass(
            $this->buildLogger,
            ROOT_DIR,
            $this->verbose,
            (int) $this->configuration->get('php-censor.build.timeout', CommandExecutor::DEFAULT_TIMEOUT),
            (int) $this->configuration->get('php-censor.build.idle_timeout', CommandExecutor::DEFAULT_IDLE_TIMEOUT),
        );

        $this->interpolator = new BuildInterpolator($environmentStore, $secretStore);
        $this->buildErrorWriter = new BuildErrorWriter(
            $this->configuration,
            $this->databaseManager,
            $this->storeRegistry,
            $this->build->getProjectId(),
            $this->build->getId()
        );

        if ($this->configuration->has('php-censor.php')) {
            $this->phpExecutable = $this->configuration->get('php-censor.php');
        }
    }

    public function getBuildLogger(): BuildLogger
    {
        return $this->buildLogger;
    }

    public function getConfiguration(): ConfigurationInterface
    {
        return $this->configuration;
    }

    public function getCurrentStage(): ?string
    {
        return $this->currentStage;
    }

    /**
     * Set the config array, as read from .php-censor.yml.
     */
    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    public function setPhpExecutable(string $phpExecutable): void
    {
        $this->phpExecutable = $phpExecutable;
    }

    /**
     * Access a variable from the .php-censor.yml file.
     */
    public function getConfig(?string $key = null)
    {
        $value = null;
        if (null === $key) {
            $value = $this->config;
        } elseif (isset($this->config[$key])) {
            $value = $this->config[$key];
        }

        return $value;
    }

    public function setLease(?BuildLease $lease): void
    {
        $this->lease = $lease;

        if (null !== $lease) {
            $this->commandExecutor->setTickCallback(fn () => $this->tick());
            $this->commandExecutor->setProcessGroupIdCallback(static fn (?int $pgid) => $lease->setProcessGroupId($pgid));
            $this->commandExecutor->setProcessContext($lease->getBuildId(), $lease->getWorkerId());
        } else {
            $this->commandExecutor->setTickCallback(null);
            $this->commandExecutor->setProcessGroupIdCallback(null);
            $this->commandExecutor->setProcessContext(null, null);
        }
    }

    public function getLease(): ?BuildLease
    {
        return $this->lease;
    }

    /**
     * Runs one iteration of the build control loop (lease heartbeat, cancellation and ownership checks).
     *
     * @throws BuildCancelledException
     * @throws BuildLeaseLostException
     */
    public function tick(): void
    {
        if (null === $this->lease) {
            return;
        }

        if ($this->lease->tick()) {
            return;
        }

        if ($this->lease->isCancelRequested()) {
            throw new BuildCancelledException(sprintf('Build #%s was cancelled.', (string) $this->build->getId()));
        }

        throw new BuildLeaseLostException(sprintf('Build #%s lease was lost.', (string) $this->build->getId()));
    }

    protected function saveBuild(): bool
    {
        if (null !== $this->lease) {
            return $this->lease->saveOwned($this->build);
        }

        $this->store->save($this->build);

        return true;
    }

    public function execute(): void
    {
        if (null === $this->lease) {
            $this->build->setStatusRunning();
            $this->build->setStartDate(new DateTime());
            $this->store->save($this->build);
            $this->build->sendStatusPostback();
        }

        try {
            $this->tick();
            $this->doExecute();
        } catch (BuildCancelledException|BuildLeaseLostException $ex) {
            $this->buildLogger->logWarning($ex->getMessage());
        }
    }

    protected function doExecute(): void
    {
        $success = true;

        $previousBuild = $this->build->getProject()->getPreviousBuild($this->build->getBranch());
        $previousBuildStatus = Build::STATUS_PENDING;

        if ($previousBuild) {
            $previousBuildStatus = $previousBuild->getStatus();
        }

        try {
            // Set up the build:
            $this->tick();
            $this->setupBuild();

            // Run the core plugin stages:
            foreach ([Build::STAGE_SETUP, Build::STAGE_TEST, Build::STAGE_DEPLOY] as $stage) {
                $this->tick();
                $this->currentStage = $stage;
                $success &= $this->pluginExecutor->executePlugins($this->config, $stage);
                if (!$success) {
                    break;
                }
            }

            // Set the status so this can be used by complete, success and failure
            // stages.
            if ($success) {
                $this->build->setStatusSuccess();
            } else {
                $this->build->setStatusFailed();
            }
        } catch (BuildCancelledException|BuildLeaseLostException $ex) {
            throw $ex;
        } catch (Throwable $ex) {
            $success = false;
            $this->build->setStatusFailed();
            $this->buildLogger->logFailure('Exception: ' . $ex->getMessage(), $ex);
        }

        try {
            $this->tick();
            if ($success) {
                $this->currentStage = Build::STAGE_SUCCESS;
                $this->pluginExecutor->executePlugins($this->config, Build::STAGE_SUCCESS);

                if (Build::STATUS_FAILED === $previousBuildStatus) {
                    $this->currentStage = Build::STAGE_FIXED;
                    $this->pluginExecutor->executePlugins($this->config, Build::STAGE_FIXED);
                }
            } else {
                $this->currentStage = Build::STAGE_FAILURE;
                $this->pluginExecutor->executePlugins($this->config, Build::STAGE_FAILURE);

                if (Build::STATUS_SUCCESS === $previousBuildStatus || Build::STATUS_PENDING === $previousBuildStatus) {
                    $this->currentStage = Build::STAGE_BROKEN;
                    $this->pluginExecutor->executePlugins($this->config, Build::STAGE_BROKEN);
                }
            }
        } catch (BuildCancelledException|BuildLeaseLostException $ex) {
            throw $ex;
        } catch (Throwable $ex) {
            $this->buildLogger->logFailure('Exception: ' . $ex->getMessage(), $ex);
        }

        $this->tick();
        $this->buildLogger->log('');
        if (Build::STATUS_FAILED === $this->build->getStatus()) {
            $this->buildLogger->logFailure('BUILD FAILED!');
        } else {
            $this->buildLogger->logSuccess('BUILD SUCCESS!');
        }

        // Flush errors to make them available to plugins in complete stage
        $this->buildErrorWriter->flush();

        try {
            $this->tick();
            // Complete stage plugins are always run
            $this->currentStage = Build::STAGE_COMPLETE;
            $this->pluginExecutor->executePlugins($this->config, Build::STAGE_COMPLETE);
        } catch (BuildCancelledException|BuildLeaseLostException $ex) {
            throw $ex;
        } catch (Throwable $ex) {
            $this->buildLogger->logFailure('Exception: ' . $ex->getMessage());
        }

        $this->tick();
        // Update the build in the database, ping any external services, etc.
        $this->build->sendStatusPostback();
        $this->build->setFinishDate(new DateTime());

        $removeBuilds = (bool) $this->configuration->get('php-censor.build.remove_builds', true);
        if ($removeBuilds) {
            // Clean up:
            $this->buildLogger->log('');
            $this->buildLogger->logSuccess('REMOVING BUILD.');
            $this->build->removeBuildDirectory();
        }

        $this->buildErrorWriter->flush();

        $this->setErrorTrend();
        $this->setTestCoverageTrend();

        $this->buildLogger->flush();

        if (!$this->saveBuild()) {
            throw new BuildLeaseLostException(sprintf('Build #%s lease was lost before the results were saved.', (string) $this->build->getId()));
        }
    }

    protected function setErrorTrend(): void
    {
        $this->build->setErrorsTotal($this->store->getErrorsCount($this->build->getId()));

        $trend = $this->store->getBuildErrorsTrend(
            $this->build->getId(),
            $this->build->getProjectId(),
            $this->build->getBranch()
        );

        if (isset($trend[0])) {
            $this->build->setErrorsTotalPrevious((int) $trend[0]['count']);
        }
    }

    protected function setTestCoverageTrend(): void
    {
        $this->build->setTestCoverage($this->store->getTestCoverage($this->build->getId()));

        $trend = $this->store->getBuildTestCoverageTrend(
            $this->build->getId(),
            $this->build->getProjectId(),
            $this->build->getBranch()
        );

        if (!empty($trend[0]) && !empty($trend[0]['coverage'])) {
            $coverage = json_decode((string) $trend[0]['coverage'], true);
            if (isset($coverage['lines'])) {
                $this->build->setTestCoveragePrevious($coverage['lines']);
            }
        }
    }

    /**
     * Used by this class, and plugins, to execute shell commands.
     */
    public function executeCommand(...$params): bool
    {
        if (!empty($params[0])) {
            $params[0] = str_replace(self::PHP_CLI_TAG, $this->phpExecutable, (string) $params[0]);
        }

        return $this->commandExecutor->executeCommand($params);
    }

    /**
     * Returns the output from the last command run.
     */
    public function getLastOutput(): string
    {
        return $this->commandExecutor->getLastOutput();
    }

    /**
     * Specify whether exec output should be logged.
     */
    public function logExecOutput(bool $enableLog = true): void
    {
        $this->commandExecutor->logExecOutput = $enableLog;
    }

    /**
     * Find a binary required by a plugin.
     *
     * @throws Exception when no binary has been found
     */
    public function findBinary(
        array|string $binary,
        string $priorityPath = 'local',
        string $binaryPath = '',
        array $binaryName = [],
    ): string {
        return $this->commandExecutor->findBinary($binary, $priorityPath, $binaryPath, $binaryName);
    }

    /**
     * Replace every occurrence of the interpolation vars in the given string
     * Example: "This is build %BUILD_ID%" => "This is build 182".
     */
    public function interpolate(string $input, bool $useSecrets = false): string
    {
        return $this->interpolator->interpolate($input, $useSecrets);
    }

    /**
     * Set up a working copy of the project for building.
     *
     * @throws Exception
     */
    protected function setupBuild(): bool
    {
        $this->buildPath = (string) $this->build->getBuildPath();

        $this->commandExecutor->setBuildPath($this->buildPath);

        $this->build->handleConfigBeforeClone($this);

        $workingCopySuccess = true;
        // Create a working copy of the project:
        if (!$this->build->createWorkingCopy($this, $this->buildPath)) {
            $workingCopySuccess = false;
        }

        $version = trim(file_get_contents(ROOT_DIR . 'VERSION.md'));
        $version = !empty($version) ? $version : '0.0.0 (UNKNOWN)';

        $this->interpolator->setupInterpolationVars(
            $this->build,
            APP_URL,
            $version
        );

        // Does the project's .php-censor.yml request verbose mode?
        if (!isset($this->config['build_settings']['verbose']) || !$this->config['build_settings']['verbose']) {
            $this->verbose = false;
        }

        // Does the project have any paths it wants plugins to ignore?
        if (!empty($this->config['build_settings']['ignore'])) {
            $this->ignore = $this->config['build_settings']['ignore'];
        }

        if (!empty($this->config['build_settings']['binary_path'])) {
            $this->binaryPath = rtrim(
                $this->interpolate($this->config['build_settings']['binary_path'], true),
                '/\\'
            ) . '/';
        }

        if (!empty($this->config['build_settings']['priority_path'])
            && in_array(
                $this->config['build_settings']['priority_path'],
                Plugin::AVAILABLE_PRIORITY_PATHS,
                true
            )) {
            $this->priorityPath = $this->config['build_settings']['priority_path'];
        }

        $directory = $this->buildPath;

        // Does the project have a global directory for plugins ?
        if (!empty($this->config['build_settings']['directory'])) {
            $directory = $this->config['build_settings']['directory'];
        }

        $this->directory = rtrim(
            $this->interpolate($directory, true),
            '/\\'
        ) . '/';

        if (!$workingCopySuccess || !is_dir($this->buildPath)) {
            throw new RuntimeException('Could not create a working copy.');
        }

        chdir($this->buildPath);

        $this->buildLogger->logSuccess(sprintf('Working copy created: %s', $this->buildPath));

        return true;
    }

    public function log(string $message, string $level = LogLevel::INFO, array $context = []): void
    {
        $this->buildLogger->log($message, $level, $context);
    }

    public function logWarning(string $message): void
    {
        $this->buildLogger->logWarning($message);
    }

    public function logSuccess(string $message): void
    {
        $this->buildLogger->logSuccess($message);
    }

    public function logFailure(string $message, ?Throwable $exception = null): void
    {
        $this->buildLogger->logFailure($message, $exception);
    }

    public function logDebug(string $message): void
    {
        $this->buildLogger->logDebug($message);
    }

    public function getBuildErrorWriter(): BuildErrorWriter
    {
        return $this->buildErrorWriter;
    }
}
