<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use Exception;
use Override;
use PHPCensor\Environment\EnvLoader;
use PHPCensor\Exception\BuildCancelledException;
use PHPCensor\Helper\CommandExecutor;
use PHPCensor\Logging\BuildLogger;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

use function array_combine;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function escapeshellarg;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function in_array;
use function microtime;
use function mkdir;
use function putenv;
use function rmdir;
use function sort;
use function sprintf;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function uniqid;
use function unlink;
use function usleep;

/**
 * @internal
 */
class CommandExecutorTest extends TestCase
{
    use ProphecyTrait;

    protected CommandExecutor $testedExecutor;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $buildLogger = $this->prophesize(BuildLogger::class);

        $class = CommandExecutor::class;
        $this->testedExecutor = new $class($buildLogger->reveal(), __DIR__);
    }

    public function testGetLastOutputReturnsOutputOfCommand(): void
    {
        $this->testedExecutor->executeCommand(['echo "%s"', 'Hello World']);
        $output = $this->testedExecutor->getLastOutput();

        $this->assertSame('Hello World', $output);
    }

    public function testGetLastOutputForgetsPreviousCommandOutput(): void
    {
        $this->testedExecutor->executeCommand(['echo "%s"', 'Hello World']);
        $this->testedExecutor->executeCommand(['echo "%s"', 'Hello Tester']);
        $output = $this->testedExecutor->getLastOutput();

        $this->assertSame('Hello Tester', $output);
    }

    public function testExecuteCommandReturnsTrueForValidCommands(): void
    {
        $returnValue = $this->testedExecutor->executeCommand(['echo "%s"', 'Hello World']);

        $this->assertTrue($returnValue);
    }

    public function testExecuteCommandReturnsFalseForInvalidCommands(): void
    {
        $returnValue = $this->testedExecutor->executeCommand(['eerfdcvcho "%s" > /dev/null 2>&1', 'Hello World']);

        $this->assertFalse($returnValue);
    }

    public function testCommandsDoNotInheritTheEnvFilesOfPhpCensor(): void
    {
        $directory = sys_get_temp_dir() . '/php-censor-env-' . uniqid();
        mkdir($directory);
        file_put_contents(
            $directory . '/.env',
            "PHPC_TEST_SECRET=secret\nPHPC_TEST_SYSTEM=file\nPHPC_TEST_PLUGIN=file\n"
        );

        $names = [
            'PHPC_TEST_SECRET',
            'PHPC_TEST_SYSTEM',
            'PHPC_TEST_PLUGIN',
            'APP_ENV',
            'APP_DEBUG',
            'SYMFONY_DOTENV_VARS',
            'SYMFONY_DOTENV_PATH',
        ];
        $env = $_ENV;
        $server = $_SERVER;
        $system = array_combine($names, array_map(getenv(...), $names));

        try {
            foreach ($names as $name) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            }
            putenv('PHPC_TEST_SYSTEM=system');

            EnvLoader::load($directory);
            $this->assertSame('secret', $_ENV['PHPC_TEST_SECRET']);
            $this->assertSame('prod', $_ENV['APP_ENV']);
            $this->assertArrayHasKey('SYMFONY_DOTENV_VARS', $_ENV);

            // As the "env" plugin does during a build:
            putenv('PHPC_TEST_PLUGIN=plugin');

            $this->testedExecutor->executeCommand(['env']);
            $lines = explode(\PHP_EOL, $this->testedExecutor->getLastOutput());
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
            foreach ($system as $name => $value) {
                putenv(false === $value ? $name : $name . '=' . $value);
            }
            unlink($directory . '/.env');
            rmdir($directory);
        }

        $inherited = array_values(array_filter(
            $lines,
            static fn (string $line): bool => in_array(explode('=', $line, 2)[0], $names, true)
        ));
        sort($inherited);

        $this->assertSame(['PHPC_TEST_PLUGIN=plugin', 'PHPC_TEST_SYSTEM=system'], $inherited);
    }

    public function testDefaultTimeouts(): void
    {
        $this->assertSame(86400, CommandExecutor::DEFAULT_TIMEOUT);
        $this->assertSame(600, CommandExecutor::DEFAULT_IDLE_TIMEOUT);
    }

    public function testExecuteCommandFailsWhenTheTimeoutIsExceeded(): void
    {
        $executor = $this->createExecutor(1, 600);

        try {
            $executor->executeCommand(['for i in 1 2 3 4 5 6; do echo busy; sleep 0.5; done']);
            $this->fail('The timeout must stop the command.');
        } catch (ProcessTimedOutException $e) {
            $this->assertTrue($e->isGeneralTimeout());
            $this->assertStringContainsString('exceeded the timeout of 1 seconds', $e->getMessage());
        }
    }

    public function testExecuteCommandFailsWhenTheIdleTimeoutIsExceeded(): void
    {
        $executor = $this->createExecutor(600, 1);

        try {
            $executor->executeCommand(['sleep 3']);
            $this->fail('The idle timeout must stop the command.');
        } catch (ProcessTimedOutException $e) {
            $this->assertTrue($e->isIdleTimeout());
            $this->assertStringContainsString('exceeded the timeout of 1 seconds', $e->getMessage());
        }
    }

    public function testExecuteCommandKeepsAChattyCommandAliveUnderTheIdleTimeout(): void
    {
        $executor = $this->createExecutor(600, 1);

        $returnValue = $executor->executeCommand(['for i in 1 2 3; do echo tick; sleep 0.5; done']);

        $this->assertTrue($returnValue);
    }

    public function testFindBinaryThrowsWhenNotFound(): void
    {
        self::expectException(Exception::class);

        $thisFileName = 'WorldWidePeace';
        $this->testedExecutor->findBinary($thisFileName);
    }

    public function testReplaceIllegalCharacters(): void
    {
        $this->assertSame(
            'start � end',
            $this->testedExecutor->replaceIllegalCharacters(
                "start \xf0\x9c\x83\x96 end"
            )
        );

        $this->assertSame(
            'start � end',
            $this->testedExecutor->replaceIllegalCharacters(
                "start \xF0\x9C\x83\x96 end"
            )
        );

        $this->assertSame(
            'start 123_X08�_X00�_Xa4�_5432 end',
            $this->testedExecutor->replaceIllegalCharacters(
                "start 123_X08\x08_X00\x00_Xa4\xa4_5432 end"
            )
        );
    }

    public function testCommandReceivesBuildEnvironment(): void
    {
        $executor = $this->createExecutor(60, 60);
        $executor->setProcessContext(42, 'worker-1');

        $this->assertTrue($executor->executeCommand(['echo "%s"', '$PHPCENSOR_BUILD_ID:$PHPCENSOR_WORKER_ID']));
        $this->assertSame('42:worker-1', $executor->getLastOutput());
    }

    public function testProcessGroupIdIsReportedAndCleared(): void
    {
        $executor = $this->createExecutor(60, 60);
        $pgids = [];
        $executor->setProcessGroupIdCallback(static function (?int $pgid) use (&$pgids): void {
            $pgids[] = $pgid;
        });

        $this->assertTrue($executor->executeCommand(['sleep 0.2']));
        $this->assertNotEmpty($pgids);
        $this->assertGreaterThan(0, $pgids[0]);
        $this->assertNull($pgids[count($pgids) - 1]);
    }

    public function testExecuteCommandStopsProcessWhenCancelled(): void
    {
        $executor = $this->createExecutor(60, 60);
        $calls = 0;
        $executor->setTickCallback(static function () use (&$calls): void {
            ++$calls;
            if ($calls >= 2) {
                throw new BuildCancelledException('cancelled');
            }
        });

        $startedAt = microtime(true);
        try {
            $executor->executeCommand(['sleep 30']);
            $this->fail('The cancellation exception must be thrown.');
        } catch (BuildCancelledException) {
            $this->assertLessThan(5, microtime(true) - $startedAt);
            $this->assertGreaterThanOrEqual(2, $calls);
        }
    }

    public function testCancellationKillsChildProcessesInTheProcessGroup(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'phpcensor-pgid-');
        $executor = $this->createExecutor(60, 60);
        $calls = 0;
        $executor->setTickCallback(static function () use (&$calls): void {
            ++$calls;
            if ($calls >= 2) {
                throw new BuildCancelledException('cancelled');
            }
        });

        $command = sprintf('sleep 30 & echo $! > %s; wait', escapeshellarg($pidFile));
        try {
            $executor->executeCommand(['%s', $command]);
            $this->fail('The cancellation exception must be thrown.');
        } catch (BuildCancelledException) {
        }

        $pid = (int) trim((string) @file_get_contents($pidFile));
        @unlink($pidFile);
        $this->assertGreaterThan(0, $pid);

        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline && $this->isAliveProcess($pid)) {
            usleep(100000);
        }

        $this->assertFalse($this->isAliveProcess($pid), 'The child process must be killed with the process group.');
    }

    private function isAliveProcess(int $pid): bool
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (false === $stat) {
            return false;
        }

        $position = strrpos($stat, ')');
        $state = false !== $position ? substr($stat, $position + 2, 1) : '';

        return 'Z' !== $state;
    }

    private function createExecutor(int $timeout, int $idleTimeout): CommandExecutor
    {
        return new CommandExecutor(
            $this->prophesize(BuildLogger::class)->reveal(),
            __DIR__,
            false,
            $timeout,
            $idleTimeout,
        );
    }
}
