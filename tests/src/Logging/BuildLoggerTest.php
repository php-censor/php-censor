<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Logging;

use Exception;
use Monolog\Level;
use Monolog\Logger;
use Override;
use PHPCensor\Logging\BuildDBLogHandler;
use PHPCensor\Logging\BuildLogger;
use PHPCensor\Model\Build;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\SecretStore;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * @internal
 */
class BuildLoggerTest extends TestCase
{
    use ProphecyTrait;

    private BuildLogger $testedBuildLogger;
    private $logger;
    private $build;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = $this->prophesize(LoggerInterface::class);
        $this->build = $this->prophesize(Build::class);

        $this->testedBuildLogger = new BuildLogger(
            $this->logger->reveal(),
            $this->build->reveal()
        );
    }

    public function testLogCallsWrappedLogger(): void
    {
        $level = LogLevel::NOTICE;
        $message = 'Testing';
        $contextIn = [];

        $this->logger
            ->log($level, $message, Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->log($message, $level, $contextIn);
    }

    public function testLogCallsWrappedLoggerForEachMessage(): void
    {
        $level = LogLevel::NOTICE;
        $message = ['One', 'Two', 'Three'];
        $contextIn = [];

        $this->logger
            ->log($level, 'One', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->logger
            ->log($level, 'Two', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->logger
            ->log($level, 'Three', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->log($message, $level, $contextIn);
    }

    public function testLogFailureAddsExceptionContext(): void
    {
        $message = 'Testing';

        $exception = new Exception('Expected Exception');

        $this->logger
            ->log(
                Argument::type('string'),
                Argument::type('string'),
                Argument::withEntry('exception', $exception)
            )
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->logFailure($message, $exception);
    }

    public function testFlushFlushesBuildDBLogHandler(): void
    {
        $secretStore = $this->createStub(SecretStore::class);
        $secretStore->method('getAll')->willReturn(['items' => [], 'count' => 0]);

        $build = $this->createStub(Build::class);
        $build->method('getId')->willReturn(1);
        $build->method('getLog')->willReturn('');
        $build->method('getBuildPath')->willReturn('/tmp/build/');

        $buildStore = $this->createMock(BuildStore::class);
        $buildStore
            ->expects($this->exactly(2))
            ->method('save')
            ->with($build)
            ->willReturn($build)
        ;

        $handler = new BuildDBLogHandler($secretStore, $buildStore, $build, Level::Debug);
        $logger = new Logger('php-censor', [$handler]);
        $buildLogger = new BuildLogger($logger, $build);

        $buildLogger->log('First');
        $buildLogger->log('Second');
        $buildLogger->flush();
        $buildLogger->flush();
    }

    public function testLogMasksRegisteredValues(): void
    {
        $this->logger
            ->log(LogLevel::INFO, 'Shell command: deploy --token=***', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->addMask('s3cr3t');
        $this->testedBuildLogger->log('Shell command: deploy --token=s3cr3t');
    }

    public function testLogMasksEveryMessageOfAnArray(): void
    {
        $this->logger
            ->log(LogLevel::INFO, 'One ***', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->logger
            ->log(LogLevel::INFO, '*** Two', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->addMask('s3cr3t');
        $this->testedBuildLogger->log(['One s3cr3t', 's3cr3t Two']);
    }

    public function testLogFailureIsMasked(): void
    {
        $this->logger
            ->log(LogLevel::INFO, "\033[0;31mFailed with ***\033[0m", Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->addMask('s3cr3t');
        $this->testedBuildLogger->logFailure('Failed with s3cr3t');
    }

    public function testLongerMaskIsReplacedBeforeTheShorterOneItContains(): void
    {
        $this->logger
            ->log(LogLevel::INFO, 'token=***', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->addMask('pass');
        $this->testedBuildLogger->addMask('password-pass');
        $this->testedBuildLogger->log('token=password-pass');
    }

    public function testEmptyMaskIsIgnored(): void
    {
        $this->logger
            ->log(LogLevel::INFO, 'Testing', Argument::type('array'))
            ->shouldBeCalledTimes(1)
        ;

        $this->testedBuildLogger->addMask('');
        $this->testedBuildLogger->log('Testing');
    }
}
