<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Console;

use Override;
use Phinx\Console\Command\AbstractCommand as PhinxAbstractCommand;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\Common\ParameterBag;
use PHPCensor\Console\Application;
use PHPCensor\DatabaseManager;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function restore_error_handler;
use function restore_exception_handler;

/**
 * @internal
 */
class ApplicationTest extends TestCase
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

    private function createApplication(ConfigurationInterface $configuration): Application
    {
        $databaseManager = new DatabaseManager($configuration);
        $storeRegistry = new StoreRegistry($databaseManager);

        return new Application($configuration, $databaseManager, $storeRegistry);
    }

    public function testConstructWithoutDatabaseSettings(): void
    {
        $application = $this->createApplication($this->createConfiguration());

        $this->assertTrue($application->has('php-censor:install'));

        foreach ([
            'php-censor-migrations:create',
            'php-censor-migrations:migrate',
            'php-censor-migrations:rollback',
            'php-censor-migrations:status',
        ] as $commandName) {
            $this->assertTrue($application->has($commandName));
            $command = $application->find($commandName);
            $this->assertInstanceOf(PhinxAbstractCommand::class, $command);
            $this->assertFalse($command->hasConfig());
        }
    }

    public function testCreatePhinxConfigThrowsWithoutDatabaseSettings(): void
    {
        $application = $this->createApplication($this->createConfiguration());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing database settings in application config "config.yml" (Section: "php-censor.database")');

        $application->createPhinxConfig();
    }

    public function testCreatePhinxConfigWithMysqlSettings(): void
    {
        $configuration = $this->createConfiguration([
            'php-censor' => [
                'database' => [
                    'type' => 'mysql',
                    'name' => 'php_censor',
                    'username' => 'root',
                    'password' => 'secret',
                    'servers' => [
                        'write' => [
                            [
                                'host' => '127.0.0.1',
                                'port' => 3306,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $application = $this->createApplication($configuration);
        $phinxConfig = $application->createPhinxConfig();
        $environment = $phinxConfig->getEnvironment('php-censor');

        $this->assertSame('mysql', $environment['adapter']);
        $this->assertSame('127.0.0.1', $environment['host']);
        $this->assertSame(3306, $environment['port']);
        $this->assertSame('php_censor', $environment['name']);
        $this->assertSame('root', $environment['user']);
        $this->assertSame('secret', $environment['pass']);
    }

    public function testCreatePhinxConfigWithPgsqlSettings(): void
    {
        $configuration = $this->createConfiguration([
            'php-censor' => [
                'database' => [
                    'type' => 'pgsql',
                    'name' => 'php_censor',
                    'username' => 'postgres',
                    'password' => 'secret',
                    'servers' => [
                        'write' => [
                            [
                                'host' => '127.0.0.1',
                                'port' => 5432,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $application = $this->createApplication($configuration);
        $phinxConfig = $application->createPhinxConfig();
        $environment = $phinxConfig->getEnvironment('php-censor');

        $this->assertSame('pgsql', $environment['adapter']);
        $this->assertSame('127.0.0.1;sslmode=prefer', $environment['host']);
        $this->assertSame(5432, $environment['port']);
    }

    public function testCreatePhinxConfigUsesReloadedConfiguration(): void
    {
        $configuration = $this->createConfiguration();
        $application = $this->createApplication($configuration);

        $configuration->setParameters([
            'php-censor' => [
                'database' => [
                    'type' => 'mysql',
                    'name' => 'php_censor_new',
                    'username' => 'user',
                    'password' => 'pass',
                    'servers' => [
                        'write' => [
                            [
                                'host' => 'db.local',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $phinxConfig = $application->createPhinxConfig();
        $environment = $phinxConfig->getEnvironment('php-censor');

        $this->assertSame('db.local', $environment['host']);
        $this->assertSame('php_censor_new', $environment['name']);
    }

    public function testRunMigrationCommandWithoutDatabaseSettingsThrows(): void
    {
        $application = $this->createApplication($this->createConfiguration());
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing database settings in application config "config.yml" (Section: "php-censor.database")');

        $application->run(
            new ArrayInput(['command' => 'php-censor-migrations:status']),
            new BufferedOutput()
        );
    }
}
