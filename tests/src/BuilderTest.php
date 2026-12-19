<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Configuration;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\BuildInterpolator;
use PHPCensor\Helper\CommandExecutor;
use PHPCensor\Logging\BuildLogger;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Model\Secret;
use PHPCensor\Store\BuildErrorWriter;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

use function chdir;
use function getcwd;
use function sys_get_temp_dir;

class TestBuilder extends Builder
{
    public function getCommandExecutor(): CommandExecutor
    {
        return $this->commandExecutor;
    }

    public function setInterpolator(BuildInterpolator $interpolator): void
    {
        $this->interpolator = $interpolator;
    }
}

/**
 * @internal
 */
class BuilderTest extends TestCase
{
    private Configuration $configuration;
    private DatabaseManager $databaseManager;
    private StoreRegistry $storeRegistry;
    private Build $build;
    private BuildLogger $buildLogger;
    private Builder $builder;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = new Configuration('');

        $this->databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;

        $this->storeRegistry = new StoreRegistry($this->databaseManager);

        $project = $this
            ->getStubBuilder(Project::class)
            ->setConstructorArgs([$this->storeRegistry])
            ->getStub()
        ;

        $this->build = $this
            ->getStubBuilder(Build::class)
            ->setConstructorArgs([$this->storeRegistry])
            ->getStub()
        ;

        $this->build
            ->method('getId')
            ->willReturn(10)
        ;

        $this->build
            ->method('getProjectId')
            ->willReturn(20)
        ;

        $this->build
            ->method('getBranch')
            ->willReturn('master')
        ;

        $this->build
            ->method('getProject')
            ->willReturn($project)
        ;

        $this->build
            ->method('getBuildPath')
            ->willReturn(sys_get_temp_dir())
        ;

        $logger = $this->getStubBuilder(Logger::class)
            ->setConstructorArgs(['Test'])
            ->getStub()
        ;

        $this->buildLogger = $this->getStubBuilder(BuildLogger::class)
            ->setConstructorArgs([$logger, $this->build])
            ->getStub()
        ;

        $this->builder = $this->createBuilder($this->buildLogger);
    }

    private function createBuilder(BuildLogger $buildLogger): Builder
    {
        return $this->getStubBuilder(TestBuilder::class)
            ->setConstructorArgs([
                $this->configuration,
                $this->databaseManager,
                $this->storeRegistry,
                $this->build,
                $buildLogger,
            ])
            ->onlyMethods(['executeCommand'])
            ->getStub()
        ;
    }

    public function testConstruct(): void
    {
        $this->assertInstanceOf(Builder::class, $this->builder);
    }

    public function testGetBuildLogger(): void
    {
        $this->assertInstanceOf(BuildLogger::class, $this->builder->getBuildLogger());
    }

    public function testGetConfiguration(): void
    {
        $this->assertInstanceOf(ConfigurationInterface::class, $this->builder->getConfiguration());
        $this->assertInstanceOf(Configuration::class, $this->builder->getConfiguration());
    }

    public function testGetCurrentStage(): void
    {
        $currentDirectory = getcwd();

        try {
            $this->assertNull($this->builder->getCurrentStage());

            $this->builder->execute();

            $this->assertSame(Build::STAGE_COMPLETE, $this->builder->getCurrentStage());
        } finally {
            chdir($currentDirectory);
        }
    }

    public function testGetBuildErrorWriter(): void
    {
        $this->assertInstanceOf(BuildErrorWriter::class, $this->builder->getBuildErrorWriter());
    }

    public function testLogExecOutput(): void
    {
        $this->assertTrue($this->builder->getCommandExecutor()->logExecOutput);

        $this->builder->logExecOutput();
        $this->assertTrue($this->builder->getCommandExecutor()->logExecOutput);

        $this->builder->logExecOutput(true);
        $this->assertTrue($this->builder->getCommandExecutor()->logExecOutput);

        $this->builder->logExecOutput(false);
        $this->assertFalse($this->builder->getCommandExecutor()->logExecOutput);
    }

    public function testGetConfig(): void
    {
        $this->assertSame([], $this->builder->getConfig());
        $this->assertNull($this->builder->getConfig('test'));

        $this->builder->setConfig(['test' => 'test-value']);

        $this->assertSame(['test' => 'test-value'], $this->builder->getConfig());
        $this->assertSame('test-value', $this->builder->getConfig('test'));
    }

    public function testLogDebug(): void
    {
        $buildLogger = $this->createMock(BuildLogger::class);
        $buildLogger
            ->expects($this->once())
            ->method('logDebug')
            ->with('Debug message')
        ;

        $this->createBuilder($buildLogger)->logDebug('Debug message');
    }

    public function testLogSuccess(): void
    {
        $buildLogger = $this->createMock(BuildLogger::class);
        $buildLogger
            ->expects($this->once())
            ->method('logSuccess')
            ->with('Success message')
        ;

        $this->createBuilder($buildLogger)->logSuccess('Success message');
    }

    public function testLogWarning(): void
    {
        $buildLogger = $this->createMock(BuildLogger::class);
        $buildLogger
            ->expects($this->once())
            ->method('logWarning')
            ->with('Warning message')
        ;

        $this->createBuilder($buildLogger)->logWarning('Warning message');
    }

    public function testLogFailure(): void
    {
        $buildLogger = $this->createMock(BuildLogger::class);
        $buildLogger
            ->expects($this->once())
            ->method('logFailure')
            ->with('Failure message', null)
        ;

        $this->createBuilder($buildLogger)->logFailure('Failure message');
    }

    public function testLog(): void
    {
        $buildLogger = $this->createMock(BuildLogger::class);
        $buildLogger
            ->expects($this->once())
            ->method('log')
            ->with('Log message', LogLevel::INFO, [])
        ;

        $this->createBuilder($buildLogger)->log('Log message');
    }

    public function testInterpolatedSecretValuesAreMaskedInTheBuildLog(): void
    {
        $secret = new Secret($this->storeRegistry);
        $secret->setName('token');
        $secret->setValue('s3cr3t');

        $secretStore = $this->createStub(SecretStore::class);
        $secretStore->method('getByNames')->willReturn(['token' => $secret]);

        $handler = new TestHandler();
        $buildLogger = new BuildLogger(new Logger('Test', [$handler]), $this->build);

        $builder = $this->createBuilder($buildLogger);
        $builder->setInterpolator(new BuildInterpolator($this->createStub(EnvironmentStore::class), $secretStore));

        $command = $builder->interpolate('deploy --token=%SECRET:token%', true);
        $builder->log('Shell command: ' . $command);

        $this->assertSame('deploy --token=s3cr3t', $command);
        $this->assertTrue($handler->hasInfoThatContains('Shell command: deploy --token=***'));
        $this->assertFalse($handler->hasInfoThatContains('s3cr3t'));
    }
}
