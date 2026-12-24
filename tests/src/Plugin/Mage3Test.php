<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin\Mage3;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function str_replace;

/**
 * @internal
 */
class Mage3Test extends TestCase
{
    private const string LOG_FILE = '20261224_101500.log';

    private string $directory;

    private string $buildPath;

    /**
     * @var string[]
     */
    private array $logs = [];

    /**
     * @var string[]
     */
    private array $failures = [];

    #[Override]
    protected function setUp(): void
    {
        $this->directory = ROOT_DIR . 'tests/runtime/mage3_test_' . bin2hex(random_bytes(8));
        $this->buildPath = $this->directory . '/build/';

        mkdir($this->buildPath, 0o777, true);
    }

    #[Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function runPlugin(array $options): bool
    {
        $build = $this->createStub(Build::class);
        $build->method('getBuildPath')->willReturn($this->buildPath);

        $builder = $this->createStub(Builder::class);
        $builder->buildPath = $this->buildPath;
        $builder->directory = $this->buildPath;
        $builder->method('findBinary')->willReturn('mage');
        $builder->method('executeCommand')->willReturn(true);
        $builder
            ->method('interpolate')
            ->willReturnCallback(
                fn (string $input): string => str_replace('%LOG_ROOT%', $this->directory . '/logs', $input)
            )
        ;
        $builder
            ->method('log')
            ->willReturnCallback(function (string $message): void {
                $this->logs[] = $message;
            })
        ;
        $builder
            ->method('logFailure')
            ->willReturnCallback(function (string $message): void {
                $this->failures[] = $message;
            })
        ;

        return new Mage3($builder, $build, ['env' => 'production'] + $options)->execute();
    }

    private function createLog(string $directory, string $content): void
    {
        new Filesystem()->mkdir($directory);
        file_put_contents($directory . '/' . self::LOG_FILE, $content);
    }

    private function assertMageLog(string $expected): void
    {
        $this->assertSame([], $this->failures);
        $this->assertContains($expected, $this->logs);
    }

    public function testAbsoluteLogDir(): void
    {
        $this->createLog($this->directory . '/logs', "first line\n\n  second line\n");

        $this->assertTrue($this->runPlugin(['log_dir' => $this->directory . '/logs']));
        $this->assertMageLog("first line\nsecond line");
    }

    public function testLogDirIsAbsoluteAfterInterpolation(): void
    {
        $this->createLog($this->directory . '/logs/app', 'interpolated');

        $this->assertTrue($this->runPlugin(['log_dir' => '%LOG_ROOT%/app']));
        $this->assertMageLog('interpolated');
    }

    public function testRelativeLogDirIsInTheBuildDirectory(): void
    {
        $this->createLog($this->buildPath . 'var/log', 'relative');

        $this->assertTrue($this->runPlugin(['log_dir' => 'var/log']));
        $this->assertMageLog('relative');
    }

    public function testLogDirIsTheBuildDirectoryByDefault(): void
    {
        $this->createLog($this->buildPath, 'default');

        $this->assertTrue($this->runPlugin([]));
        $this->assertMageLog('default');
    }

    public function testMissingLogDirDoesNotChangeTheResult(): void
    {
        $this->assertTrue($this->runPlugin(['log_dir' => $this->directory . '/missing']));
        $this->assertSame(['Log directory not found'], $this->failures);
    }
}
