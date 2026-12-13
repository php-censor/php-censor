<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin\SecurityChecker;
use PHPUnit\Framework\TestCase;

use function file_exists;
use function is_dir;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function touch;
use function uniqid;
use function unlink;

/**
 * Unit test for the SecurityChecker plugin.
 *
 * @internal
 */
class SecurityCheckerTest extends TestCase
{
    private string $tempBuildPath;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->tempBuildPath = sys_get_temp_dir() . '/php-censor-security-checker-test-' . uniqid('', true) . '/';
        mkdir($this->tempBuildPath, 0o777, true);
        touch($this->tempBuildPath . 'composer.lock');
    }

    #[Override]
    protected function tearDown(): void
    {
        $lockFile = $this->tempBuildPath . 'composer.lock';
        if (file_exists($lockFile)) {
            unlink($lockFile);
        }

        if (is_dir($this->tempBuildPath)) {
            rmdir($this->tempBuildPath);
        }

        parent::tearDown();
    }

    public function testExecuteRunsSymfonyBinaryDirectlyWithoutPhpPrefix(): void
    {
        $builder = $this->createMock(Builder::class);
        $builder->buildPath = $this->tempBuildPath;

        $builder
            ->expects($this->once())
            ->method('findBinary')
            ->with('symfony', $this->anything(), $this->anything(), $this->anything())
            ->willReturn('/usr/local/bin/symfony')
        ;
        $builder
            ->expects($this->once())
            ->method('executeCommand')
            ->with(
                '%s check:security --format=json --dir=%s',
                '/usr/local/bin/symfony',
                $this->tempBuildPath . 'composer.lock'
            )
            ->willReturn(true)
        ;
        $builder
            ->expects($this->once())
            ->method('getLastOutput')
            ->willReturn('{}')
        ;

        $build = $this->createStub(Build::class);
        $build->method('isDebug')->willReturn(false);

        $plugin = new SecurityChecker($builder, $build);

        $this->assertTrue($plugin->execute());
    }

    public function testExecuteRunsLocalPhpSecurityCheckerBinaryDirectlyWithoutPhpPrefix(): void
    {
        $builder = $this->createMock(Builder::class);
        $builder->buildPath = $this->tempBuildPath;

        $builder
            ->expects($this->once())
            ->method('findBinary')
            ->with('local-php-security-checker', $this->anything(), $this->anything(), $this->anything())
            ->willReturn('/usr/local/bin/local-php-security-checker')
        ;
        $builder
            ->expects($this->once())
            ->method('executeCommand')
            ->with(
                '%s --format=json --path="%s"',
                '/usr/local/bin/local-php-security-checker',
                $this->tempBuildPath . 'composer.lock'
            )
            ->willReturn(true)
        ;
        $builder
            ->expects($this->once())
            ->method('getLastOutput')
            ->willReturn('{}')
        ;

        $build = $this->createStub(Build::class);
        $build->method('isDebug')->willReturn(false);

        $plugin = new SecurityChecker($builder, $build, ['binary_type' => 'local-php-security-checker']);

        $this->assertTrue($plugin->execute());
    }
}
