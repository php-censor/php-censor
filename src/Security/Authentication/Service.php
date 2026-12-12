<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication;

use InvalidArgumentException;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\UserProvider\Openid;
use PHPCensor\StoreRegistry;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

use function class_exists;
use function is_array;
use function is_string;
use function ltrim;
use function sprintf;
use function strtolower;
use function ucfirst;

/**
 * @author Adirelle <adirelle@gmail.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Service
{
    /**
     * The table of providers.
     *
     * @var array<string, UserProviderInterface>
     */
    private readonly array $providers;

    /**
     * Keys of every configured redirect provider, including the ones skipped for a bad configuration:
     * their accounts must stay locked out of password authentication.
     *
     * @var array<string, true>
     */
    private readonly array $redirectProviderKeys;

    public function __construct(
        ConfigurationInterface $configuration,
        StoreRegistry $storeRegistry,
        array $providers = [],
        private ?LoggerInterface $logger = null,
    ) {
        $redirectKeys = [];
        if (!$providers) {
            $config = $configuration->get(
                'php-censor.security.auth_providers',
                [
                    'internal' => [
                        'type' => 'internal',
                    ],
                ]
            );

            $providers = [];
            foreach ($config as $key => $providerConfig) {
                // YAML turns a numeric key into an int: keep it a string (an OpenID Connect provider then refuses it).
                $key = (string) $key;

                try {
                    if (!is_array($providerConfig)) {
                        throw new InvalidArgumentException('the provider configuration must be a map.');
                    }
                    $providers[$key] = self::buildProvider($storeRegistry, $key, $providerConfig, $this->logger);
                } catch (Throwable $e) {
                    // A broken OpenID Connect entry must never break the login page: skip it, the others keep working.
                    // Any other broken entry (internal, ldap, unknown type...) fails loudly, as it always did.
                    if (!self::isSkippableRedirectEntry($key, $providerConfig)) {
                        throw $e;
                    }
                    $redirectKeys[$key] = true;
                    $this->logger()->error(sprintf('Authentication provider "%s" disabled: %s', $key, $e->getMessage()));
                }
            }
        }

        $valid = [];
        foreach ($providers as $key => $provider) {
            $key = (string) $key;
            if ($provider instanceof RedirectProviderInterface) {
                $redirectKeys[$key] = true;

                try {
                    $provider->checkRequirements();
                } catch (Throwable $e) {
                    // The reserved "internal" entry is never silently dropped: local accounts would all fail to log in.
                    if ('internal' === $key) {
                        throw $e;
                    }
                    // A misconfigured redirect provider must never break the login page: skip it.
                    $this->logger()->error(sprintf('Authentication provider "%s" disabled: %s', $key, $e->getMessage()));

                    continue;
                }
            }

            $valid[$key] = $provider;
        }

        $this->providers = $valid;
        $this->redirectProviderKeys = $redirectKeys;

        $checker = $this->isPasswordProviderKey(...);
        foreach ($this->providers as $provider) {
            if ($provider instanceof Openid) {
                $provider->setPasswordProviderKeyChecker($checker);
            }
        }
    }

    /**
     * True for an OpenID Connect entry (a map whose type is "openid", any case) that is not keyed `internal`.
     */
    private static function isSkippableRedirectEntry(string $key, mixed $config): bool
    {
        return 'internal' !== $key
            && is_array($config)
            && is_string($config['type'] ?? null)
            && 'openid' === strtolower($config['type']);
    }

    /**
     * @throws InvalidArgumentException When the entry has no type
     * @throws Throwable                When the type is unknown (class not found)
     */
    public static function buildProvider(
        StoreRegistry $storeRegistry,
        string $key,
        #[SensitiveParameter]
        array $config,
        ?LoggerInterface $logger = null,
    ): UserProviderInterface {
        if (!isset($config['type']) || !is_string($config['type']) || '' === $config['type']) {
            throw new InvalidArgumentException('the provider "type" is missing.');
        }

        $class = ucfirst($config['type']);
        if (class_exists('\PHPCensor\Security\Authentication\UserProvider\\' . $class)) {
            $class = '\PHPCensor\Security\Authentication\UserProvider\\' . $class;
        }

        if (Openid::class === ltrim($class, '\\')) {
            return new Openid($storeRegistry, $key, $config, null, null, $logger);
        }

        return new $class($storeRegistry, $key, $config);
    }

    /**
     * Return all providers.
     *
     * @return UserProviderInterface[]
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    /**
     * Return the user providers that allows password authentication.
     *
     * @return LoginPasswordProviderInterface[]
     */
    public function getLoginPasswordProviders(): array
    {
        $providers = [];
        foreach ($this->providers as $key => $provider) {
            if ($provider instanceof LoginPasswordProviderInterface) {
                $providers[$key] = $provider;
            }
        }

        return $providers;
    }

    /**
     * Return the providers that authenticate by redirection (OpenID Connect), indexed by key.
     *
     * @return RedirectProviderInterface[]
     */
    public function getRedirectProviders(): array
    {
        $providers = [];
        foreach ($this->providers as $key => $provider) {
            if ($provider instanceof RedirectProviderInterface) {
                $providers[$key] = $provider;
            }
        }

        return $providers;
    }

    /**
     * True when at least one redirect (OpenID Connect) entry is configured, valid or skipped for a bad configuration.
     */
    public function hasRedirectProviderConfigured(): bool
    {
        return [] !== $this->redirectProviderKeys;
    }

    /**
     * True when an account with this provider key may authenticate with a password:
     * empty key, `internal`, or the key of a configured password provider.
     */
    public function isPasswordProviderKey(?string $key): bool
    {
        // "internal" is reserved (an OpenID Connect provider refuses it): even a rejected redirect entry under that key
        // must never password-lock the local accounts.
        if (null === $key || '' === $key || 'internal' === $key) {
            return true;
        }

        if (isset($this->redirectProviderKeys[$key])) {
            return false;
        }

        return ($this->providers[$key] ?? null) instanceof LoginPasswordProviderInterface;
    }

    /**
     * True when the account must not use a password (login, reset, change): OpenID Connect accounts, and
     * accounts of a provider no longer configured (fail-closed).
     */
    public function isPasswordLocked(User $user): bool
    {
        return !$this->isPasswordProviderKey($user->getProviderKey());
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= new Logger('openid', [new ErrorLogHandler()]);
    }
}
