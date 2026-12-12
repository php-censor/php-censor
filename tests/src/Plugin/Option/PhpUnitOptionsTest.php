<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Option;

use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Plugin\Option\PhpUnitOptions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for the PHPUnitOptions parser.
 *
 * @author Pablo Tejada <pablo@ptejada.com>
 *
 * @internal
 */
#[CoversNothing]
class PhpUnitOptionsTest extends TestCase
{
    #[DataProvider('provideCommandArgumentsCases')]
    public function testCommandArguments(array $rawOptions, array $parsedArguments): void
    {
        $configuration = $this->createStub(ConfigurationInterface::class);

        $options = new PhpUnitOptions($configuration, $rawOptions, '/location');
        $this->assertSame($parsedArguments, $options->getCommandArguments());
    }

    public static function provideCommandArgumentsCases(): iterable
    {
        return [
            [
                [
                    'config' => 'tests/phpunit.xml',
                    'args' => '--stop-on-error --log-junit /path/to/log/',
                ],
                [
                    'stop-on-error' => '',
                    'log-junit' => '/path/to/log/',
                    'configuration' => 'tests/phpunit.xml',
                ],
            ],
            [
                [
                    'coverage' => '',
                ],
                [],
            ],
            [
                [
                    'coverage' => '/path/to/coverage2/',
                ],
                [
                    'coverage-text' => null,
                ],
            ],
            [
                [
                    'coverage' => true,
                    'directory' => [
                        '/path/to/test1/',
                        '/path/to/test2/',
                    ],
                ],
                [
                    'coverage-text' => null,
                ],
            ],
            [
                [
                    'config' => ['tests/phpunit.xml'],
                    'args' => '--testsuite=unit --bootstrap=vendor/autoload.php',
                ],
                [
                    'testsuite' => 'unit',
                    'bootstrap' => 'vendor/autoload.php',
                    'configuration' => ['tests/phpunit.xml'],
                ],
            ],
            [
                [
                    'config' => ['tests/phpunit.xml'],
                    'args' => "--testsuite='unit' --bootstrap 'vendor/autoload.php'",
                ],
                [
                    'testsuite' => 'unit',
                    'bootstrap' => 'vendor/autoload.php',
                    'configuration' => ['tests/phpunit.xml'],
                ],
            ],
            [
                [
                    'config' => ['tests/phpunit.xml'],
                    'args' => '--testsuite="unit" --bootstrap "vendor/autoload.php"',
                ],
                [
                    'testsuite' => 'unit',
                    'bootstrap' => 'vendor/autoload.php',
                    'configuration' => ['tests/phpunit.xml'],
                ],
            ],
        ];
    }

    public function testGetters(): void
    {
        $configuration = $this->createStub(ConfigurationInterface::class);

        $options = new PhpUnitOptions(
            $configuration,
            [
                'run_from' => '/path/to/run/from',
                'path' => 'subTest',
            ],
            '/location'
        );

        $this->assertSame('/path/to/run/from', $options->getRunFrom());
        $this->assertSame('subTest', $options->getTestsPath());
        $this->assertNull($options->getOption('random'));
        $this->assertEmpty($options->getDirectories());
        $this->assertEmpty($options->getConfigFiles());

        $files = $options->getConfigFiles(ROOT_DIR);

        $this->assertFileExists(ROOT_DIR . $files[0]);
    }
}
