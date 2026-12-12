<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Override;
use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\BuildInterpolator;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function dirname;
use function realpath;
use function rtrim;

class TestPlugin extends Plugin
{
    public function __construct(
        Builder $builder,
        Build $build,
        array $options = [],
    ) {
        parent::__construct($builder, $build, $options);
    }

    #[Override]
    public function execute()
    {
        return true;
    }

    /**
     * @return string
     */
    public function getDirectory()
    {
        return $this->directory;
    }

    /**
     * @return string[]
     */
    public function getIgnore()
    {
        return $this->ignore;
    }

    /**
     * @return string
     */
    public function getBinaryPath()
    {
        return $this->binaryPath;
    }

    /**
     * @return array
     */
    public function getBinaryName()
    {
        return $this->binaryName;
    }
}

/**
 * @internal
 */
#[CoversNothing]
class PluginTest extends TestCase
{
    private Builder $builder;
    private Build $build;
    private string $currentDir;
    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        $this->currentDir = rtrim(realpath(__DIR__ . '/../data/builds/build_x/'), '/\\') . '/';

        $this->builder = $this->createStub(Builder::class);
        $this->build = $this->createStub(Build::class);

        $configuration = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;

        $buildStore = new BuildStore($databaseManager, $this->storeRegistry);

        $this->storeRegistry
            ->method('get')
            ->willReturn($buildStore)
        ;

        $this->build
            ->method('getBuildPath')
            ->willReturn($this->currentDir)
        ;

        $this->build
            ->method('getCommitId')
            ->willReturn('commit_hash')
        ;

        $secretStore = $this
            ->getStubBuilder(SecretStore::class)
            ->setConstructorArgs([$databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $environmentStore = $this
            ->getStubBuilder(EnvironmentStore::class)
            ->setConstructorArgs([$databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $interpolator = new BuildInterpolator($environmentStore, $secretStore);
        $interpolator->setupInterpolationVars($this->build, 'http://php-censor.local/', '1.0.0');

        $this->builder
            ->method('interpolate')
            ->willReturnCallback(static fn ($x) => $interpolator->interpolate($x))
        ;

        $this->builder->buildPath = $this->currentDir;
        $this->builder->directory = $this->currentDir;
    }

    public function testDirectory(): void
    {
        $plugin = new TestPlugin($this->builder, $this->build, []);
        $this->assertSame($this->currentDir, $plugin->getDirectory());

        $options = [
            'directory' => '',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->currentDir, $plugin->getDirectory());

        $options = [
            'directory' => 'relative',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->currentDir . 'relative/', $plugin->getDirectory());

        $options = [
            'directory' => 'relative/',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->currentDir . 'relative/', $plugin->getDirectory());

        $options = [
            'directory' => './relative',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->currentDir . 'relative/', $plugin->getDirectory());

        $options = [
            'directory' => '../',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame(dirname(__DIR__) . '/data/builds/', $plugin->getDirectory());

        $options = [
            'directory' => '../../',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame(dirname(__DIR__) . '/data/', $plugin->getDirectory());

        $absoluteRealPath = rtrim(realpath(__DIR__ . '/../data/builds/build_x/'), '/\\') . '/';

        $options = [
            'directory' => $absoluteRealPath,
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($absoluteRealPath, $plugin->getDirectory());

        $options = [
            'directory' => '%BUILD_PATH%relative',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->currentDir . 'relative/', $plugin->getDirectory());

        $options = [
            'directory' => '%BUILD_PATH%/relative/',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->currentDir . 'relative/', $plugin->getDirectory());

        $options = [
            'directory' => '%COMMIT_ID%',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->currentDir . 'commit_hash/', $plugin->getDirectory());

        $options = [
            'directory' => $absoluteRealPath . '%COMMIT_ID%',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($absoluteRealPath . 'commit_hash/', $plugin->getDirectory());

        $this->builder->directory = $this->builder->interpolate($absoluteRealPath . '%COMMIT_ID%');

        $plugin = new TestPlugin($this->builder, $this->build, []);
        $this->assertSame($absoluteRealPath . 'commit_hash/', $plugin->getDirectory());

        $options = [
            'directory' => './docs',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($absoluteRealPath . 'docs/', $plugin->getDirectory());
    }

    public function testIgnore(): void
    {
        $this->builder->ignore = [];

        $options = [
            'ignore' => [],
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame([], $plugin->getIgnore());

        $this->builder->ignore = [
            './vendor',
            'tests',
        ];

        $options = [
            'ignore' => [],
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame([
            'vendor',
            'tests',
        ], $plugin->getIgnore());

        $this->builder->ignore = [
            './vendor',
            'tests',
        ];

        $options = [
            'ignore' => [
                '%BUILD_PATH%docs',
            ],
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame([
            'vendor',
            'tests',
            'docs',
        ], $plugin->getIgnore());
    }

    public function testBinary(): void
    {
        $this->builder->binaryPath = '/builder/bin/';

        $options = [
            'priority_path' => 'binary_path',
            'binary_path' => '/option/%COMMIT_ID%/bin',
            'binary_name' => 'example',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame('/option/commit_hash/bin/', $plugin->getBinaryPath());
        $this->assertSame(['example'], $plugin->getBinaryName());

        $options = [
            'priority_path' => 'binary_path',
            'binary_path' => './bin2',
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame($this->builder->buildPath . 'bin2/', $plugin->getBinaryPath());

        $options = [
            'binary_name' => ['example1', 'example2'],
        ];

        $plugin = new TestPlugin($this->builder, $this->build, $options);
        $this->assertSame('/builder/bin/', $plugin->getBinaryPath());
        $this->assertSame(['example1', 'example2'], $plugin->getBinaryName());

        $absoluteRealPath = rtrim(realpath(__DIR__ . '/../data/builds/build_x/'), '/\\') . '/';
        $this->builder->binaryPath = $this->builder->interpolate($absoluteRealPath . '%COMMIT_ID%/');

        $plugin = new TestPlugin($this->builder, $this->build, []);
        $this->assertSame($absoluteRealPath . 'commit_hash/', $plugin->getBinaryPath());
    }
}
