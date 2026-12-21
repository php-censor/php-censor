<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Command;

use Override;
use Phinx\Console\Command\Migrate;
use PHPCensor\Command\InstallCommand;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\ParameterBag;
use PHPCensor\Console\Application;
use PHPCensor\DatabaseManager;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function restore_error_handler;
use function restore_exception_handler;

/**
 * @internal
 */
class InstallCommandTest extends TestCase
{
    #[Override]
    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();

        parent::tearDown();
    }

    private function createConfiguration(array $parameters = []): ConfigurationInterface
    {
        return new class($parameters) extends ParameterBag implements ConfigurationInterface {
            #[Override]
            public function load(): void
            {
            }

            public function setParameters(array $parameters): void
            {
                $this->parameters = $parameters;
            }
        };
    }

    private function createFakeMigrateCommand(int $returnCode): Migrate
    {
        $command = new class($returnCode) extends Migrate {
            public function __construct(private readonly int $returnCode)
            {
                parent::__construct();
            }

            #[Override]
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $output->writeln('Migrated ' . $this->getConfig()->getEnvironment('php-censor')['name']);

                return $this->returnCode;
            }
        };
        $command->setName('php-censor-migrations:migrate');

        return $command;
    }

    public function testSetupDatabaseReturnsTrueOnZeroExitCodeAndUsesReloadedConfig(): void
    {
        $configuration = $this->createConfiguration();
        $databaseManager = new DatabaseManager($configuration);
        $storeRegistry = new StoreRegistry($databaseManager);
        $application = new Application($configuration, $databaseManager, $storeRegistry);

        $migrateCommand = $this->createFakeMigrateCommand(0);
        $application->addCommand($migrateCommand);

        $configuration->setParameters([
            'php-censor' => [
                'database' => [
                    'type' => 'mysql',
                    'name' => 'installed_db',
                    'username' => 'user',
                    'password' => 'pass',
                    'servers' => [
                        'write' => [
                            [
                                'host' => '127.0.0.1',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        /** @var InstallCommand $installCommand */
        $installCommand = $application->find('php-censor:install');
        $setupDatabase = new ReflectionMethod($installCommand, 'setupDatabase');
        $output = new BufferedOutput();

        $result = $setupDatabase->invoke($installCommand, $output);

        $this->assertTrue($result);
        $this->assertTrue($migrateCommand->hasConfig());
        $this->assertStringContainsString('Migrated installed_db', $output->fetch());
    }

    public function testSetupDatabaseReturnsFalseOnNonZeroExitCode(): void
    {
        $configuration = $this->createConfiguration([
            'php-censor' => [
                'database' => [
                    'type' => 'mysql',
                    'name' => 'installed_db',
                    'username' => 'user',
                    'password' => 'pass',
                    'servers' => [
                        'write' => [
                            [
                                'host' => '127.0.0.1',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $databaseManager = new DatabaseManager($configuration);
        $storeRegistry = new StoreRegistry($databaseManager);
        $application = new Application($configuration, $databaseManager, $storeRegistry);

        $migrateCommand = $this->createFakeMigrateCommand(1);
        $application->addCommand($migrateCommand);

        /** @var InstallCommand $installCommand */
        $installCommand = $application->find('php-censor:install');
        $setupDatabase = new ReflectionMethod($installCommand, 'setupDatabase');
        $output = new BufferedOutput();

        $result = $setupDatabase->invoke($installCommand, $output);

        $this->assertFalse($result);
    }

    public function testSetupDatabaseReturnsFalseWhenDatabaseSettingsMissing(): void
    {
        $configuration = $this->createConfiguration();
        $databaseManager = new DatabaseManager($configuration);
        $storeRegistry = new StoreRegistry($databaseManager);
        $application = new Application($configuration, $databaseManager, $storeRegistry);

        /** @var InstallCommand $installCommand */
        $installCommand = $application->find('php-censor:install');
        $setupDatabase = new ReflectionMethod($installCommand, 'setupDatabase');
        $output = new BufferedOutput();

        $result = $setupDatabase->invoke($installCommand, $output);

        $this->assertFalse($result);
        $this->assertStringContainsString('Missing database settings in application config "config.yml"', $output->fetch());
    }

    public function testGetConfigInformationStoresAlternativePhpPathAndKeepsUrl(): void
    {
        $configuration = $this->createConfiguration();
        $databaseManager = new DatabaseManager($configuration);
        $storeRegistry = new StoreRegistry($databaseManager);
        $application = new Application($configuration, $databaseManager, $storeRegistry);

        /** @var InstallCommand $installCommand */
        $installCommand = $application->find('php-censor:install');
        $input = new ArrayInput(
            [
                '--url' => 'http://php-censor.example',
                '--queue-host' => 'localhost',
                '--queue-name' => 'php-censor',
            ],
            $installCommand->getDefinition()
        );
        $input->setInteractive(false);

        $getConfigInformation = new ReflectionMethod($installCommand, 'getConfigInformation');
        $config = $getConfigInformation->invoke($installCommand, $input, new BufferedOutput());

        $this->assertSame('php', $config['php']);
        $this->assertSame('http://php-censor.example', $config['url']);
    }
}
