<?php

declare(strict_types=1);

namespace PHPCensor\Environment;

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Dotenv\Exception\FormatException;
use Symfony\Component\Dotenv\Exception\PathException;

use function array_key_exists;
use function explode;
use function getenv;
use function is_file;
use function is_string;
use function rtrim;

/**
 * Loads environment variables from the ".env" files chain:
 *
 * .env -> .env.local -> .env.$APP_ENV -> .env.$APP_ENV.local
 *
 * ".env.dist" is used instead of ".env" when ".env" does not exist. ".env.local" is ignored
 * for the "test" environment. Variables already defined by the system are never overridden.
 */
final class EnvLoader
{
    public const string APP_ENV_KEY = 'APP_ENV';
    public const string APP_DEBUG_KEY = 'APP_DEBUG';
    public const string DEFAULT_APP_ENV = 'prod';
    public const array TEST_ENVS = ['test'];

    private function __construct()
    {
    }

    /**
     * @throws FormatException
     * @throws PathException
     */
    public static function load(string $directory, ?Dotenv $dotenv = null): void
    {
        $envPath = rtrim($directory, '/\\') . '/.env';

        // Dotenv throws when neither ".env" nor ".env.dist" exists, so nothing is loaded in this case.
        if (!is_file($envPath) && !is_file($envPath . '.dist')) {
            return;
        }

        // Dotenv only checks $_ENV/$_SERVER, so variables available through getenv() only
        // (e.g. variables_order without "E" and "S") have to be exposed before loading.
        self::exportSystemVariables();

        $dotenv ??= new Dotenv(self::APP_ENV_KEY, self::APP_DEBUG_KEY);
        $dotenv->bootEnv($envPath, self::DEFAULT_APP_ENV, self::TEST_ENVS);
    }

    /**
     * Names of the variables that come from the ".env" files, with those Dotenv creates to keep track of them.
     *
     * They belong to PHP Censor and must not reach the commands of a build: a Symfony project would take its own
     * APP_ENV for a value read from a file, and replace it by the one of its ".env".
     *
     * @return string[]
     */
    public static function getLoadedVariables(): array
    {
        $loaded = $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? null;
        if (!is_string($loaded)) {
            return [];
        }

        $names = ['SYMFONY_DOTENV_VARS', 'SYMFONY_DOTENV_PATH'];
        foreach ([self::APP_DEBUG_KEY, ...explode(',', $loaded)] as $name) {
            // Dotenv does not call putenv(): what getenv() returns was set by the system or by the build
            if ('' !== $name && false === getenv($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private static function exportSystemVariables(): void
    {
        foreach (getenv() as $name => $value) {
            if (!array_key_exists($name, $_ENV)) {
                $_ENV[$name] = $value;
            }

            if (!array_key_exists($name, $_SERVER)) {
                $_SERVER[$name] = $value;
            }
        }
    }
}
