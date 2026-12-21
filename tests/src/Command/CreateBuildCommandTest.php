<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Command;

use Monolog\Logger;
use Override;
use PHPCensor\Command\CreateBuildCommand;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\ProjectStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

use function array_shift;
use function array_slice;

/**
 * @internal
 */
class CreateBuildCommandTest extends TestCase
{
    private CreateBuildCommand $command;
    private Application $application;
    /**
     * @var ConfigurationInterface&Stub
     */
    private Stub $configuration;
    private DatabaseManager $databaseManager;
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
        $storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$this->databaseManager])
            ->getStub()
        ;

        $this->logger = $this->getStubBuilder(Logger::class)
            ->setConstructorArgs(['logger'])
            ->getStub()
        ;
        $project = $this
            ->getStubBuilder(Project::class)
            ->setConstructorArgs([$storeRegistry])
            ->getStub()
        ;

        $projectStore = $this
            ->getStubBuilder(ProjectStore::class)
            ->setConstructorArgs([$this->databaseManager, $storeRegistry])
            ->getStub()
        ;
        $projectStore->method('getById')
            ->willReturnMap([
                [1, 'read', $project],
                [2, 'read', null],
            ])
        ;

        $buildService = $this->createStub(BuildService::class);

        $expectedCalls = [
            [$project, null, '', null, null, null],
            [$project, null, '92c8c6e', null, null, null],
            [$project, null, '', 'master', null, null],
        ];
        $buildService->method('createBuild')
            ->willReturnCallback(function (...$arguments) use (&$expectedCalls): Build {
                self::assertSame(array_shift($expectedCalls), array_slice($arguments, 0, 6));

                return $this->createStub(Build::class);
            })
        ;

        $this->command = new CreateBuildCommand($this->configuration, $this->databaseManager, $storeRegistry, $this->logger, $projectStore, $buildService);

        $this->application = new Application();
    }

    protected function getCommandTester(): CommandTester
    {
        $this->application->addCommand($this->command);
        $command = $this->application->find('php-censor:create-build');

        return new CommandTester($command);
    }

    public function testExecute(): void
    {
        $commandTester = $this->getCommandTester();

        $this->assertSame(0, $commandTester->execute(['project-id' => 1]));
        $this->assertSame(0, $commandTester->execute(['project-id' => 1, '--commit' => '92c8c6e']));
        $this->assertSame(0, $commandTester->execute(['project-id' => 1, '--branch' => 'master']));
    }

    public function testExecuteWithoutCommitCreatesBuild(): void
    {
        $commandTester = $this->getCommandTester();

        $exitCode = $commandTester->execute(['project-id' => 1]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Build Created', $commandTester->getDisplay());
    }

    public function testExecuteWithUnknownProjectId(): void
    {
        self::expectException(InvalidArgumentException::class);

        $commandTester = $this->getCommandTester();
        $commandTester->execute(['project-id' => 2]);
    }
}
