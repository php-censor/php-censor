<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Build;

use Override;
use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build\LocalBuild;
use PHPCensor\Model\Project;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function escapeshellarg;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function shell_exec;
use function sys_get_temp_dir;
use function vsprintf;

/**
 * @internal
 */
class LocalBuildTest extends TestCase
{
    private string $workDir;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->workDir = sys_get_temp_dir() . '/php-censor-local-build-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/reference', 0o777, true);
        file_put_contents($this->workDir . '/reference/index.php', 'visible');
        file_put_contents($this->workDir . '/reference/.hidden', 'dotfile');
    }

    #[Override]
    protected function tearDown(): void
    {
        shell_exec('rm -rf ' . escapeshellarg($this->workDir));

        parent::tearDown();
    }

    public function testCreateWorkingCopyCopiesTheWholeReferenceDirectory(): void
    {
        $project = $this->createStub(Project::class);
        $project->method('getReference')->willReturn($this->workDir . '/reference/');

        $build = $this
            ->getStubBuilder(LocalBuild::class)
            ->setConstructorArgs([
                $this->createStub(ConfigurationInterface::class),
                $this->createStub(StoreRegistry::class),
                [],
            ])
            ->onlyMethods(['getProject', 'handleConfig'])
            ->getStub()
        ;
        $build->method('getProject')->willReturn($project);
        $build->method('handleConfig')->willReturn(true);

        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $command, string ...$arguments): bool {
                shell_exec(vsprintf($command, $arguments));

                return true;
            })
        ;

        $buildPath = $this->workDir . '/build';

        $this->assertTrue($build->createWorkingCopy($builder, $buildPath . '/'));

        $this->assertFileExists($buildPath . '/index.php');
        $this->assertFileExists($buildPath . '/.hidden');
        $this->assertSame('visible', file_get_contents($buildPath . '/index.php'));
        $this->assertSame('dotfile', file_get_contents($buildPath . '/.hidden'));
    }
}
