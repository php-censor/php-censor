<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Environment;

use Override;
use PHPCensor\Environment\EnvLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function glob;
use function is_dir;
use function mkdir;
use function putenv;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * @internal
 */
#[CoversClass(EnvLoader::class)]
final class EnvLoaderTest extends TestCase
{
    private string $tempDir = '';

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    /** @var array<string, mixed> */
    private array $envBackup = [];

    #[Override]
    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/php-censor-env-loader-' . uniqid('', true);
        $this->serverBackup = $_SERVER;
        $this->envBackup = $_ENV;
    }

    #[Override]
    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_ENV = $this->envBackup;

        foreach (glob($this->tempDir . '/.env*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    public function testLoadSkipsDirectoryWithoutEnvFiles(): void
    {
        EnvLoader::load($this->tempDir);

        $this->assertArrayNotHasKey('PHP_CENSOR_ENV_LOADER_VAR', $_ENV);
    }

    public function testLoadEnvFile(): void
    {
        $this->writeEnvFile('.env', "PHP_CENSOR_ENV_LOADER_VAR=from-env\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('from-env', $_ENV['PHP_CENSOR_ENV_LOADER_VAR']);
    }

    public function testLoadEnvDistFileWhenEnvFileMissing(): void
    {
        $this->writeEnvFile('.env.dist', "PHP_CENSOR_ENV_LOADER_VAR=from-dist\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('from-dist', $_ENV['PHP_CENSOR_ENV_LOADER_VAR']);
    }

    public function testEnvFileHasPriorityOverEnvDistFile(): void
    {
        $this->writeEnvFile('.env.dist', "PHP_CENSOR_ENV_LOADER_VAR=from-dist\n");
        $this->writeEnvFile('.env', "PHP_CENSOR_ENV_LOADER_VAR=from-env\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('from-env', $_ENV['PHP_CENSOR_ENV_LOADER_VAR']);
    }

    public function testEnvLocalHasPriorityOverEnvFile(): void
    {
        $this->writeEnvFile('.env', "PHP_CENSOR_ENV_LOADER_VAR=from-env\n");
        $this->writeEnvFile('.env.local', "PHP_CENSOR_ENV_LOADER_VAR=from-local\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('from-local', $_ENV['PHP_CENSOR_ENV_LOADER_VAR']);
    }

    public function testEnvFileForCurrentEnvironmentHasHighestPriority(): void
    {
        $_ENV['APP_ENV'] = 'prod';
        $_SERVER['APP_ENV'] = 'prod';

        $this->writeEnvFile('.env', "PHP_CENSOR_ENV_LOADER_VAR=from-env\n");
        $this->writeEnvFile('.env.local', "PHP_CENSOR_ENV_LOADER_VAR=from-local\n");
        $this->writeEnvFile('.env.prod', "PHP_CENSOR_ENV_LOADER_VAR=from-prod\n");
        $this->writeEnvFile('.env.prod.local', "PHP_CENSOR_ENV_LOADER_VAR=from-prod-local\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('from-prod-local', $_ENV['PHP_CENSOR_ENV_LOADER_VAR']);
    }

    public function testEnvLocalFileIsIgnoredForTestEnvironment(): void
    {
        $_ENV['APP_ENV'] = 'test';
        $_SERVER['APP_ENV'] = 'test';

        $this->writeEnvFile('.env', "PHP_CENSOR_ENV_LOADER_VAR=from-env\n");
        $this->writeEnvFile('.env.local', "PHP_CENSOR_ENV_LOADER_VAR=from-local\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('from-env', $_ENV['PHP_CENSOR_ENV_LOADER_VAR']);
    }

    public function testExistingEnvironmentVariablesAreNotOverridden(): void
    {
        $_ENV['PHP_CENSOR_ENV_LOADER_VAR'] = 'from-system';
        $_SERVER['PHP_CENSOR_ENV_LOADER_VAR'] = 'from-system';

        $this->writeEnvFile('.env', "PHP_CENSOR_ENV_LOADER_VAR=from-file\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('from-system', $_ENV['PHP_CENSOR_ENV_LOADER_VAR']);
        $this->assertSame('from-system', $_SERVER['PHP_CENSOR_ENV_LOADER_VAR']);
    }

    public function testSystemVariablesAvailableViaGetenvOnlyAreExported(): void
    {
        $this->writeEnvFile('.env', "PHP_CENSOR_ENV_LOADER_VAR=from-env\n");
        putenv('PHP_CENSOR_ENV_LOADER_GETENV_ONLY=from-getenv');

        try {
            EnvLoader::load($this->tempDir);

            $this->assertSame('from-getenv', $_ENV['PHP_CENSOR_ENV_LOADER_GETENV_ONLY']);
            $this->assertSame('from-getenv', $_SERVER['PHP_CENSOR_ENV_LOADER_GETENV_ONLY']);
        } finally {
            putenv('PHP_CENSOR_ENV_LOADER_GETENV_ONLY');
        }
    }

    public function testAppDebugIsCreatedFromAppEnv(): void
    {
        $this->writeEnvFile('.env', "APP_ENV=dev\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('prod', EnvLoader::DEFAULT_APP_ENV);
        $this->assertSame('dev', $_ENV['APP_ENV']);
        $this->assertSame('1', $_ENV['APP_DEBUG']);
    }

    public function testDefaultAppEnvIsAppliedWhenNotDefined(): void
    {
        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);

        $this->writeEnvFile('.env.dist', "PHP_CENSOR_ENV_LOADER_VAR=from-dist\n");

        EnvLoader::load($this->tempDir);

        $this->assertSame('prod', $_ENV['APP_ENV']);
        $this->assertSame('0', $_ENV['APP_DEBUG']);
    }

    private function writeEnvFile(string $name, string $contents): void
    {
        if (!is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0o777, true);
        }

        file_put_contents($this->tempDir . '/' . $name, $contents);
    }
}
