<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use Exception;
use Override;
use PHPCensor\Helper\CommandExecutor;
use PHPCensor\Logging\BuildLogger;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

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
