<?php

declare(strict_types=1);

namespace PHPCensor\Environment;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\EnvVarProcessor;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as DependencyInjectionRuntimeException;

use function get_debug_type;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_scalar;
use function is_string;
use function preg_match;
use function preg_replace_callback;
use function sprintf;
use function str_contains;
use function strpos;
use function substr;
use function trim;

/**
 * Recursively resolves "%env(...)%" placeholders in configuration arrays using the same
 * prefixes as Symfony ("int", "bool", "json", "csv", "default", "key", "enum", ...).
 *
 * A string containing exactly one placeholder keeps the resolved type, so
 * "%env(json:FOO)%" can return an array. Placeholders embedded into a longer string
 * must resolve to a scalar value.
 *
 * Unlike Symfony, the "default" prefix accepts a literal fallback value instead of a
 * container parameter name: "%env(default:localhost:DB_HOST)%".
 */
final readonly class EnvVarResolver
{
    private const string PLACEHOLDER_PATTERN = '/%env\(((?:[^()%]++|(?R))*+)\)%/';
    private const string EXACT_PLACEHOLDER_PATTERN = '/^%env\(((?:[^()%]++|(?R))*+)\)%$/D';

    private EnvVarProcessor $processor;

    public function __construct(?EnvVarProcessor $processor = null)
    {
        $this->processor = $processor ?? new EnvVarProcessor(new Container());
    }

    /**
     * @param array<array-key, mixed> $configuration
     *
     * @return array<array-key, mixed>
     *
     * @throws EnvNotFoundException
     * @throws EnvResolutionException
     */
    public function resolve(array $configuration): array
    {
        /* @var array<array-key, mixed> $resolved */
        return $this->resolveValue($configuration);
    }

    /**
     * @throws EnvNotFoundException
     * @throws EnvResolutionException
     */
    private function resolveValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $resolved = [];
            foreach ($value as $key => $item) {
                $resolved[$key] = $this->resolveValue($item);
            }

            return $resolved;
        }

        if (is_string($value)) {
            return $this->resolveString($value);
        }

        return $value;
    }

    /**
     * @throws EnvNotFoundException
     * @throws EnvResolutionException
     */
    private function resolveString(string $value): mixed
    {
        if (!str_contains($value, '%env(')) {
            return $value;
        }

        if (preg_match(self::EXACT_PLACEHOLDER_PATTERN, $value, $matches)) {
            return $this->resolveEnvironment($matches[1]);
        }

        $result = preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            fn (array $matches): string => $this->stringify($this->resolveEnvironment($matches[1]), $matches[0]),
            $value
        );

        if (null === $result) {
            throw new EnvResolutionException(sprintf('Unable to resolve environment variables in "%s".', $value));
        }

        return $result;
    }

    private function stringify(mixed $value, string $placeholder): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (null === $value) {
            return '';
        }

        if (!is_scalar($value)) {
            throw new EnvResolutionException(sprintf('Environment variable placeholder "%s" resolves to "%s" and cannot be embedded into a string.', $placeholder, get_debug_type($value)));
        }

        return (string) $value;
    }

    /**
     * @throws EnvNotFoundException
     * @throws EnvResolutionException
     */
    private function resolveEnvironment(string $placeholder): mixed
    {
        $placeholder = trim($placeholder);
        $separator = strpos($placeholder, ':');

        if (false === $separator) {
            $prefix = '';
            $name = $placeholder;
        } else {
            $prefix = substr($placeholder, 0, $separator);
            $name = substr($placeholder, $separator + 1);
        }

        if ('default' === $prefix) {
            return $this->resolveDefault($name);
        }

        if ('' === $name) {
            throw new EnvResolutionException(sprintf('Environment variable name is missing in "%s".', $placeholder));
        }

        // Allows placeholders inside a placeholder, e.g. "%env(%env(TOKEN_ENV_NAME)%)%"
        if (str_contains($name, '%env(')) {
            $name = $this->stringify($this->resolveString($name), $name);
        }

        try {
            return $this->processor->getEnv($prefix, $name, $this->resolveEnvironment(...));
        } catch (DependencyInjectionRuntimeException $exception) {
            throw new EnvResolutionException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @throws EnvNotFoundException
     * @throws EnvResolutionException
     */
    private function resolveDefault(string $name): mixed
    {
        $separator = strpos($name, ':');
        if (false === $separator) {
            throw new EnvResolutionException(sprintf('Invalid env "default:%s": a fallback value should be provided.', $name));
        }

        $fallback = substr($name, 0, $separator);
        $placeholder = substr($name, $separator + 1);

        try {
            return $this->resolveEnvironment($placeholder);
        } catch (EnvNotFoundException) {
            return self::parseLiteral($fallback);
        }
    }

    private static function parseLiteral(string $value): mixed
    {
        return match (true) {
            '' === $value, 'null' === $value => null,
            'true' === $value => true,
            'false' === $value => false,
            is_numeric($value) => (string) (int) $value === $value ? (int) $value : (float) $value,
            default => $value,
        };
    }
}
