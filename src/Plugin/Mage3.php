<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Exception;
use Override;
use PHPCensor\Builder;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use Throwable;

use function array_filter;
use function array_map;
use function end;
use function explode;
use function file_get_contents;
use function implode;
use function is_dir;
use function preg_match;
use function scandir;
use function sort;
use function str_starts_with;
use function trim;

/**
 * Integrates PHPCensor with Mage v3: https://github.com/andres-montanez/Magallanes.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Mage3 extends Plugin
{
    protected $mageEnv;
    protected $mageLogDir;

    #[Override]
    public static function pluginName()
    {
        return 'mage3';
    }

    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary(['mage', 'mage.phar']);

        if (isset($options['env'])) {
            $this->mageEnv = $builder->interpolate($options['env'], true);
        }

        if (isset($options['log_dir'])) {
            $this->mageLogDir = $builder->interpolate($options['log_dir'], true);
        }
    }

    #[Override]
    public function execute()
    {
        if (empty($this->mageEnv)) {
            $this->builder->logFailure('You must specify environment.');

            return false;
        }

        $result = $this->builder->executeCommand(Builder::PHP_CLI_TAG . ' ' . $this->executable . ' -n deploy ' . $this->mageEnv);

        try {
            $this->builder->log('########## MAGE LOG BEGIN ##########');
            $this->builder->log(implode("\n", $this->getMageLog()));
            $this->builder->log('########## MAGE LOG END ##########');
        } catch (Throwable $e) {
            $this->builder->logFailure($e->getMessage());
        }

        return $result;
    }

    /**
     * Get mage log lines.
     *
     * @return array
     *
     * @throws Exception
     *
     * @psalm-suppress TaintedInput
     */
    protected function getMageLog()
    {
        $logsDir = $this->build->getBuildPath();
        if (!empty($this->mageLogDir)) {
            $logsDir = str_starts_with($this->mageLogDir, '/')
                ? $this->mageLogDir
                : $logsDir . '/' . $this->mageLogDir;
        }

        if (!is_dir($logsDir)) {
            throw new RuntimeException('Log directory not found');
        }

        $list = scandir($logsDir);
        if (false === $list) {
            throw new RuntimeException('Log dir read fail');
        }

        $list = array_filter($list, static fn ($name) => preg_match('/^\d+_\d+\.log$/', $name));
        if (empty($list)) {
            throw new RuntimeException('Log dir filter fail');
        }

        $res = sort($list);
        if (false === $res) {
            throw new RuntimeException('Logs sort fail');
        }

        $lastLogFile = end($list);
        if (false === $lastLogFile) {
            throw new RuntimeException('Get last Log name fail');
        }

        $logContent = file_get_contents($logsDir . '/' . $lastLogFile);
        if (false === $logContent) {
            throw new RuntimeException('Get last Log content fail');
        }

        $lines = explode("\n", $logContent);
        $lines = array_map(trim(...), $lines);

        return array_filter($lines);
    }
}
