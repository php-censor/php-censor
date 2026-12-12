<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Exception;
use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Model\BuildError;
use PHPCensor\Plugin;

use function array_key_exists;
use function array_pop;
use function array_shift;
use function chr;
use function count;
use function explode;
use function is_int;
use function ltrim;
use function preg_replace;
use function strrchr;
use function strstr;
use function substr;
use function trim;

/**
 * Phlint is a tool with an aim to help maintain quality of php code by analyzing code and pointing out potential code
 * issues. It focuses on how the code works rather than how the code looks. Phlint is designed from the start to do
 * deep semantic analysis rather than doing only shallow or stylistic analysis.
 * https://gitlab.com/phlint/phlint.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Phlint extends Plugin
{
    /** @var int */
    protected $allowedErrors = 0;

    /**
     * @throws Exception
     */
    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary(['phlint', 'phlint.phar']);

        if (array_key_exists('allowed_errors', $options) && is_int($options['allowed_errors'])) {
            $this->allowedErrors = $options['allowed_errors'];
        }
    }

    /**
     * @return bool
     */
    #[Override]
    public function execute()
    {
        $this->builder->executeCommand(
            'cd "%s" && %s analyze --no-interaction --no-ansi',
            $this->builder->buildPath,
            Builder::PHP_CLI_TAG . ' ' . $this->executable
        );

        // Define that the plugin succeed
        $success = true;

        $errors = $this->processReport($this->builder->getLastOutput());

        if (0 < count($errors)) {
            if (-1 !== $this->allowedErrors && count($errors) > $this->allowedErrors) {
                $success = false;
            }

            foreach ($errors as $error) {
                $this->build->reportError(
                    $this->builder,
                    self::pluginName(),
                    $error['message'],
                    BuildError::SEVERITY_HIGH,
                    $error['file'],
                    (int) $error['line_from']
                );
            }
        }

        return $success;
    }

    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'phlint';
    }

    /**
     * @param string $output
     *
     * @return array
     */
    protected function processReport($output)
    {
        $data = explode(chr(226), preg_replace('#\x1b[[][^A-Za-z\n]*[A-Za-z]#', '', trim($output)));
        array_pop($data);
        array_shift($data);

        $errors = [];

        foreach ($data as $error) {
            $error = explode(\PHP_EOL, $error);
            $header = substr(trim(array_shift($error)), 3);
            $file = strstr(substr(strstr($header, 'in '), 3), ':', true);
            $line = substr(strrchr($header, ':'), 1);
            $message = ltrim($error[0]) . \PHP_EOL . ltrim($error[1]);

            $errors[] = [
                'message' => $message,
                'file' => $file,
                'line_from' => $line,
            ];
        }

        return $errors;
    }
}
