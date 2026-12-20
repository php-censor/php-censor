<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin\Shell;
use PHPUnit\Framework\TestCase;

/**
 * The shell plugin must expand %SECRET:name% in its commands, as documented in
 * docs/en/interpolation.md.
 *
 * @internal
 */
class ShellTest extends TestCase
{
    /**
     * @param string[] $commands
     *
     * @return string[] the commands the plugin handed over to executeCommand()
     */
    private function runShellPlugin(array $commands): array
    {
        $build = $this->createStub(Build::class);
        $build->method('getBuildPath')->willReturn('/tmp/build/');

        $executed = [];
        $useSecrets = [];
        $buildPath = '/tmp/build';

        $builder = $this->createStub(Builder::class);
        $builder->buildPath = $buildPath;
        $builder->directory = $buildPath;
        $builder
            ->method('interpolate')
            ->willReturnCallback(
                static function (string $input, bool $secrets = false) use (&$useSecrets, $buildPath): string {
                    $useSecrets[] = $secrets;

                    return str_replace(
                        ['%SECRET:mytoken%', '%BUILD_PATH%'],
                        ['s3cr3t', $buildPath],
                        $input,
                    );
                }
            )
        ;
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string ...$arguments) use (&$executed): bool {
                $executed[] = $arguments[0];

                return true;
            })
        ;

        $plugin = new Shell($builder, $build, ['commands' => $commands]);

        $this->assertTrue($plugin->execute());

        $this->assertSame(array_fill(0, count($commands), true), $useSecrets);

        return $executed;
    }

    public function testCommandsAreInterpolatedWithSecrets(): void
    {
        $this->assertSame(
            ['echo TOKEN=s3cr3t'],
            $this->runShellPlugin(['echo TOKEN=%SECRET:mytoken%']),
        );
    }

    public function testCommandsKeepWorkingWithoutSecrets(): void
    {
        $this->assertSame(
            ['chmod u+x /tmp/build/bin/console'],
            $this->runShellPlugin(['chmod u+x %BUILD_PATH%/bin/console']),
        );
    }
}
