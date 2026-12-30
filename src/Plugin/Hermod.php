<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;

use function array_key_exists;
use function escapeshellarg;
use function is_scalar;
use function sprintf;
use function trim;

/**
 * Integrates PHPCensor with Hermod, the maintained fork of Magallanes: https://github.com/gnomii/hermod.
 */
final class Hermod extends Plugin
{
    private readonly string $environment;

    #[Override]
    public static function pluginName(): string
    {
        return 'hermod';
    }

    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary(['hermod', 'hermod.phar']);
        $this->environment = $this->getValue('env');
    }

    #[Override]
    public function execute(): bool
    {
        if ('' === $this->environment) {
            $this->builder->logFailure('You must specify environment.');

            return false;
        }

        if ($this->hasOption('branch') && $this->hasOption('tag')) {
            $this->builder->logFailure('Options "branch" and "tag" cannot be used together.');

            return false;
        }

        $arguments = '';
        foreach (['branch', 'tag'] as $option) {
            if (!$this->hasOption($option)) {
                continue;
            }

            $value = $this->getValue($option);
            if ('' === $value) {
                // Without the option, Hermod would deploy another version than the one asked for
                $this->builder->logFailure(sprintf('Option "%s" is empty.', $option));

                return false;
            }

            $arguments .= sprintf(' --%s=%s', $option, escapeshellarg($value));
        }

        if (!empty($this->options['dry_run'])) {
            $arguments .= ' --dry-run';
        }

        if (!empty($this->options['check']) && !$this->runHermod('-n check')) {
            return false;
        }

        return $this->runHermod('-n -v deploy', $arguments);
    }

    private function runHermod(string $command, string $arguments = ''): bool
    {
        // The values may contain "%": they must stay out of the format
        return $this->builder->executeCommand(
            Builder::PHP_CLI_TAG . ' %s %s%s -- %s',
            $this->executable,
            $command,
            $arguments,
            escapeshellarg($this->environment)
        );
    }

    private function hasOption(string $name): bool
    {
        return array_key_exists($name, $this->options);
    }

    private function getValue(string $name): string
    {
        $value = $this->options[$name] ?? '';

        return is_scalar($value) ? trim($this->builder->interpolate((string) $value, true)) : '';
    }
}
