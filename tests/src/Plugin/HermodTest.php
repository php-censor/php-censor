<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin\Hermod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_shift;
use function escapeshellarg;
use function sprintf;
use function str_replace;

/**
 * @internal
 */
class HermodTest extends TestCase
{
    private const string BUILD_PATH = '/tmp/php-censor-build/';

    /**
     * @var string[]
     */
    private array $commands = [];

    /**
     * @var string[]
     */
    private array $failures = [];

    /**
     * @var string[]
     */
    private array $searchedBinaries = [];

    /**
     * Results of the commands, in order. The next ones succeed.
     *
     * @var bool[]
     */
    private array $results = [];

    private string $branch = 'main';

    private function createPlugin(array $options): Hermod
    {
        $build = $this->createStub(Build::class);
        $build->method('getBuildPath')->willReturn(self::BUILD_PATH);

        $builder = $this->createStub(Builder::class);
        $builder->buildPath = self::BUILD_PATH;
        $builder->directory = self::BUILD_PATH;
        $builder
            ->method('findBinary')
            ->willReturnCallback(function (array|string $binary): string {
                $this->searchedBinaries = (array) $binary;

                return '/bin/hermod';
            })
        ;
        $builder
            ->method('executeCommand')
            ->willReturnCallback(function (string $format, string ...$values): bool {
                // The same steps as in the builder and the command executor
                $this->commands[] = sprintf(str_replace(Builder::PHP_CLI_TAG, 'php', $format), ...$values);

                return array_shift($this->results) ?? true;
            })
        ;
        $builder
            ->method('interpolate')
            ->willReturnCallback(fn (string $input): string => str_replace('%BRANCH%', $this->branch, $input))
        ;
        $builder
            ->method('logFailure')
            ->willReturnCallback(function (string $message): void {
                $this->failures[] = $message;
            })
        ;

        return new Hermod($builder, $build, $options);
    }

    private function runPlugin(array $options): bool
    {
        return $this->createPlugin($options)->execute();
    }

    public function testPluginName(): void
    {
        $this->assertSame('hermod', Hermod::pluginName());
    }

    public function testOnlyHermodIsSearched(): void
    {
        $this->createPlugin(['env' => 'production']);

        $this->assertSame(['hermod', 'hermod.phar'], $this->searchedBinaries);
    }

    #[DataProvider('provideDeployCases')]
    public function testDeploy(array $options, string $expected): void
    {
        $this->assertTrue($this->runPlugin(['env' => 'production'] + $options));
        $this->assertSame(['php /bin/hermod -n -v ' . $expected], $this->commands);
        $this->assertSame([], $this->failures);
    }

    public static function provideDeployCases(): iterable
    {
        return [
            'environment only' => [[], "deploy -- 'production'"],
            'branch' => [['branch' => 'main'], "deploy --branch='main' -- 'production'"],
            'interpolated branch' => [['branch' => '%BRANCH%'], "deploy --branch='main' -- 'production'"],
            'tag' => [['tag' => 'v1.0'], "deploy --tag='v1.0' -- 'production'"],
            'numeric tag' => [['tag' => 2026], "deploy --tag='2026' -- 'production'"],
            'dry run' => [['dry_run' => true], "deploy --dry-run -- 'production'"],
            'disabled options' => [['dry_run' => false, 'check' => false], "deploy -- 'production'"],
            'branch and dry run' => [
                ['branch' => 'main', 'dry_run' => true],
                "deploy --branch='main' --dry-run -- 'production'",
            ],
        ];
    }

    public function testCheckRunsFirst(): void
    {
        $this->assertTrue($this->runPlugin(['env' => 'production', 'check' => true]));
        $this->assertSame(
            ["php /bin/hermod -n check -- 'production'", "php /bin/hermod -n -v deploy -- 'production'"],
            $this->commands
        );
    }

    public function testFailedCheckStopsTheDeployment(): void
    {
        $this->results = [false];

        $this->assertFalse($this->runPlugin(['env' => 'production', 'check' => true]));
        $this->assertSame(["php /bin/hermod -n check -- 'production'"], $this->commands);
    }

    public function testFailedDeploymentFailsTheStep(): void
    {
        $this->results = [false];

        $this->assertFalse($this->runPlugin(['env' => 'production']));
    }

    #[DataProvider('provideInvalidOptionsStopBeforeAnyCommandCases')]
    public function testInvalidOptionsStopBeforeAnyCommand(array $options, string $failure): void
    {
        $this->branch = '';

        $this->assertFalse($this->runPlugin($options + ['check' => true]));
        $this->assertSame([], $this->commands);
        $this->assertSame([$failure], $this->failures);
    }

    public static function provideInvalidOptionsStopBeforeAnyCommandCases(): iterable
    {
        $noEnvironment = 'You must specify environment.';

        return [
            'no environment' => [[], $noEnvironment],
            'environment without value' => [['env' => null], $noEnvironment],
            'environment empty once interpolated' => [['env' => ' %BRANCH% '], $noEnvironment],
            'environment is a list' => [['env' => ['production']], $noEnvironment],
            'branch and tag' => [
                ['env' => 'production', 'branch' => 'main', 'tag' => 'v1.0'],
                'Options "branch" and "tag" cannot be used together.',
            ],
            'branch without value' => [['env' => 'production', 'branch' => null], 'Option "branch" is empty.'],
            'branch empty once interpolated' => [
                ['env' => 'production', 'branch' => '%BRANCH%'],
                'Option "branch" is empty.',
            ],
            'empty tag' => [['env' => 'production', 'tag' => ''], 'Option "tag" is empty.'],
        ];
    }

    public function testValuesAreEscaped(): void
    {
        $this->branch = "fix/100%s-l'été;\$(id)";

        $this->assertTrue($this->runPlugin(['env' => 'production', 'branch' => '%BRANCH%']));
        $this->assertSame(
            ['php /bin/hermod -n -v deploy --branch=' . escapeshellarg($this->branch) . " -- 'production'"],
            $this->commands
        );
    }

    public function testEnvironmentIsNeverAnOption(): void
    {
        $this->assertTrue($this->runPlugin(['env' => '--dry-run']));
        $this->assertSame(["php /bin/hermod -n -v deploy -- '--dry-run'"], $this->commands);
    }
}
