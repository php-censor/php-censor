<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Worker;

use Override;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Worker\ProjectLock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

use function bin2hex;
use function file_put_contents;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function var_export;

/**
 * @internal
 */
class ProjectLockTest extends TestCase
{
    private string $directory;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/php-censor-locks-' . bin2hex(random_bytes(6));
    }

    #[Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /**
     * Runs a worker which locks the project 1, then runs the given code.
     */
    private function createLockingProcess(string $code): Process
    {
        return new Process([\PHP_BINARY, '-r', sprintf(
            'require %s; $lock = new PHPCensor\Worker\ProjectLock(%s); $lock->acquire(1) || exit(1); %s',
            var_export(ROOT_DIR . 'vendor/autoload.php', true),
            var_export($this->directory, true),
            $code
        )]);
    }

    public function testSameProjectCannotBeLockedTwice(): void
    {
        $first = new ProjectLock($this->directory);
        $second = new ProjectLock($this->directory);

        $this->assertTrue($first->acquire(1));
        $this->assertFalse($second->acquire(1));
    }

    public function testAnotherProjectCanBeLocked(): void
    {
        $first = new ProjectLock($this->directory);
        $second = new ProjectLock($this->directory);

        $this->assertTrue($first->acquire(1));
        $this->assertTrue($second->acquire(2));
    }

    public function testReleasedProjectCanBeLockedAgain(): void
    {
        $first = new ProjectLock($this->directory);
        $second = new ProjectLock($this->directory);

        $first->acquire(1);
        $first->release();

        $this->assertTrue($second->acquire(1));
    }

    public function testLockIsReleasedWhenTheWorkerIsKilled(): void
    {
        $lock = new ProjectLock($this->directory);

        $worker = $this->createLockingProcess('echo "locked"; sleep(30);');
        $worker->start();
        $worker->waitUntil(static fn (string $type, string $output): bool => 'locked' === $output);

        $this->assertFalse($lock->acquire(1));

        $worker->stop(0);

        $this->assertTrue($lock->acquire(1));
    }

    public function testLockIsNotInheritedByTheCommandsOfTheBuild(): void
    {
        // A command that survives a killed worker must not keep the project locked.
        $worker = $this->createLockingProcess(
            '$null = ["file", "/dev/null", "r+"];'
            . ' $command = proc_open(["sleep", "5"], [$null, $null, $null], $pipes);'
            . ' echo "locked"; posix_kill(getmypid(), 9);'
        );

        try {
            $worker->run();
        } catch (ProcessSignaledException) {
        }

        $this->assertSame('locked', $worker->getOutput());
        $this->assertTrue(new ProjectLock($this->directory)->acquire(1));
    }

    public function testUnusableDirectoryIsReported(): void
    {
        file_put_contents($this->directory, '');

        $this->expectException(RuntimeException::class);

        new ProjectLock($this->directory)->acquire(1);
    }
}
