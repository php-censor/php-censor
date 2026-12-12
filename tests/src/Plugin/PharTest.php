<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use Override;
use Phar as PHPPhar;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;
use PHPCensor\Plugin\Phar as PharPlugin;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function ini_get;
use function is_dir;
use function is_file;
use function mkdir;
use function rmdir;
use function tempnam;
use function trim;
use function unlink;

/**
 * @internal
 */
#[CoversNothing]
class PharTest extends TestCase
{
    private array $directories = [];

    #[Override]
    protected function tearDown(): void
    {
        $this->cleanSource();
    }

    protected function getPlugin(array $options = []): Plugin
    {
        $builder = $this->createStub(Builder::class);

        $builder
            ->method('interpolate')
            ->willReturnArgument(0)
        ;

        $buildPath = $this->buildSource();
        $builder->buildPath = $buildPath;
        $builder->directory = $buildPath;

        return new PharPlugin($builder, $this->createStub(Build::class), $options);
    }

    protected function buildTemp(): string
    {
        $directory = tempnam(ROOT_DIR . 'tests/runtime/', 'phar_test_');
        @unlink($directory);

        return $directory . '/';
    }

    protected function buildSource(): string
    {
        $directory = $this->buildTemp();

        mkdir($directory);
        file_put_contents($directory . 'one.php', '<?= "one";');
        file_put_contents($directory . 'two.php', '<?= "two";');
        mkdir($directory . 'config');
        file_put_contents($directory . 'config/config.ini', '[config]');
        mkdir($directory . 'views');
        file_put_contents($directory . 'views/index.phtml', '<?= "hello";');

        $this->directories[] = $directory;

        return $directory;
    }

    protected function cleanSource(): void
    {
        foreach ($this->directories as $directory) {
            if ($directory) {
                $filenames = [
                    'build.phar',
                    'stub.php',
                    'views/index.phtml',
                    'views',
                    'config/config.ini',
                    'config',
                    'two.php',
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

    protected function checkReadonly(): void
    {
        if (ini_get('phar.readonly')) {
            $this->markTestSkipped('Test skipped because phar writing disabled in php.ini.');
        }
    }

    public function testPlugin(): void
    {
        $plugin = $this->getPlugin();
        $this->assertInstanceOf(Plugin::class, $plugin);
        $this->assertInstanceOf(Build::class, $plugin->getBuild());
        $this->assertInstanceOf(Builder::class, $plugin->getBuilder());
    }

    public function testFilename(): void
    {
        $plugin = $this->getPlugin();
        $this->assertSame('build.phar', $plugin->getFilename());

        $plugin = $this->getPlugin(['filename' => 'another.phar']);
        $this->assertSame('another.phar', $plugin->getFilename());
    }

    public function testRegExp(): void
    {
        $plugin = $this->getPlugin();
        $this->assertSame('/\.php$/', $plugin->getRegExp());

        $plugin = $this->getPlugin(['regexp' => '/\.(php|phtml)$/']);
        $this->assertSame('/\.(php|phtml)$/', $plugin->getRegExp());
    }

    public function testStub(): void
    {
        $plugin = $this->getPlugin();
        $this->assertNull($plugin->getStub());

        $plugin = $this->getPlugin(['stub' => 'stub.php']);
        $this->assertSame('stub.php', $plugin->getStub());
    }

    public function testExecute(): void
    {
        $this->checkReadonly();

        $plugin = $this->getPlugin();

        $this->assertTrue($plugin->execute());

        $this->assertFileExists($plugin->getBuilder()->buildPath . 'build.phar');
        PHPPhar::loadPhar($plugin->getBuilder()->buildPath . 'build.phar');
        $this->assertFileEquals($plugin->getBuilder()->buildPath . 'one.php', 'phar://build.phar/one.php');
        $this->assertFileEquals($plugin->getBuilder()->buildPath . 'two.php', 'phar://build.phar/two.php');
        $this->assertFileDoesNotExist('phar://build.phar/config/config.ini');
        $this->assertFileDoesNotExist('phar://build.phar/views/index.phtml');
    }

    public function testExecuteRegExp(): void
    {
        $this->checkReadonly();

        $plugin = $this->getPlugin(['regexp' => '/\.(php|phtml)$/']);

        $this->assertTrue($plugin->execute());

        $this->assertFileExists($plugin->getBuilder()->buildPath . 'build.phar');
        PHPPhar::loadPhar($plugin->getBuilder()->buildPath . 'build.phar');
        $this->assertFileEquals($plugin->getBuilder()->buildPath . 'one.php', 'phar://build.phar/one.php');
        $this->assertFileEquals($plugin->getBuilder()->buildPath . 'two.php', 'phar://build.phar/two.php');
        $this->assertFileDoesNotExist('phar://build.phar/config/config.ini');
        $this->assertFileEquals(
            $plugin->getBuilder()->buildPath . 'views/index.phtml',
            'phar://build.phar/views/index.phtml'
        );
    }

    public function testExecuteStub(): void
    {
        $this->checkReadonly();

        $content = <<<'STUB'
            <?php
            Phar::mapPhar();
            __HALT_COMPILER(); ?>
            STUB;

        $plugin = $this->getPlugin(['stub' => 'stub.php']);

        file_put_contents($plugin->getBuilder()->buildPath . 'stub.php', $content);

        $this->assertTrue($plugin->execute());

        $this->assertFileExists($plugin->getBuilder()->buildPath . 'build.phar');
        $phar = new PHPPhar($plugin->getBuilder()->buildPath . 'build.phar');
        $this->assertSame($content, trim($phar->getStub())); // + trim because PHP adds newline char
    }

    public function testExecuteUnknownDirectory(): void
    {
        $this->checkReadonly();

        $directory = $this->buildTemp();
        $this->directories[] = $directory;

        $plugin = $this->getPlugin(['directory' => $directory]);

        $this->assertFalse($plugin->execute());
    }
}
