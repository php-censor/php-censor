<?php

declare(strict_types=1);

namespace PHPCensor\Plugin\Util;

use Exception;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Exception\BuildCancelledException;
use PHPCensor\Exception\BuildLeaseLostException;
use PHPCensor\Helper\Lang;
use PHPCensor\Logging\BuildLogger;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use PHPCensor\Store\BuildStore;
use PHPCensor\StoreRegistry;
use Throwable;

use function array_key_exists;
use function array_keys;
use function array_push;
use function array_unshift;
use function class_exists;
use function is_array;
use function json_encode;
use function preg_match;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function substr;
use function time;
use function ucfirst;
use function ucwords;

/**
 * Plugin Executor - Runs the configured plugins for a given build stage.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Executor
{
    /**
     * Callback invoked before each plugin (lease heartbeat, cancellation checks).
     *
     * @var (callable(): void)|null
     */
    protected $tickCallback;

    public function __construct(
        protected StoreRegistry $storeRegistry,
        protected Factory $pluginFactory,
        protected BuildLogger $logger,
        protected ?BuildStore $store = null,
    ) {
    }

    /**
     * @param (callable(): void)|null $callback
     */
    public function setTickCallback(?callable $callback): void
    {
        $this->tickCallback = $callback;
    }

    /**
     * Execute a the appropriate set of plugins for a given build stage.
     *
     * @param array  $config Configuration
     * @param string $stage
     *
     * @return bool
     */
    public function executePlugins($config, $stage)
    {
        $success = true;
        $pluginsToExecute = [];

        // If we have global plugins to execute for this stage, add them to the list to be executed:
        if (array_key_exists($stage, $config) && is_array($config[$stage])) {
            $pluginsToExecute[] = $config[$stage];
        }

        $pluginsToExecute = $this->getBranchSpecificPlugins($config, $stage, $pluginsToExecute);

        foreach ($pluginsToExecute as $pluginSet) {
            if (!$this->doExecutePlugins($pluginSet, $stage)) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * @param array  $config
     * @param string $branch
     */
    public function getBranchSpecificConfig($config, $branch): array|bool
    {
        $configSections = array_keys($config);

        foreach ($configSections as $configSection) {
            if (str_starts_with($configSection, 'branch-')) {
                if ($configSection === ('branch-' . $branch)) {
                    return $config[$configSection];
                }

                if (str_starts_with($configSection, 'branch-regex:')) {
                    $pattern = '#' . substr($configSection, 13) . '#u';
                    preg_match($pattern, $branch, $matches);
                    if (!empty($matches[0])) {
                        return $config[$configSection];
                    }
                }
            }
        }

        return [];
    }

    /**
     * Check the config for any plugins specific to the branch we're currently building.
     *
     * @param array  $config
     * @param string $stage
     * @param array  $pluginsToExecute
     *
     * @return array
     */
    protected function getBranchSpecificPlugins($config, $stage, $pluginsToExecute)
    {
        $build = $this->pluginFactory->getBuild();
        $branch = $build->getBranch();
        $branchConfig = $this->getBranchSpecificConfig($config, $branch);
        if (!$branchConfig) {
            return $pluginsToExecute;
        }

        $plugins = !empty($branchConfig[$stage]) ? $branchConfig[$stage] : [];

        $runOption = 'after';
        if (!empty($branchConfig['run-option'])) {
            $runOption = $branchConfig['run-option'];
        }

        switch ($runOption) {
            // Replace standard plugin set for this stage with just the branch-specific ones:
            case 'replace':
                $pluginsToExecute = [];
                $pluginsToExecute[] = $plugins;

                break;

                // Run branch-specific plugins before standard plugins:
            case 'before':
                array_unshift($pluginsToExecute, $plugins);

                break;

                // Run branch-specific plugins after standard plugins:
            case 'after':
            default:
                array_push($pluginsToExecute, $plugins);

                break;
        }

        return $pluginsToExecute;
    }

    /**
     * Execute the list of plugins found for a given testing stage.
     *
     * @return bool
     *
     * @throws Exception
     */
    protected function doExecutePlugins($plugins, $stage)
    {
        $success = true;
        foreach ($plugins as $step => $options) {
            if (null !== $this->tickCallback) {
                ($this->tickCallback)();
            }

            $plugin = $step;
            if (isset($options['plugin'])) {
                $plugin = $options['plugin'];
            }

            $this->logger->log('');
            $this->logger->logSuccess(
                sprintf('RUNNING PLUGIN: %s (Step: %s) (Stage: %s)', Lang::get($plugin), $step, ucfirst((string) $stage))
            );

            $this->setPluginStatus($stage, $step, $plugin, Plugin::STATUS_RUNNING);

            // Try and execute it
            if ($this->executePlugin($plugin, $options)) {
                // Execution was successful
                $this->logger->logSuccess('PLUGIN: SUCCESS');
                $this->setPluginStatus($stage, $step, $plugin, Plugin::STATUS_SUCCESS);
            } else {
                $status = Plugin::STATUS_FAILED;

                if (Build::STAGE_SETUP === $stage) {
                    $this->logger->logFailure('PLUGIN: FAILED');

                    // If we're in the "setup" stage, execution should not continue after
                    // a plugin has failed:

                    throw new RuntimeException('Plugin failed: ' . $plugin . ' (Step: ' . $step . ')');
                }
                if (Build::STAGE_DEPLOY === $stage) {
                    $this->logger->logFailure('PLUGIN: FAILED');
                    $success = false;
                } else {
                    // If we're in the "test" stage and the plugin is not allowed to fail,
                    // then mark the build as failed:
                    if (empty($options['allow_failures']) && Build::STAGE_TEST === $stage) {
                        $this->logger->logFailure('PLUGIN: FAILED');
                        $success = false;
                    } else {
                        $status = Plugin::STATUS_FAILED_ALLOWED;

                        $this->logger->logFailure('PLUGIN: FAILED (ALLOWED)');
                    }
                }

                $this->setPluginStatus($stage, $step, $plugin, $status);
            }
        }

        return $success;
    }

    /**
     * Executes a given plugin, with options and returns the result.
     */
    public function executePlugin($plugin, $options)
    {
        $class = $plugin;
        if (!class_exists($class)) {
            $class = str_replace('_', ' ', (string) $plugin);
            $class = ucwords($class);
            $class = 'PHPCensor\Plugin\\' . str_replace(' ', '', $class);

            if (!class_exists($class)) {
                $this->logger->logFailure(sprintf('Plugin does not exist: %s', $plugin));

                return false;
            }
        }

        try {
            // Build and run it
            $obj = $this->pluginFactory->buildPlugin($class, $options ?? []);
            $obj->setStoreRegistry($this->storeRegistry);

            return $obj->execute();
        } catch (BuildCancelledException|BuildLeaseLostException $ex) {
            throw $ex;
        } catch (Throwable $ex) {
            $this->logger->logFailure('Exception: ' . $ex->getMessage(), $ex);

            return false;
        }
    }

    /**
     * Change the status of a plugin for a given stage.
     *
     * @param string $stage  the builder stage
     * @param string $step   The name of the step
     * @param string $plugin the plugin name
     * @param int    $status the new status
     */
    protected function setPluginStatus($stage, $step, $plugin, $status): void
    {
        $summary = $this->getBuildSummary();

        $summary[$stage][$step] ??= [
            'plugin' => $plugin,
        ];

        $summary[$stage][$step]['status'] = $status;

        if (Plugin::STATUS_RUNNING === $status) {
            $summary[$stage][$step]['started'] = time();
        } elseif ($status >= Plugin::STATUS_SUCCESS) {
            $summary[$stage][$step]['ended'] = time();
        }

        $this->setBuildSummary($summary);
    }

    /**
     * Fetch the summary data of the current build.
     *
     * @return array
     */
    private function getBuildSummary()
    {
        $build = $this->pluginFactory->getBuild();
        $metas = $this->store->getMeta('plugin-summary', $build->getProjectId(), $build->getId());

        return $metas[0]['meta_value'] ?? [];
    }

    /**
     * Sets the summary data of the current build.
     *
     * @param array $summary
     */
    private function setBuildSummary($summary): void
    {
        $build = $this->pluginFactory->getBuild();
        $this->store->setMeta($build->getId(), 'plugin-summary', json_encode($summary));
    }
}
