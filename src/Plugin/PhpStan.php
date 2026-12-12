<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Exception;
use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Model\BuildError;
use PHPCensor\Plugin;

use function explode;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function strlen;
use function strstr;
use function trim;
use function vsprintf;

/**
 * PHPStan focuses on finding errors in your code without actually running it. It catches whole classes of bugs even
 * before you write tests for the code. It moves PHP closer to compiled languages in the sense that the correctness of
 * each line of the code can be checked before you run the actual line.
 * https://github.com/phpstan/phpstan.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class PhpStan extends Plugin
{
    /** @var string[] */
    protected $directories = [];

    /** @var int */
    protected $allowedErrors = 0;

    /**
     * @throws Exception
     */
    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary(['phpstan', 'phpstan.phar']);

        if (!empty($options['directories']) && is_array($options['directories'])) {
            $this->directories = $options['directories'];
        } elseif (!empty($options['directory']) && is_string($options['directory'])) {
            /* @deprecated Option "directory" as space-separated list is deprecated. Use the option "directories" instead. */
            $this->directories = explode(' ', $options['directory']);

            $this->builder->logWarning(
                '[DEPRECATED] Option "directory" as space-separated list is deprecated. Use the option "directories" instead.'
            );
        }

        if (isset($options['allowed_errors']) && is_int($options['allowed_errors'])) {
            $this->allowedErrors = $options['allowed_errors'];
        }
    }

    /**
     * @return bool
     */
    #[Override]
    public function execute()
    {
        $phpStan = $this->executable;

        if (!$this->build->isDebug()) {
            $this->builder->logExecOutput(false);
        }

        $this->builder->executeCommand(
            'cd "%s" && ' . Builder::PHP_CLI_TAG . ' ' . $phpStan . ' analyze --error-format=json %s',
            $this->builder->buildPath,
            implode(' ', $this->directories)
        );
        $this->builder->logExecOutput(true);

        // Define that the plugin succeed
        $success = true;

        [$total_errors, $files] = $this->processReport($this->builder->getLastOutput());

        if (0 < $total_errors) {
            if (-1 !== $this->allowedErrors && $total_errors > $this->allowedErrors) {
                $success = false;
            }

            foreach ($files as $file => $payload) {
                if (0 < $payload['errors']) {
                    $file = str_replace($this->build->getBuildPath(), '', (string) $file);
                    $len = strlen($file);
                    $out = '';
                    $filename = (str_contains($file, ' (')) ? strstr($file, ' (', true) : $file;

                    foreach ($payload['messages'] as $message) {
                        if (strlen((string) $message['message']) > $len) {
                            $len = strlen((string) $message['message']);
                        }
                        $out .= vsprintf(' %d%s %s' . \PHP_EOL, [
                            $message['line'],
                            str_repeat(' ', 6 - strlen((string) $message['line'])),
                            $message['message'],
                        ]);

                        $this->build->reportError(
                            $this->builder,
                            self::pluginName(),
                            $message['message'],
                            BuildError::SEVERITY_NORMAL,
                            $filename,
                            (int) $message['line']
                        );
                    }
                    $separator = str_repeat('-', 6) . ' ' . str_repeat('-', $len + 2) . \PHP_EOL;

                    $this->builder->logFailure(vsprintf('%s Line   %s' . \PHP_EOL . '%s', [
                        $separator,
                        $file,
                        $separator . $out . $separator,
                    ]));
                }
            }
        }

        if ($success) {
            $this->builder->logSuccess('[OK] No errors');
        } else {
            $this->builder->log(sprintf('[ERROR] Found %d errors', $total_errors));
        }

        return $success;
    }

    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'php_stan';
    }

    /**
     * @param string $stage
     *
     * @return bool
     */
    public static function canExecuteOnStage($stage, Build $build)
    {
        return Build::STAGE_TEST === $stage;
    }

    /**
     * @param string $output
     *
     * @return array
     */
    protected function processReport($output)
    {
        $data = json_decode(trim($output), true);

        $totalErrors = 0;
        $files = [];

        if (!empty($data) && is_array($data) && (0 < $data['totals']['file_errors'])) {
            $totalErrors = $data['totals']['file_errors'];
            $files = $data['files'];
        }

        return [$totalErrors, $files];
    }
}
