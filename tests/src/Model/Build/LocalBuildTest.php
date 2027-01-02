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

    public function testBareRepositoryExtractsTheBranch(): void
    {
        $this->requireGit();

        $reference = $this->workDir . '/reference.git';
        $this->createBareRepository($reference, 'testbranch');

        $buildPath = $this->workDir . '/build-bare';

        $this->createBareBuild($reference)->createWorkingCopy(
            $this->createExecutingBuilder(),
            $buildPath . '/'
        );

        $this->assertFileExists($buildPath . '/index.php');
        $this->assertSame('visible', file_get_contents($buildPath . '/index.php'));
    }

    /**
     * A branch that starts with "-" must not be parsed as an option of git archive: with
     * "--output=<path>" the archive command opens an arbitrary file for writing and empties it.
     */
    public function testBareRepositoryBranchIsNotParsedAsAGitOption(): void
    {
        $this->requireGit();

        $reference = $this->workDir . '/reference.git';
        $this->createBareRepository($reference, 'testbranch');

        $victim = $this->workDir . '/victim.txt';
        file_put_contents($victim, 'important');

        $build = $this
            ->getStubBuilder(LocalBuild::class)
            ->setConstructorArgs([
                $this->createStub(ConfigurationInterface::class),
                $this->createStub(StoreRegistry::class),
                ['branch' => '--output=' . $victim],
            ])
            ->onlyMethods(['getProject', 'handleConfig'])
            ->getStub()
        ;
        $project = $this->createStub(Project::class);
        $project->method('getReference')->willReturn($reference);
        $build->method('getProject')->willReturn($project);
        $build->method('handleConfig')->willReturn(true);

        $build->createWorkingCopy(
            $this->createExecutingBuilder(true),
            $this->workDir . '/build-victim/'
        );

        $this->assertSame('important', file_get_contents($victim));
    }

    private function requireGit(): void
    {
        if (null === shell_exec('git --version 2>/dev/null')) {
            $this->markTestSkipped('git is not available.');
        }
    }

    private function createBareRepository(string $path, string $branch): void
    {
        $work = $path . '-work';
        mkdir($work, 0o777, true);
        file_put_contents($work . '/index.php', 'visible');

        foreach ([
            sprintf('git init -q %s 2>/dev/null', escapeshellarg($work)),
            sprintf('git -C %s add -A 2>/dev/null', escapeshellarg($work)),
            sprintf(
                'git -C %s -c user.email=test@example.com -c user.name=test commit -q -m init 2>/dev/null',
                escapeshellarg($work)
            ),
            sprintf('git -C %s branch -M %s 2>/dev/null', escapeshellarg($work), escapeshellarg($branch)),
            sprintf('git clone -q --bare %s %s 2>/dev/null', escapeshellarg($work), escapeshellarg($path)),
        ] as $command) {
            shell_exec($command);
        }
    }

    private function createBareBuild(string $reference): LocalBuild
    {
        $project = $this->createStub(Project::class);
        $project->method('getReference')->willReturn($reference);

        $build = $this
            ->getStubBuilder(LocalBuild::class)
            ->setConstructorArgs([
                $this->createStub(ConfigurationInterface::class),
                $this->createStub(StoreRegistry::class),
                ['branch' => 'testbranch'],
            ])
            ->onlyMethods(['getProject', 'handleConfig'])
            ->getStub()
        ;
        $build->method('getProject')->willReturn($project);
        $build->method('handleConfig')->willReturn(true);

        return $build;
    }

    private function createExecutingBuilder(bool $discardErrors = false): Builder
    {
        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $command, string ...$arguments) use ($discardErrors): bool {
                $cmd = vsprintf($command, $arguments);
                // The option-injection test runs a command that must fail; its expected stderr
                // (git's "invalid object name" and tar's "not a tar archive") must not pollute
                // the test output. The subshell redirect covers the whole pipeline.
                shell_exec($discardErrors ? '(' . $cmd . ') 2>/dev/null' : $cmd);

                return true;
            })
        ;

        return $builder;
    }
}
