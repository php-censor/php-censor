<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Build;

use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build;
use PHPCensor\Model\Build\GitBuild;
use PHPCensor\Model\Build\HgBuild;
use PHPCensor\Model\Build\SvnBuild;
use PHPCensor\Model\Project;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function basename;
use function bin2hex;
use function chmod;
use function escapeshellarg;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function mkdir;
use function preg_match;
use function preg_match_all;
use function random_bytes;
use function rmdir;
use function shell_exec;
use function sprintf;
use function str_contains;
use function sys_get_temp_dir;
use function unlink;
use function vsprintf;

/**
 * The SSH key file and wrapper written for a clone must be removed, even when the clone throws.
 *
 * @internal
 */
class SshCloneTest extends TestCase
{
    private const string PRIVATE_KEY = "-----BEGIN OPENSSH PRIVATE KEY-----\r\nkey\r\n-----END OPENSSH PRIVATE KEY-----";

    /**
     * @param class-string<Build> $buildClass
     */
    private function createBuild(string $buildClass): Build
    {
        $project = $this->createStub(Project::class);
        $project->method('getSshPrivateKey')->willReturn(self::PRIVATE_KEY);
        $project->method('getReference')->willReturn('ssh://hg@example.com/repo');

        $build = $this
            ->getMockBuilder($buildClass)
            ->setConstructorArgs([
                $this->createStub(ConfigurationInterface::class),
                $this->createStub(StoreRegistry::class),
                ['branch' => 'main'],
            ])
            ->onlyMethods(['getProject'])
            ->getMock()
        ;
        $build->expects($this->atLeastOnce())->method('getProject')->willReturn($project);

        return $build;
    }

    /**
     * @param class-string<Build> $buildClass
     */
    #[DataProvider('provideTemporaryFilesAreRemovedWhenTheCloneThrowsCases')]
    public function testTemporaryFilesAreRemovedWhenTheCloneThrows(string $buildClass, int $expectedFiles): void
    {
        $files = [];
        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $command, string ...$arguments) use (&$files): bool {
                // The key file path is in the wrapper (git, svn) or in the --ssh argument (hg, no wrapper):
                preg_match_all('#(/[^\s"\']+/(?:key|sh)_[^\s"\']+)#', $command . ' ' . implode(' ', $arguments), $matches);
                $files = $matches[1];
                foreach ($files as $file) {
                    if (str_contains(basename($file), 'sh_')) {
                        preg_match("#-i '([^']+)'#", (string) file_get_contents($file), $keyMatch);
                        $files[] = $keyMatch[1];
                    }
                }

                throw new RuntimeException('clone failed');
            })
        ;

        $build = $this->createBuild($buildClass);

        try {
            (fn (Builder $builder) => $this->cloneBySsh($builder, '/tmp/clone'))->call($build, $builder);
            $this->fail('The clone exception must be rethrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('clone failed', $e->getMessage());
        }

        $this->assertCount($expectedFiles, $files, 'The key file (and the ssh wrapper of git and svn) must be used by the clone.');
        foreach ($files as $file) {
            $this->assertFileDoesNotExist($file);
        }
    }

    public static function provideTemporaryFilesAreRemovedWhenTheCloneThrowsCases(): iterable
    {
        return [
            'git' => [GitBuild::class, 2],
            'hg' => [HgBuild::class, 1],
            'svn' => [SvnBuild::class, 2],
        ];
    }

    public function testHgKeepsItsOwnSshCommand(): void
    {
        $command = null;
        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $cmd, string ...$arguments) use (&$command): bool {
                $command = vsprintf($cmd, $arguments);

                return false;
            })
        ;

        $build = $this->createBuild(HgBuild::class);
        (fn (Builder $builder) => $this->cloneBySsh($builder, '/tmp/clone'))->call($build, $builder);

        // Not the git/svn wrapper (StrictHostKeyChecking=no): hg keeps the host key checking of known_hosts.
        // The branch is the value of --rev= and -- ends the option parsing (option injection guard):
        $this->assertMatchesRegularExpression(
            "#^hg clone --ssh 'ssh -i '\\\\''/[^']+/key_[^']+'\\\\''' --rev='main' -- 'ssh://hg@example.com/repo' '/tmp/clone'$#",
            (string) $command
        );
        $this->assertStringNotContainsString('StrictHostKeyChecking', (string) $command);
    }

    public function testSshWrapperForwardsArgumentsAsTheyAre(): void
    {
        $bin = sys_get_temp_dir() . '/fake-ssh-' . bin2hex(random_bytes(4));
        mkdir($bin, 0o700);
        file_put_contents($bin . '/ssh', "#!/bin/sh\nfor argument in \"\$@\"; do echo \"[\$argument]\"; done\n");
        chmod($bin . '/ssh', 0o700);

        $build = new GitBuild($this->createStub(ConfigurationInterface::class), $this->createStub(StoreRegistry::class));
        $wrapper = (fn (string $keyFile): string => $this->writeSshWrapper($keyFile))->call($build, '/tmp/key with space');

        try {
            $output = (string) shell_exec(sprintf(
                'PATH=%s %s %s %s',
                escapeshellarg($bin),
                escapeshellarg($wrapper),
                escapeshellarg('git@example.com'),
                escapeshellarg("git-upload-pack 'my repo'")
            ));
        } finally {
            unlink($wrapper);
            unlink($bin . '/ssh');
            rmdir($bin);
        }

        $this->assertStringContainsString("[-i]\n[/tmp/key with space]\n[git@example.com]\n[git-upload-pack 'my repo']\n", $output);
    }

    public function testKeyFileIsNormalized(): void
    {
        $key = null;
        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $cmd, string ...$arguments) use (&$key): bool {
                preg_match('#(/[^\s"\']+/key_[^\s"\']+)#', $arguments[0], $matches);
                $key = (string) file_get_contents($matches[1]);

                return false;
            })
        ;

        $build = $this->createBuild(HgBuild::class);
        (fn (Builder $builder) => $this->cloneBySsh($builder, '/tmp/clone'))->call($build, $builder);

        $this->assertSame("-----BEGIN OPENSSH PRIVATE KEY-----\nkey\n-----END OPENSSH PRIVATE KEY-----\n", $key);
    }
}
