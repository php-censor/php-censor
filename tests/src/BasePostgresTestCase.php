<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Override;
use PDO;
use Phinx\Config\Config as PhinxConfig;
use Phinx\Console\Command\Migrate;
use PHPCensor\ArrayConfiguration;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_keys;
use function getenv;
use function implode;
use function is_string;
use function sprintf;

/**
 * @internal
 */
#[CoversNothing]
class BasePostgresTestCase extends TestCase
{
    protected ?PDO $connection = null;

    protected ConfigurationInterface $configuration;
    protected DatabaseManager $databaseManager;
    protected StoreRegistry $storeRegistry;

    protected function generatePhinxConfig(): PhinxConfig
    {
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
                    'adapter' => 'pgsql',
                    'host' => getenv('POSTGRESQL_HOST'),
                    'port' => getenv('POSTGRESQL_PORT'),
                    'name' => getenv('POSTGRESQL_DBNAME'),
                    'user' => getenv('POSTGRESQL_USER'),
                    'pass' => getenv('POSTGRESQL_PASSWORD'),
                ],
            ],
        ];

        return new PhinxConfig($phinxSettings);
    }

    protected function migrateDatabaseScheme(): void
    {
        try {
            new Migrate()
                ->setConfig($this->generatePhinxConfig())
                ->setName('php-censor-migrations:migrate')
                ->run(new ArgvInput([]), new ConsoleOutput(OutputInterface::VERBOSITY_QUIET))
            ;
        } catch (Throwable $e) {
            if (!getenv('SKIP_DB_TESTS')) {
                throw $e;
            }
        }
    }

    protected function getTestData(): array
    {
        return [];
    }

    protected function migrateDatabaseData(): void
    {
        $testData = $this->getTestData();
        foreach ($testData as $table => $data) {
            $fieldNames = array_keys($data[0]);
            foreach ($fieldNames as &$fieldName) {
                $fieldName = sprintf('"%s"', $fieldName);
            }
            unset($fieldName);
            $fieldsString = implode(',', $fieldNames);

            $recordStrings = [];
            foreach ($data as $record) {
                foreach ($record as &$fieldValue) {
                    if (is_string($fieldValue)) {
                        $fieldValue = sprintf("'%s'", $fieldValue);
                    }
                }
                unset($fieldValue);
                $recordStrings[] = '(' . implode(',', $record) . ')';
            }
            $recordsStrings = implode(',', $recordStrings);

            $query = sprintf('INSERT INTO "%s" (%s) VALUES %s', $table, $fieldsString, $recordsStrings);

            $this->connection->exec($query);
        }
    }

    protected function dropTables(): void
    {
        $this->connection->exec('DROP TABLE IF EXISTS "migrations"');
        $this->connection->exec('DROP TABLE IF EXISTS "webhook_requests"');
        $this->connection->exec('DROP TABLE IF EXISTS "build_errors"');
        $this->connection->exec('DROP TABLE IF EXISTS "build_metas"');
        $this->connection->exec('DROP TABLE IF EXISTS "builds"');
        $this->connection->exec('DROP TABLE IF EXISTS "environments"');
        $this->connection->exec('DROP TABLE IF EXISTS "projects"');
        $this->connection->exec('DROP TABLE IF EXISTS "project_groups"');
        $this->connection->exec('DROP TABLE IF EXISTS "secrets"');
        $this->connection->exec('DROP TABLE IF EXISTS "user_identities"');
        $this->connection->exec('DROP TABLE IF EXISTS "users"');
    }

    protected function generateAppConfiguration(): ConfigurationInterface
    {
        $configurationArray = [
            'php-censor' => [
                'database' => [
                    'servers' => [
                        'read' => [
                            ['host' => getenv('POSTGRESQL_HOST'), 'port' => getenv('POSTGRESQL_PORT')],
                        ],
                        'write' => [
                            ['host' => getenv('POSTGRESQL_HOST'), 'port' => getenv('POSTGRESQL_PORT')],
                        ],
                    ],
                    'type' => 'pgsql',
                    'name' => getenv('POSTGRESQL_DBNAME'),
                    'username' => getenv('POSTGRESQL_USER'),
                    'password' => getenv('POSTGRESQL_PASSWORD'),
                ],
            ],
        ];

        return new ArrayConfiguration($configurationArray);
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->connection = new PDO(
                'pgsql:host=' . getenv('POSTGRESQL_HOST') . ';port=' . getenv('POSTGRESQL_PORT') . ';dbname=' . getenv('POSTGRESQL_DBNAME'),
                getenv('POSTGRESQL_USER'),
                getenv('POSTGRESQL_PASSWORD')
            );

            $this->dropTables();
            $this->migrateDatabaseScheme();
            $this->migrateDatabaseData();
        } catch (Throwable $e) {
            if (!getenv('SKIP_DB_TESTS')) {
                throw $e;
            }

            $this->connection = null;
        }

        $this->getConnection();

        $this->configuration = $this->generateAppConfiguration();
        $this->databaseManager = new DatabaseManager($this->configuration);
        $this->storeRegistry = new StoreRegistry($this->databaseManager);
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        if (null !== $this->connection) {
            $this->dropTables();

            $this->connection = null;
        }
    }

    protected function getConnection(): ?PDO
    {
        if (null === $this->connection) {
            if (getenv('SKIP_DB_TESTS')) {
                $this->markTestSkipped('Test skipped because PostgreSQL database/user/extension doesn\'t exist.');
            } else {
                $this->fail('Test failed because PostgreSQL database/user/extension doesn\'t exist.');
            }
        }

        return $this->connection;
    }
}
