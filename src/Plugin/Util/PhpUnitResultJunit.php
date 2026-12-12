<?php

declare(strict_types=1);

namespace PHPCensor\Plugin\Util;

use Exception;
use Override;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Helper\Xml;
use SimpleXMLElement;

use function explode;
use function file_exists;
use function filesize;
use function is_int;
use function str_replace;
use function strrpos;
use function substr;

/**
 * Class PhpUnitResultJunit parses the results for the PhpUnitV2 plugin.
 *
 * @author Simon Heimberg <simon.heimberg@heimberg-ea.ch>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class PhpUnitResultJunit extends PhpUnitResult
{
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
        // Reset the parsing variables
        $this->results = [];
        $this->errors = [];
        $this->failures = 0;

        $suites = $this->loadResultFile();

        if ($suites) {
            foreach ($suites->xpath('//testcase') as $testCase) {
                $this->parseTestcase($testCase);
            }
        }

        return $this;
    }

    #[Override]
    protected function getSeverity($testCase)
    {
        $severity = self::SEVERITY_PASS;
        foreach ($testCase as $child) {
            switch ($child->getName()) {
                case 'failure':
                    $severity = self::SEVERITY_FAIL;

                    break 2;
                case 'error':
                    if ('PHPUnit\Framework\RiskyTestError' === (string) $child['type']) { // == because conversion to string is desired
                        $severity = self::SEVERITY_RISKY;
                    } else {
                        $severity = self::SEVERITY_ERROR;
                    }

                    break 2;
                case 'skipped':
                    // skipped and ignored, can not distinguish
                    $severity = self::SEVERITY_SKIPPED;

                    break 2;
                case 'warning':
                    $severity = self::SEVERITY_WARN;

                    break 2;
                case 'system-out':
                case 'system-err':
                    // not results
                    continue 2;
                default:
                    $severity = 'UNKNOWN RESULT TYPE: ' . $child->getName();

                    break 2;
            }
        }

        return $severity;
    }

    #[Override]
    protected function buildMessage($testCase)
    {
        $tracePos = -1;
        $msg = $this->getMessageTrace($testCase);
        if ('' !== $msg) {
            // strip trace
            $trPos = strrpos((string) $msg, "\n\n");
            if (false !== $trPos) {
                $tracePos = $trPos;
                $msg = substr((string) $msg, 0, $trPos);
            }
        }
        if ('' === $msg) {
            $msg = $testCase['class'] . '::' . $testCase['name'];
        }
        $testCase['_tracePos'] = $tracePos; // will be converted to string

        return $msg;
    }

    #[Override]
    protected function getOutput($testCase)
    {
        return (string) $testCase->{'system-out'};
    }

    #[Override]
    protected function buildTrace($testCase)
    {
        if (!is_int($testCase['_tracePos'])) {
            $this->buildMessage($testCase);
        }

        if ($testCase['_tracePos'] >= 0) {
            $stackStr = substr((string) $this->getMessageTrace($testCase), (int) $testCase['_tracePos'] + 2, -1);
            $trace = explode("\n", str_replace($this->buildPath, '.', $stackStr));
        } else {
            $trace = [];
        }

        return $trace;
    }

    private function getMessageTrace($testCase)
    {
        $msg = '';
        foreach ($testCase as $child) {
            switch ($child->getName()) {
                case 'system-out':
                case 'system-err':
                    // not results
                    continue 2;
                default:
                    $msg = (string) $child['message']; // according to xsd
                    if ('' === $msg) {
                        $msg = (string) $child;
                    }

                    break 2;
            }
        }

        return $msg;
    }

    /**
     * @return SimpleXMLElement
     */
    private function loadResultFile()
    {
        if (!file_exists($this->outputFile) || 0 === filesize($this->outputFile)) {
            $this->internalProblem('empty output file');

            return new SimpleXMLElement('<empty/>'); // new empty element
        }

        return Xml::loadFromFile($this->outputFile);
    }

    /**
     * @param string $description
     */
    private function internalProblem($description): never
    {
        throw new RuntimeException($description);
    }

    #[Override]
    protected function getFileAndLine($testCase)
    {
        $attributes = $testCase->attributes();

        return [
            'file' => str_replace($this->buildPath, '', (string) $attributes['file']),
            'line' => (int) $attributes['line'],
        ];
    }
}
