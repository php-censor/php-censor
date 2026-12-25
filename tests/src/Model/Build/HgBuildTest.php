<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Build;

use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build;
use PHPCensor\Model\Build\HgBuild;
use PHPCensor\Model\Project;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;

use function vsprintf;

/**
 * Mercurial scans every argument for --config before it reads the command, so a branch that starts
 * with "-" would be applied as a config option, and an alias config replaces the hg command with a
 * shell command. The branch must reach hg only as the value of --rev=, never as a bare argument.
 *
 * @internal
 */
class HgBuildTest extends TestCase
{
    private const string MALICIOUS_BRANCH = '--config=alias.clone=!id > /tmp/poc.txt';

    private function createBuild(array $initialData): Build
    {
        $project = $this->createStub(Project::class);
        $project->method('getReference')->willReturn('https://example.com/repo');

        $build = $this
            ->getStubBuilder(HgBuild::class)
            ->setConstructorArgs([
                $this->createStub(ConfigurationInterface::class),
                $this->createStub(StoreRegistry::class),
                $initialData,
            ])
            ->onlyMethods(['getProject'])
            ->getStub()
        ;
        $build->method('getProject')->willReturn($project);

        return $build;
    }

    public function testCloneByHttpPassesTheBranchAsARevOption(): void
    {
        $command = null;
        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $cmd, string ...$arguments) use (&$command): bool {
                $command = vsprintf($cmd, $arguments);

                return true;
            })
        ;

        $build = $this->createBuild(['branch' => self::MALICIOUS_BRANCH]);
        (fn (Builder $builder) => $this->cloneByHttp($builder, '/tmp/clone'))->call($build, $builder);

        $this->assertSame(
            "hg clone --rev='" . self::MALICIOUS_BRANCH . "' -- 'https://example.com/repo' '/tmp/clone'",
            (string) $command
        );
    }

    public function testPostCloneSetupPassesTheBranchAsARevOption(): void
    {
        $command = null;
        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $cmd, string ...$arguments) use (&$command): bool {
                $command = vsprintf($cmd, $arguments);

                return true;
            })
        ;

        $build = $this->createBuild(['branch' => self::MALICIOUS_BRANCH, 'commit_id' => 'abc123def456']);
        (fn (Builder $builder) => $this->postCloneSetup($builder, '/tmp/clone'))->call($build, $builder);

        $this->assertSame(
            "cd '/tmp/clone' && hg checkout --rev='" . self::MALICIOUS_BRANCH . "'",
            (string) $command
        );
    }
}
