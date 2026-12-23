<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Override;
use PHPCensor\Configuration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function dirname;

/**
 * @internal
 */
class ConfigurationTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $envBackup = [];

    #[Override]
    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
    }

    #[Override]
    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
    }

    public function testEmptyYamlConfig(): void
    {
        $configuration = new Configuration('');

        $this->assertSame([], $configuration->all());
    }

    public function testYamlConfig(): void
    {
        $configuration = new Configuration(dirname(__DIR__) . '/data/configuration.yml');

        $this->assertSame(['test' => 'test'], $configuration->all());
    }

    public function testEnvVariablesInConfig(): void
    {
        $_ENV['DB_HOST'] = 'db.example.com';
        $_ENV['DB_PORT'] = '5432';
        $_ENV['DB_TYPE'] = 'pgsql';
        $_ENV['DB_NAME'] = 'censor';
        $_ENV['DB_USERNAME'] = 'admin';
        $_ENV['DB_PASSWORD'] = 'secret';
        $_ENV['APP_URL'] = 'https://censor.example.com';
        $_ENV['QUEUE_HOST'] = 'queue.example.com';
        $_ENV['QUEUE_PORT'] = '6379';

        $configuration = new Configuration(dirname(__DIR__) . '/data/configuration_env.yml');

        $db = $configuration->get('php-censor.database');
        $this->assertSame('db.example.com', $db['servers']['read'][0]['host']);
        $this->assertSame(5432, $db['servers']['read'][0]['port']);
        $this->assertSame('db.example.com', $db['servers']['write'][0]['host']);
        $this->assertSame(5432, $db['servers']['write'][0]['port']);
        $this->assertSame('pgsql', $db['type']);
        $this->assertSame('censor', $db['name']);
        $this->assertSame('admin', $db['username']);
        $this->assertSame('secret', $db['password']);

        $this->assertSame('https://censor.example.com', $configuration->get('php-censor.url'));

        $queue = $configuration->get('php-censor.queue');
        $this->assertSame('queue.example.com', $queue['host']);
        $this->assertSame(6379, $queue['port']);

        $this->assertSame('en', $configuration->get('php-censor.language'));
    }

    public function testMissingEnvVariableThrowsRuntimeException(): void
    {
        $this->expectException(RuntimeException::class);

        new Configuration(dirname(__DIR__) . '/data/configuration_env.yml');
    }
}
