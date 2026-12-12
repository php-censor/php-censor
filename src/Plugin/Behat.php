<?php

namespace PHPCensor\Plugin;

use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Model\BuildError;
use PHPCensor\Plugin;

/**
 * Behat BDD Plugin
 *
 * @package    PHP Censor
 * @subpackage Application
 *
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Behat extends Plugin
{
    /**
     * @var string
     */
    protected $features = '';

    /**
     * @return string
     */
    #[\Override]
    public static function pluginName()
    {
        return 'behat';
    }

    /**
     * {@inheritDoc}
     */
    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary(['behat', 'behat.phar']);

        if (!empty($options['features'])) {
            $this->features = $options['features'];
        }
    }

    /**
     * Runs Behat tests.
     */
    #[\Override]
    public function execute()
    {
        if (!$this->executable) {
            $this->builder->logFailure(\sprintf('Could not find %s', 'behat'));

            return false;
        }

        $success = $this->builder->executeCommand(Builder::PHP_CLI_TAG . ' ' . $this->executable . ' %s', $this->features);

        [$errorCount, $data] = $this->parseBehatOutput();

        $this->build->storeMeta((self::pluginName() . '-warnings'), $errorCount);
        $this->build->storeMeta((self::pluginName() . '-data'), $data);

        return $success;
    }

    /**
     * Parse the behat output and return details on failures
     *
     * @return array
     */
    public function parseBehatOutput()
    {
        $output = $this->builder->getLastOutput();

        $parts = \explode('---', $output);

        if (\count($parts) <= 1) {
            return [0, []];
        }

        $lines = \explode(PHP_EOL, $parts[1]);

        $storeFailures = false;
        $data          = [];

        foreach ($lines as $line) {
            $line = \trim($line);
            if ('Failed scenarios:' === $line) {
                $storeFailures = true;

                continue;
            }

            if (!\str_contains($line, ':')) {
                $storeFailures = false;
            }

            if ($storeFailures) {
                $lineParts = \explode(':', $line);
                $data[]    = [
                    'file' => $lineParts[0],
                    'line' => $lineParts[1],
                ];

                $this->build->reportError(
                    $this->builder,
                    self::pluginName(),
                    'Behat scenario failed.',
                    BuildError::SEVERITY_HIGH,
                    $lineParts[0],
                    (int)$lineParts[1]
                );
            }
        }

        $errorCount = \count($data);

        return [$errorCount, $data];
    }
}
