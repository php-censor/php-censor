<?php

declare(strict_types=1);

namespace PHPCensor\Helper;

use Override;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Environment\EnvLoader;
use PHPCensor\Logging\BuildLogger;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_unshift;
use function call_user_func_array;
use function count;
use function exec;
use function explode;
use function file_exists;
use function file_get_contents;
use function getenv;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_convert_encoding;
use function mb_substitute_character;
use function preg_match;
use function preg_replace;
use function shell_exec;
use function sleep;
use function sprintf;
use function str_contains;
use function trim;

/**
 * Handles running system commands with variables.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class CommandExecutor implements CommandExecutorInterface
{
    public const int DEFAULT_TIMEOUT = 86400;

    public const int DEFAULT_IDLE_TIMEOUT = 600;

    /**
     * @var array
     */
    protected $lastOutput = [];

    /**
     * @var string
     */
    protected $lastError;

    /**
     * @var bool
     */
    public $logExecOutput = true;

    /**
     * Current build path.
     *
     * @var string
     */
    protected $buildPath;

    /**
     * Commands with no proper exit mechanism.
     */
    private static array $noExitCommands = [
        'codecept',
    ];

    /**
     * Environment variables that should not be inherited.
     */
    private static array $blacklistEnvVars = [
        'PHP_SELF',
        'SCRIPT_NAME',
        'SCRIPT_FILENAME',
        'PATH_TRANSLATED',
        'DOCUMENT_ROOT',
        'SHELL_VERBOSITY',
    ];

    /**
     * @param string $rootDir
     * @param bool   $verbose
     * @param int    $timeout     Total time limit of a command, in seconds
     * @param int    $idleTimeout Time limit of a command without output, in seconds
     */
    public function __construct(
        protected BuildLogger $logger,
        protected $rootDir,
        protected $verbose = false,
        protected int $timeout = self::DEFAULT_TIMEOUT,
        protected int $idleTimeout = self::DEFAULT_IDLE_TIMEOUT,
    ) {
    }

    /**
     * Executes shell commands.
     *
     * @psalm-suppress TaintedInput
     *
     * @param array $args
     *
     * @return bool Indicates success
     */
    #[Override]
    public function executeCommand($args = [])
    {
        $this->lastOutput = [];

        $this->logger->logDebug('Args: ' . json_encode($args));

        $command = call_user_func_array(sprintf(...), $args);

        $this->logger->log('Shell command: ' . $command);

        $withNoExit = '';
        foreach (self::$noExitCommands as $nec) {
            if (preg_match("/\\b{$nec}\\b/", (string) $command)) {
                $withNoExit = $nec;

                break;
            }
        }

        $cwd = RUNTIME_DIR . 'builds';
        if ($this->buildPath && file_exists($this->buildPath)) {
            $cwd = $this->buildPath;
        }

        $process = Process::fromShellCommandline($command, $cwd);
        $process->setTimeout($this->timeout);

        $env = $this->getDefaultEnv();

        if (!empty($withNoExit)) {
            $process->start(null, $env);

            $this->logger->logDebug("Assuming command '{$withNoExit}' does not exit properly");
            do {
                sleep(15);
                $response = [];
                exec("ps auxww | grep '{$withNoExit}' | grep -v grep", $response);
                $response = array_filter(
                    $response,
                    fn ($a) => str_contains($a, $this->buildPath)
                );
            } while (!empty($response));
            $process->stop();
            $status = 0;
        } else {
            $process->setIdleTimeout($this->idleTimeout);
            $process->start(null, $env);
            $status = $process->wait();
        }

        $lastOutput = $this->replaceIllegalCharacters($process->getOutput());
        $lastError = $this->replaceIllegalCharacters($process->getErrorOutput());

        $this->lastOutput = array_filter(explode(\PHP_EOL, $lastOutput));
        $this->lastError = $lastError;

        $shouldOutput = ($this->logExecOutput && ($this->verbose || 0 !== $status));

        if ($shouldOutput && !empty($this->lastOutput)) {
            $this->logger->log($this->lastOutput);
        }

        if (!empty($this->lastError)) {
            $this->logger->logFailure($this->lastError);
        }

        $isSuccess = false;
        if (0 === $status) {
            $isSuccess = true;
        }

        $this->logger->logDebug('Execution status: ' . $status);

        return $isSuccess;
    }

    /**
     * @param string $utf8String
     *
     * @return string
     */
    public function replaceIllegalCharacters($utf8String)
    {
        mb_substitute_character(0xFFFD); // is '�'
        $legalUtf8String = mb_convert_encoding($utf8String, 'utf8', 'utf8');
        $regexp = '/[\x00-\x08\x10\x0B\x0C\x0E-\x19\x7F]' .
            '|[^\x{0}-\x{ffff}]/u'; // more than 3 byte UTF-8 sequences (unsupported in mysql)

        return preg_replace($regexp, '�', $legalUtf8String);
    }

    /**
     * Returns the output from the last command run.
     *
     * @return string
     */
    #[Override]
    public function getLastOutput()
    {
        return implode(\PHP_EOL, $this->lastOutput);
    }

    /**
     * Returns the stderr output from the last command run.
     *
     * @return string
     */
    public function getLastError()
    {
        return $this->lastError;
    }

    /**
     * @param string $binaryPath
     * @param string $binary
     */
    protected function findBinaryByPath($binaryPath, $binary): false|string
    {
        if (is_dir($binaryPath) && is_file($binaryPath . '/' . $binary)) {
            $this->logger->logDebug(sprintf('Found in %s (binary_path): %s', $binaryPath, $binary));

            return $binaryPath . '/' . $binary;
        }

        return false;
    }

    /**
     * @param string $composerBin
     * @param string $binary
     */
    protected function findBinaryLocal($composerBin, $binary): false|string
    {
        if (is_dir($composerBin) && is_file($composerBin . '/' . $binary)) {
            $this->logger->logDebug(sprintf('Found in %s (local): %s', $composerBin, $binary));

            return $composerBin . '/' . $binary;
        }

        return false;
    }

    /**
     * @param string $binary
     */
    protected function findBinaryGlobal($binary): false|string
    {
        if (is_file($this->rootDir . 'vendor/bin/' . $binary)) {
            $this->logger->logDebug(sprintf('Found in %s (global): %s', 'vendor/bin', $binary));

            return $this->rootDir . 'vendor/bin/' . $binary;
        }

        return false;
    }

    /**
     * Uses 'which' to find a system binary by name.
     *
     * @param string $binary
     */
    protected function findBinarySystem($binary): false|string
    {
        $tempBinary = trim((string) shell_exec('which ' . $binary));
        if ($tempBinary && is_file($tempBinary)) {
            $this->logger->logDebug(sprintf('Found in %s (system): %s', '', $binary));

            return $tempBinary;
        }

        return false;
    }

    #[Override]
    public function findBinary($binary, $priorityPath = 'local', $binaryPath = '', $binaryName = [])
    {
        $composerBin = $this->getComposerBinDir($this->buildPath);

        if (is_string($binary)) {
            $binary = [$binary];
        }

        if ($binaryName) {
            array_unshift($binary, ...$binaryName);
        }

        foreach ($binary as $bin) {
            $this->logger->logDebug(sprintf('Looking for binary: %s, priority = %s', $bin, $priorityPath));

            if ('binary_path' === $priorityPath) {
                if ($existedBinary = $this->findBinaryByPath($binaryPath, $bin)) {
                    return $existedBinary;
                }

                if (null !== $composerBin && $existedBinary = $this->findBinaryLocal($composerBin, $bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinaryGlobal($bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinarySystem($bin)) {
                    return $existedBinary;
                }
            } elseif ('system' === $priorityPath) {
                if ($existedBinary = $this->findBinarySystem($bin)) {
                    return $existedBinary;
                }

                if (null !== $composerBin && $existedBinary = $this->findBinaryLocal($composerBin, $bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinaryGlobal($bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinaryByPath($binaryPath, $bin)) {
                    return $existedBinary;
                }
            } elseif ('global' === $priorityPath) {
                if ($existedBinary = $this->findBinaryGlobal($bin)) {
                    return $existedBinary;
                }

                if (null !== $composerBin && $existedBinary = $this->findBinaryLocal($composerBin, $bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinarySystem($bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinaryByPath($binaryPath, $bin)) {
                    return $existedBinary;
                }
            } else {
                if (null !== $composerBin && $existedBinary = $this->findBinaryLocal($composerBin, $bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinaryGlobal($bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinarySystem($bin)) {
                    return $existedBinary;
                }

                if ($existedBinary = $this->findBinaryByPath($binaryPath, $bin)) {
                    return $existedBinary;
                }
            }
        }

        throw new RuntimeException(sprintf('Could not find %s', implode('/', $binary)));
    }

    /**
     * Try to load the composer.json file in the building project
     * If the bin-dir is configured, return the full path to it.
     *
     * @param string $path Current build path
     *
     * @return string|null
     */
    public function getComposerBinDir($path)
    {
        if (null !== $path && is_dir($path)) {
            $composer = $path . '/composer.json';
            if (is_file($composer)) {
                $json = json_decode(file_get_contents($composer));

                if (isset($json->config->{'bin-dir'})) {
                    return $path . '/' . $json->config->{'bin-dir'};
                }
                if (is_dir($path . '/vendor/bin')) {
                    return $path . '/vendor/bin';
                }
            }
        }

        return null;
    }

    /**
     * Set the buildPath property.
     *
     * @param string $path
     */
    #[Override]
    public function setBuildPath($path): void
    {
        $this->buildPath = $path;
    }

    private function getDefaultEnv()
    {
        $env = [];

        foreach ($_SERVER as $k => $v) {
            if (in_array($k, self::$blacklistEnvVars, true)) {
                continue;
            }
            if (is_string($v) && false !== $v = getenv($k)) {
                $env[$k] = $v;
            }
        }

        foreach ($_ENV as $k => $v) {
            if (in_array($k, self::$blacklistEnvVars, true)) {
                continue;
            }
            if (is_string($v)) {
                $env[$k] = $v;
            }
        }

        if (\PHP_MAJOR_VERSION >= 7 && \PHP_MINOR_VERSION >= 1) {
            foreach (getenv() as $k => $v) {
                if (in_array($k, self::$blacklistEnvVars, true)) {
                    continue;
                }
                $env[$k] = $v;
            }
        } else {
            $output = [];
            exec('env', $output);
            foreach ($output as $o) {
                $keyval = explode('=', $o, 2);
                if (count($keyval) < 2 || empty($keyval[1])) {
                    continue;
                }
                if (in_array($keyval[0], self::$blacklistEnvVars, true)) {
                    continue;
                }
                $env[$keyval[0]] = $keyval[1];
            }
        }

        // Process adds $_ENV to the given variables: only "false" keeps one of them out
        foreach (EnvLoader::getLoadedVariables() as $name) {
            $env[$name] = false;
        }

        return $env;
    }
}
