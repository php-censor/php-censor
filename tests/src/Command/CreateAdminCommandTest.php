<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Command;

use Monolog\Logger;
use Override;
use PHPCensor\Command\CreateAdminCommand;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversNothing]
class CreateAdminCommandTest extends TestCase
{
    private CreateAdminCommand $command;
    private Application $application;
    private QuestionHelper $helper;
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
        $userStore = $this
            ->getStubBuilder(UserStore::class)
            ->setConstructorArgs([$this->databaseManager, $storeRegistry])
            ->getStub()
        ;

        $this->command = new CreateAdminCommand($this->configuration, $this->databaseManager, $storeRegistry, $this->logger, $userStore);

        $this->helper = $this
            ->getStubBuilder(QuestionHelper::class)
            ->onlyMethods(['ask'])
            ->getStub()
        ;

        $this->application = new Application();
    }

    protected function getCommandTester(): CommandTester
    {
        $this->application->getHelperSet()->set($this->helper, 'question');
        $this->application->addCommand($this->command);

        return new CommandTester($this->command);
    }

    public function testExecute(): void
    {
        $this->helper->method('ask')->willReturn('test@example.com');
        $this->helper->method('ask')->willReturn('A name');
        $this->helper->method('ask')->willReturn('foobar123');

        $commandTester = $this->getCommandTester();
        $commandTester->execute([]);

        $this->assertSame('User account created!' . \PHP_EOL, $commandTester->getDisplay());
    }
}
