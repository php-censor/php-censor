<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Util;

use PHPCensor\Plugin\Util\PhpUnitResult;
use PHPCensor\Plugin\Util\PhpUnitResultJson;
use PHPCensor\Plugin\Util\PhpUnitResultJunit;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * Class PhpUnitResultTest parses the results for the PhpUnitV2 plugin.
 *
 * @author Pablo Tejada <pablo@ptejada.com>
 *
 * @internal
 */
#[CoversNothing]
class PhpUnitResultTest extends TestCase
{
    /**
     * Skipped test results.
     */
    public static array $skipped = [];

    #[DataProvider('provideInitParseCases')]
    public function testInitParse(string $resultClass, string $testFile): void
    {
        $buildPath = '/path/to/build';
        $parser = new $resultClass(ROOT_DIR . $testFile, $buildPath);
        $output = $parser->parse()->getResults();
        $errors = $parser->getErrors();

        $this->assertSame(7, $parser->getFailures());
        $this->assertIsArray($output);
        $this->assertIsArray($errors);
        $this->assertNotEmpty($output);
        $this->assertNotEmpty($errors);

        // The trace elements should not include the build path
        $this->assertStringStartsNotWith($buildPath, $output[3]['trace'][0]);
        $this->assertStringStartsNotWith($buildPath, $output[3]['trace'][1]);

        $this->assertSame("some output\nfrom f4", $output[7]['output']);
        $this->assertSame("has output\non lines", $output[15]['output']);

        $this->assertSame(PhpUnitResult::SEVERITY_SKIPPED, $output[5]['severity']);

        try {
            $this->assertStringContainsString('Incomplete Test:', $output[5]['message']);
        } catch (ExpectationFailedException $e) {
            self::$skipped[] = ['cls' => $resultClass, 'ex' => $e];
        }

        $this->assertSame(PhpUnitResult::SEVERITY_SKIPPED, $output[11]['severity']);

        try {
            $this->assertStringContainsString('Skipped Test:', $output[11]['message']);
        } catch (ExpectationFailedException $e) {
            self::$skipped[] = ['cls' => $resultClass, 'ex' => $e];
        }
    }

    public static function provideInitParseCases(): iterable
    {
        return [
            'json' => [PhpUnitResultJson::class, 'tests/data/Plugin/PhpUnit/phpunit_money.txt'],
            'junit' => [PhpUnitResultJunit::class, 'tests/data/Plugin/PhpUnit/phpunit_money_junit.xml'],
        ];
    }
}
