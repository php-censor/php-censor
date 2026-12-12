<?php

declare(strict_types=1);

namespace PHPCensor\Console;

use Exception;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Override;
use Phinx\Config\Config as PhinxConfig;
use Phinx\Console\Command\Create;
use Phinx\Console\Command\Migrate;
use Phinx\Console\Command\Rollback;
use Phinx\Console\Command\Status;
use PHPCensor\BuildFactory;
use PHPCensor\Command\AddSecretCommand;
use PHPCensor\Command\CheckLocalizationsCommand;
use PHPCensor\Command\CreateAdminCommand;
use PHPCensor\Command\CreateBuildCommand;
use PHPCensor\Command\InstallCommand;
use PHPCensor\Command\RebuildQueueCommand;
use PHPCensor\Command\RemoveOldBuildsCommand;
use PHPCensor\Command\WorkerCommand;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\DatabaseManager;
use PHPCensor\Logging\AnsiFormatter;
use PHPCensor\Logging\Handler;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\ProjectStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use Symfony\Component\Console\Application as BaseApplication;

use function array_key_exists;
use function file_get_contents;
use function sprintf;
use function trim;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Application extends BaseApplication
{
    private const string LOGO = <<<'LOGO'
            ____  __  ______    ______
           / __ \/ / / / __ \  / ____/__  ____  _________  _____
          / /_/ / /_/ / /_/ / / /   / _ \/ __ \/ ___/ __ \/ ___/
         / ____/ __  / ____/ / /___/  __/ / / (__  ) /_/ / /
        /_/   /_/ /_/_/      \____/\___/_/ /_/____/\____/_/


        LOGO;

    /**
     * @throws Exception
     */
    protected function initLogger(ConfigurationInterface $applicationConfig): Logger
    {
        $rotate = (bool) $applicationConfig->get('php-censor.log.rotate', false);
        $maxFiles = (int) $applicationConfig->get('php-censor.log.max_files', 0);

        /** @var HandlerInterface[] $loggerHandlers */
        $loggerHandlers = [];
        if ($rotate) {
            $loggerHandlers[] = new RotatingFileHandler(RUNTIME_DIR . 'console.log', $maxFiles, Level::Debug);
        } else {
            $loggerHandlers[] = new StreamHandler(RUNTIME_DIR . 'console.log', Level::Debug);
        }

        $loggerHandlers[0]->setFormatter(new AnsiFormatter());

        $logger = new Logger('php-censor', $loggerHandlers);
        Handler::register($logger);

        return $logger;
    }

    public function __construct(
        private readonly ConfigurationInterface $configuration,
        private readonly DatabaseManager $databaseManager,
        private readonly StoreRegistry $storeRegistry,
        string $name = 'PHP Censor',
        string $version = 'UNKNOWN',
    ) {
        $version = trim(file_get_contents(ROOT_DIR . 'VERSION.md'));
        $version = !empty($version) ? $version : '0.0.0 (UNKNOWN)';

        parent::__construct($name, $version);

        $oldDatabaseSettings = $this->configuration->get('b8.database', []);
        $databaseSettings = $this->configuration->get('php-censor.database', []);
        if ($oldDatabaseSettings && !$databaseSettings) {
            throw new InvalidArgumentException('Missing database settings in application config "config.yml" (Section: "php-censor.database")');
        }

        $phinxSettings = [];
        if ($databaseSettings) {
            $phinxSettings = [
                'paths' => [
                    'migrations' => ROOT_DIR . 'src/Migrations',
                ],
                // Keep the Phinx 0.12 schema defaults the existing migrations were written for
                // (signed primary keys matching the signed foreign key columns, NOT NULL columns by default).
                'feature_flags' => [
                    'unsigned_primary_keys' => false,
                    'column_null_default' => false,
                ],
                'environments' => [
                    'default_migration_table' => 'migrations',
                    'default_environment' => 'php-censor',
                    'php-censor' => [
                        'adapter' => $databaseSettings['type'],
                        'host' => $databaseSettings['servers']['write'][0]['host'],
                        'name' => $databaseSettings['name'],
                        'user' => $databaseSettings['username'],
                        'pass' => $databaseSettings['password'],
                    ],
                ],
            ];
        }

        if (!empty($databaseSettings['port'])) {
            $phinxSettings['environments']['php-censor']['port'] =
                (int) $databaseSettings['port'];
        }

        if (!empty($databaseSettings['servers']['write'][0]['port'])) {
            $phinxSettings['environments']['php-censor']['port'] =
                (int) $databaseSettings['servers']['write'][0]['port'];
        }

        if (!empty($databaseSettings['type'])
            && 'pgsql' === $databaseSettings['type']
        ) {
            if (!array_key_exists('pgsql-sslmode', $databaseSettings['servers']['write'][0])) {
                $databaseSettings['servers']['write'][0]['pgsql-sslmode'] = 'prefer';
            }

            $phinxSettings['environments']['php-censor']['host'] .=
                ';sslmode=' . $databaseSettings['servers']['write'][0]['pgsql-sslmode'];
        }

        $phinxConfig = new PhinxConfig($phinxSettings);

        $this->addCommand(
            new Create()
                ->setConfig($phinxConfig)
                ->setName('php-censor-migrations:create')
        );
        $this->addCommand(
            new Migrate()
                ->setConfig($phinxConfig)
                ->setName('php-censor-migrations:migrate')
        );
        $this->addCommand(
            new Rollback()
                ->setConfig($phinxConfig)
                ->setName('php-censor-migrations:rollback')
        );
        $this->addCommand(
            new Status()
                ->setConfig($phinxConfig)
                ->setName('php-censor-migrations:status')
        );

        /** @var UserStore $userStore */
        $userStore = $this->storeRegistry->get('User');

        /** @var ProjectStore $projectStore */
        $projectStore = $this->storeRegistry->get('Project');

        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');

        /** @var SecretStore $secretStore */
        $secretStore = $this->storeRegistry->get('Secret');

        $buildFactory = new BuildFactory(
            $this->configuration,
            $this->storeRegistry
        );

        $buildService = new BuildService(
            $this->configuration,
            $this->storeRegistry,
            $buildFactory,
            $buildStore,
            $projectStore
        );

        $logger = $this->initLogger($this->configuration);

        $this->addCommand(new InstallCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger));
        $this->addCommand(new CreateAdminCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger, $userStore));
        $this->addCommand(new CreateBuildCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger, $projectStore, $buildService));
        $this->addCommand(new RemoveOldBuildsCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger, $projectStore, $buildService));
        $this->addCommand(new WorkerCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger, $buildService, $buildFactory));
        $this->addCommand(new RebuildQueueCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger));
        $this->addCommand(new CheckLocalizationsCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger));
        $this->addCommand(new AddSecretCommand($this->configuration, $this->databaseManager, $this->storeRegistry, $logger, $secretStore));
    }

    #[Override]
    public function getHelp(): string
    {
        return self::LOGO . parent::getHelp();
    }

    /**
     * Returns the long version of the application.
     *
     * @return string The long application version
     */
    #[Override]
    public function getLongVersion(): string
    {
        return sprintf('<info>%s</info> v%s', $this->getName(), $this->getVersion());
    }
}
