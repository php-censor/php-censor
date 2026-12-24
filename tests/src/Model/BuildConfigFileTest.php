<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model;

use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Yaml\Exception\ParseException;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function symlink;
use function sys_get_temp_dir;

/**
 * @internal
 */
class BuildConfigFileTest extends TestCase
{
    private const array ZERO_CONFIG = ['test' => ['zero' => ['plugin' => 'zero']]];

    private string $buildPath;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->buildPath = sys_get_temp_dir() . '/php-censor-build-config-' . bin2hex(random_bytes(6));
        mkdir($this->buildPath, 0o777, true);
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach (['.php-censor.yml', '.php-censor.yaml'] as $file) {
            if (file_exists($this->buildPath . '/' . $file)) {
                unlink($this->buildPath . '/' . $file);
            }
        }
        rmdir($this->buildPath);

        parent::tearDown();
    }

    /**
     * @param string[] $files
     */
    #[DataProvider('provideRepositoryConfigFileCases')]
    public function testRepositoryConfigFile(array $files, array $expectedConfig, array $expectedWarnings): void
    {
        foreach ($files as $file) {
            file_put_contents($this->buildPath . '/' . $file, "test:\n    from: '" . $file . "'\n");
        }

        [$config, $warnings] = $this->handleConfig();

        $this->assertSame($expectedConfig, $config);
        $this->assertSame($expectedWarnings, $warnings);
    }

    public static function provideRepositoryConfigFileCases(): iterable
    {
        yield 'no file' => [[], self::ZERO_CONFIG, []];

        yield 'yml' => [['.php-censor.yml'], ['test' => ['from' => '.php-censor.yml']], []];

        yield 'yaml' => [['.php-censor.yaml'], ['test' => ['from' => '.php-censor.yaml']], []];

        yield 'yaml takes precedence over yml' => [
            ['.php-censor.yml', '.php-censor.yaml'],
            ['test' => ['from' => '.php-censor.yaml']],
            ['Both ".php-censor.yaml" and ".php-censor.yml" exist in the repository: ".php-censor.yaml" takes precedence.'],
        ];
    }

    #[DataProvider('provideNonArrayConfigFallsBackToTheDefaultConfigCases')]
    public function testNonArrayConfigFallsBackToTheDefaultConfig(string $file, string $content): void
    {
        file_put_contents($this->buildPath . '/' . $file, $content);

        [$config, $warnings] = $this->handleConfig();

        $this->assertSame(self::ZERO_CONFIG, $config);
        $this->assertSame(
            ['In-repository config file "' . $file . '" is empty or invalid: the default config is used instead.'],
            $warnings
        );
    }

    public static function provideNonArrayConfigFallsBackToTheDefaultConfigCases(): iterable
    {
        yield 'empty yml' => ['.php-censor.yml', ''];

        yield 'commented yaml' => ['.php-censor.yaml', "# to do\n"];

        yield 'scalar yaml' => ['.php-censor.yaml', "text\n"];
    }

    public function testNonArrayConfigIsMergedWithDatabaseConfig(): void
    {
        file_put_contents($this->buildPath . '/.php-censor.yaml', '');

        [$config] = $this->handleConfig(['deploy' => ['from' => 'db']], false);

        $this->assertSame(self::ZERO_CONFIG + ['deploy' => ['from' => 'db']], $config);
    }

    public function testDatabaseConfigIsMergedOverRepositoryConfig(): void
    {
        file_put_contents($this->buildPath . '/.php-censor.yaml', "test:\n    from: file\nsetup:\n    from: file\n");

        [$config] = $this->handleConfig(['test' => ['from' => 'db']], false);

        $this->assertSame(['test' => ['from' => 'db'], 'setup' => ['from' => 'file']], $config);
    }

    public function testDatabaseConfigReplacesRepositoryConfig(): void
    {
        file_put_contents($this->buildPath . '/.php-censor.yaml', "setup:\n    from: file\n");

        [$config] = $this->handleConfig(['test' => ['from' => 'db']], true);

        $this->assertSame(['test' => ['from' => 'db']], $config);
    }

    public function testNoPrecedenceWarningWhenOneFileIsALinkToTheOther(): void
    {
        file_put_contents($this->buildPath . '/.php-censor.yaml', "test:\n    from: yaml\n");
        symlink('.php-censor.yaml', $this->buildPath . '/.php-censor.yml');

        [$config, $warnings] = $this->handleConfig();

        $this->assertSame(['test' => ['from' => 'yaml']], $config);
        $this->assertSame([], $warnings);
    }

    public function testPrecedenceWarningIsLoggedBeforeAParseError(): void
    {
        file_put_contents($this->buildPath . '/.php-censor.yaml', 'a: [1, 2');
        file_put_contents($this->buildPath . '/.php-censor.yml', "test:\n    from: yml\n");

        $warnings = [];

        try {
            $this->handleConfig([], false, $warnings);
            $this->fail('A parse error was expected.');
        } catch (ParseException) {
            $this->assertCount(1, $warnings);
        }
    }

    public function testCloneDepthWarningNamesTheFileInUse(): void
    {
        file_put_contents($this->buildPath . '/.php-censor.yaml', "build_settings:\n    clone_depth: 1\n");

        [, $warnings] = $this->handleConfig();

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('in-repository config file (".php-censor.yaml")', $warnings[0]);
    }

    /**
     * @return array{0: array, 1: string[]}
     */
    private function handleConfig(
        array $databaseConfig = [],
        bool $overwriteBuildConfig = true,
        array &$warnings = [],
    ): array {
        $project = $this->createStub(Project::class);
        $project->method('getOverwriteBuildConfig')->willReturn($overwriteBuildConfig);

        $build = $this
            ->getStubBuilder(Build::class)
            ->setConstructorArgs([$this->createStub(StoreRegistry::class)])
            ->onlyMethods(['getProject', 'getZeroConfigPlugins'])
            ->getStub()
        ;
        $build->method('getProject')->willReturn($project);
        $build->method('getZeroConfigPlugins')->willReturn(self::ZERO_CONFIG);

        $config = [];

        $builder = $this->createStub(Builder::class);
        $builder->method('getConfig')->willReturn($databaseConfig);
        $builder->method('setConfig')->willReturnCallback(
            static function (array $value) use (&$config): void {
                $config = $value;
            }
        );
        $builder->method('logWarning')->willReturnCallback(
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            }
        );

        new ReflectionMethod(Build::class, 'handleConfig')->invoke($build, $builder, $this->buildPath);

        return [$config, $warnings];
    }
}
