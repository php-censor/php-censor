<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use PHPCensor\ZeroConfigPluginInterface;

use function count;
use function implode;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_replace;

/**
 * Php Parallel Lint Plugin - Provides access to PHP lint functionality.
 *
 * @author Vaclav Makes <vaclav@makes.cz>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class PhpParallelLint extends Plugin implements ZeroConfigPluginInterface
{
    /**
     * @var string - comma separated list of file extensions
     */
    protected $extensions = 'php';

    /**
     * @var bool - enable short tags
     */
    protected $shortTag = false;

    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'php_parallel_lint';
    }

    /**
     * $options['directory']  Output Directory. Default: %BUILDPATH%
     * $options['filename']   Phar Filename. Default: build.phar
     * $options['extensions'] Filename extensions. Default: php
     * $options['shorttags']  Enable short tags. Default: false
     * $options['stub']       Stub Content. No Default Value.
     */
    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary(['parallel-lint', 'parallel-lint.phar']);

        if (isset($options['shorttags'])) {
            $this->shortTag = $options['shorttags'];
        }

        if (isset($options['extensions'])) {
            // Only use if this is a comma delimited list
            $pattern = '/^([a-z]+)(,\ *[a-z]*)*$/';

            if (preg_match($pattern, (string) $options['extensions'])) {
                $this->extensions = str_replace(' ', '', (string) $options['extensions']);
            }
        }
    }

    #[Override]
    public static function canExecuteOnStage($stage, Build $build)
    {
        if (Build::STAGE_TEST === $stage) {
            return true;
        }

        return false;
    }

    /**
     * Executes parallel lint.
     */
    #[Override]
    public function execute()
    {
        [$ignore] = $this->getFlags();

        $phplint = $this->executable;

        $cmd = Builder::PHP_CLI_TAG . ' ' . $phplint . ' -e %s%s %s "%s"';
        $success = $this->builder->executeCommand(
            $cmd,
            $this->extensions,
            $this->shortTag ? ' -s' : '',
            $ignore,
            $this->directory
        );

        $output = $this->builder->getLastOutput();

        $matches = [];
        if (preg_match_all('/Parse error\:/', $output, $matches)) {
            $this->build->storeMeta(self::pluginName() . '-errors', count($matches[0]));
        }

        return $success;
    }

    /**
     * Produce an argument string for PHP Parallel Lint.
     *
     * @return array
     */
    protected function getFlags()
    {
        $ignoreFlags = [];
        foreach ($this->ignore as $ignoreDir) {
            $ignoreFlags[] = sprintf(' --exclude "%s"', $this->builder->buildPath . $ignoreDir);
        }

        $ignore = implode(' ', $ignoreFlags);

        return [$ignore];
    }
}
