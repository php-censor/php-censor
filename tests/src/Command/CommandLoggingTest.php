<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Command;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPCensor\Command\InstallCommand;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\ParameterBag;
use PHPCensor\DatabaseManager;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Covers how the console log handler is wired up, in particular that it does not depend on a
 * database that may not exist yet ("php-censor:install" runs before the schema is created).
 *
 * @internal
 */
class CommandLoggingTest extends TestCase
{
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

    private function createLogger(): Logger
    {
        $logger = new Logger('php-censor');
        $logger->pushHandler(new TestHandler());

        return $logger;
    }

    /**
     * @param string[] $requestedStores
     */
    private function runCommand(
        ConfigurationInterface $configuration,
        Logger $logger,
        array &$requestedStores,
    ): void {
        $databaseManager = $this->createStub(DatabaseManager::class);
        $storeRegistryForSecrets = $this->createStub(StoreRegistry::class);

        $storeRegistry = $this->createStub(StoreRegistry::class);
        $storeRegistry
            ->method('get')
            ->willReturnCallback(
                static function (string $name) use (
                    &$requestedStores,
                    $databaseManager,
                    $storeRegistryForSecrets,
                ): SecretStore {
                    $requestedStores[] = $name;

                    return new SecretStore($databaseManager, $storeRegistryForSecrets);
                }
            )
        ;

        $command = new InstallCommand($configuration, $databaseManager, $storeRegistry, $logger, 'test:command');

        $output = $this->createStub(OutputInterface::class);
        $output->method('isQuiet')->willReturn(false);
        $output->method('isDebug')->willReturn(false);
        $output->method('isVeryVerbose')->willReturn(false);
        $output->method('isVerbose')->willReturn(false);

        new ReflectionMethod($command, 'configureLogging')->invoke($command, $output);
    }

    public function testSecretStoreIsUsedWhenADatabaseIsConfigured(): void
    {
        $requestedStores = [];
        $this->runCommand(
            $this->createConfiguration(['php-censor' => ['database' => ['name' => 'php_censor']]]),
            $this->createLogger(),
            $requestedStores,
        );

        $this->assertSame(['Secret'], $requestedStores);
    }

    public function testSecretStoreIsNotUsedWithoutDatabaseSettings(): void
    {
        $requestedStores = [];
        $this->runCommand($this->createConfiguration(), $this->createLogger(), $requestedStores);

        $this->assertSame([], $requestedStores);
    }
}
