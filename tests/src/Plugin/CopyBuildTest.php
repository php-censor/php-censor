<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Helper\CommandExecutor;
use PHPCensor\Logging\BuildLogger;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use PHPCensor\Plugin\CopyBuild;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function func_get_args;
use function is_dir;
use function is_file;
use function mkdir;
use function realpath;
use function rmdir;
use function tempnam;
use function unlink;

/**
 * @internal
 */
#[CoversNothing]
class CopyBuildTest extends TestCase
{
    private string $buildPath;

    private array $directories = [];

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->directories as $directory) {
            if ($directory) {
                $filenames = [
                    'tree/four.php',
                    'tree',
                    '.two.yml',
                    'one.php',
                ];

                foreach ($filenames as $filename) {
                    if (is_dir($directory . $filename)) {
                        @rmdir($directory . $filename);
                    } elseif (is_file($directory . $filename)) {
                        @unlink($directory . $filename);
                    }
                }

                @rmdir($directory);
            }
        }
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $directory = $this->buildTemp();

        mkdir($directory);

        file_put_contents($directory . 'one.php', '');
        file_put_contents($directory . '.two.yml', '');

        mkdir($directory . 'tree');

        file_put_contents($directory . 'tree/four.php', '');

        $this->directories[] = $directory;
        $this->buildPath = $directory;
    }

    protected function buildTemp(): string
    {
        $directory = tempnam(ROOT_DIR . 'tests/runtime/', 'copy_build_test_');
        @unlink($directory);

        return $directory . '/';
    }

    protected function getPlugin(array $options = []): Plugin
    {
        /** @var Builder|MockObject $builder */
        $builder = $this->createStub(Builder::class);

        $executor = new CommandExecutor($this->createStub(BuildLogger::class), '');

        $builder
            ->method('interpolate')
            ->willReturnArgument(0)
        ;

        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function () use ($executor) {
                $args = func_get_args();

                return $executor->executeCommand($args);
            })
        ;

        $builder->buildPath = $this->buildPath;
        $builder->directory = $this->buildPath;

        return new CopyBuild($builder, $this->createStub(Build::class), $options);
    }

    public function testExecuteAbsolute(): void
    {
        $directory = $this->buildTemp();
        $this->directories[] = $directory;

        $plugin = $this->getPlugin([
            'directory' => $directory,
        ]);

        $this->assertTrue($plugin->execute());

        $this->assertFileExists($directory);
        $this->assertDirectoryExists($directory);

        $this->assertFileExists($directory . '/one.php');
        $this->assertFileExists($directory . '.two.yml');

        $this->assertFileExists($directory . '/tree');
        $this->assertDirectoryExists($directory . '/tree');

        $this->assertFileExists($directory . '/tree/four.php');
    }

    public function testExecuteRelative(): void
    {
        $directory = '../copy_build_test_relative';
        $this->directories[] = ROOT_DIR . 'tests/runtime/copy_build_test_relative/';

        $plugin = $this->getPlugin([
            'directory' => $directory,
        ]);

        $this->assertTrue($plugin->execute());

        $this->assertFileExists(realpath($this->buildPath . '/../copy_build_test_relative'));
        $this->assertDirectoryExists(realpath($this->buildPath . '/../copy_build_test_relative'));

        $this->assertFileExists(realpath($this->buildPath . '/../copy_build_test_relative/one.php'));
        $this->assertFileExists(realpath($this->buildPath . '/../copy_build_test_relative/.two.yml'));

        $this->assertFileExists(realpath($this->buildPath . '/../copy_build_test_relative/tree'));
        $this->assertDirectoryExists(realpath($this->buildPath . '/../copy_build_test_relative/tree'));

        $this->assertFileExists(realpath($this->buildPath . '/../copy_build_test_relative/tree/four.php'));
    }
}
