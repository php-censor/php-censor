<?php

declare(strict_types=1);

namespace PHPCensor\Plugin\Util;

use Exception;
use Override;
use PHPCensor\Common\Exception\RuntimeException;

use function end;
use function file_get_contents;
use function json_decode;
use function reset;
use function str_replace;
use function str_starts_with;

/**
 * Class PhpUnitResult parses the results for the PhpUnitV2 plugin.
 *
 * @author Pablo Tejada <pablo@ptejada.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class PhpUnitResultJson extends PhpUnitResult
{
    final public const string EVENT_TEST = 'test';
    final public const string EVENT_TEST_START = 'testStart';
    final public const string EVENT_SUITE_START = 'suiteStart';

    protected $options;
    protected $arguments = [];

    /**
     * Parse the results.
     *
     * @return $this
     *
     * @throws Exception If fails to parse the output
     */
    #[Override]
    public function parse()
    {
        $rawResults = file_get_contents($this->outputFile);

        $events = [];
        if ($rawResults && '{' === $rawResults[0]) {
            $fixedJson = '[' . str_replace('}{', '},{', $rawResults) . ']';
            $events = json_decode($fixedJson, true);
        } elseif ($rawResults) {
            $events = json_decode($rawResults, true);
        }

        // Reset the parsing variables
        $this->results = [];
        $this->errors = [];
        $this->failures = 0;

        if ($events) {
            $started = null;
            foreach ($events as $event) {
                if (isset($event['event']) && self::EVENT_TEST === $event['event']) {
                    $this->parseTestcase($event);
                    $started = null;
                } elseif (isset($event['event']) && self::EVENT_TEST_START === $event['event']) {
                    $started = $event;
                }
            }
            if ($started) {
                $event = $started;
                $event['status'] = 'error';
                $event['message'] = 'Test is not finished';
                $event['output'] = '';
                $this->parseTestcase($event);
            }
        }

        return $this;
    }

    /**
     * Build the severity of the event.
     *
     * @return string The severity flags
     *
     * @throws Exception
     */
    #[Override]
    protected function getSeverity($testCase)
    {
        $status = $testCase['status'];
        switch ($status) {
            case 'fail':
                $severity = self::SEVERITY_FAIL;

                break;
            case 'error':
                if (str_starts_with((string) $testCase['message'], 'Skipped') || str_starts_with((string) $testCase['message'], 'Incomplete')) {
                    $severity = self::SEVERITY_SKIPPED;
                } else {
                    $severity = self::SEVERITY_ERROR;
                }

                break;
            case 'pass':
            case 'warning':
                $severity = self::SEVERITY_PASS;

                break;
            default:
                throw new RuntimeException("Unexpected PHPUnit test status: {$status}");
        }

        return $severity;
    }

    /**
     * Build the message string for an event.
     *
     * @param array $testCase
     *
     * @return string
     */
    #[Override]
    protected function buildMessage($testCase)
    {
        $message = $testCase['test'];

        if ($testCase['message']) {
            $message .= \PHP_EOL . $testCase['message'];
        }

        return $message;
    }

    /**
     * Build a string base trace of the failure.
     *
     * @param array $testCase
     *
     * @return string[]
     */
    #[Override]
    protected function buildTrace($testCase)
    {
        $formattedTrace = [];

        if (!empty($testCase['trace'])) {
            foreach ($testCase['trace'] as $step) {
                $line = str_replace($this->buildPath, '', (string) $step['file']) . ':' . $step['line'];
                $formattedTrace[] = $line;
            }
        }

        return $formattedTrace;
    }

    /**
     * Saves additional info for a failing test.
     *
     * @param array $testCase
     *
     * @return array
     */
    #[Override]
    protected function getFileAndLine($testCase)
    {
        if (empty($testCase['trace'])) {
            return [
                'file' => '',
                'line' => '',
            ];
        }
        $firstTrace = end($testCase['trace']);
        reset($testCase['trace']);

        return [
            'file' => str_replace($this->buildPath, '', (string) $firstTrace['file']),
            'line' => $firstTrace['line'],
        ];
    }
}
