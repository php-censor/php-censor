<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use Exception;
use Override;
use PHPCensor\Environment\EnvLoader;
use PHPCensor\Helper\CommandExecutor;
use PHPCensor\Logging\BuildLogger;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

use function array_combine;
use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function file_put_contents;
use function getenv;
use function in_array;
use function mkdir;
use function putenv;
use function rmdir;
use function sort;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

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
