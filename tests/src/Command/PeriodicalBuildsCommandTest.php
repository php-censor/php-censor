<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Command;

use Monolog\Logger;
use Override;
use PHPCensor\Command\PeriodicalBuildsCommand;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Service\BuildService;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
class PeriodicalBuildsCommandTest extends TestCase
{
    private Application $application;
    /**
     * @var ConfigurationInterface&Stub
     */
    private Stub $configuration;
    private DatabaseManager $databaseManager;
    private StoreRegistry $storeRegistry;
    private Logger $logger;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createStub(ConfigurationInterface::class);
        $this->databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$this->databaseManager])
            ->getStub()
        ;

        $this->logger = $this->getStubBuilder(Logger::class)
            ->setConstructorArgs(['logger'])
            ->getStub()
        ;

        $this->application = new Application();
    }

    public function testExecuteCreatesPeriodicalBuilds(): void
    {
        $buildService = $this->createMock(BuildService::class);
        $buildService
            ->expects($this->once())
            ->method('createPeriodicalBuilds')
            ->with($this->isInstanceOf(LoggerInterface::class))
        ;

        $command = new PeriodicalBuildsCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $this->logger, $buildService);
        $this->application->addCommand($command);
        $command = $this->application->find('php-censor:periodical-builds');

        $commandTester = new CommandTester($command);

        $this->assertSame(0, $commandTester->execute([]));
    }
}
