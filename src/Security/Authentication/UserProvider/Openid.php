<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\UserProvider;

use Closure;
use GuzzleHttp\Client as HttpClient;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Override;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Openid\AccessDeniedException;
use PHPCensor\Security\Authentication\Openid\AccountResolver;
use PHPCensor\Security\Authentication\Openid\Client;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use PHPCensor\Security\Authentication\Openid\ProviderMetadata;
use PHPCensor\Security\Authentication\Openid\SystemClock;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Service\UserService;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Throwable;

use function array_all;
use function array_key_exists;
use function array_values;
use function hash_equals;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function sprintf;
use function trim;

/**
 * OpenID Connect provider (Authorization Code flow with PKCE, state and nonce).
 */
class Openid extends AbstractProvider implements RedirectProviderInterface
{
    public const SESSION_PREFIX = 'php-censor-openid.';
    public const STATE_LIFETIME = 600;

    private const string KEY_PATTERN = '/\A[a-z][a-z0-9_-]*\z/';
    private const array DEFAULT_SCOPES = ['openid', 'email', 'profile'];
    private const string DEFAULT_GROUPS = 'groups';
    private const int HTTP_TIMEOUT = 10;
    private const string RESERVED_KEY = 'internal';
    private readonly ClockInterface $clock;

    /**
     * @var Closure(?string): bool
     */
    private Closure $isPasswordProviderKey;

    /**
     * Never throws: the configuration is validated by checkRequirements().
     */
    public function __construct(
        StoreRegistry $storeRegistry,
        string $key,
        #[SensitiveParameter]
        array $config,
        private ?Client $client = null,
        private ?AccountResolver $resolver = null,
        private ?LoggerInterface $logger = null,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct($storeRegistry, $key, $config);
        $this->clock = $clock ?? new SystemClock();
        // Fail closed until Service injects the real checker: no account is ever linkable.
        $this->isPasswordProviderKey = static fn (?string $providerKey): bool => false;
    }

    /**
     * @param Closure(?string): bool $isPasswordProviderKey
     */
    public function setPasswordProviderKeyChecker(Closure $isPasswordProviderKey): void
    {
        $this->isPasswordProviderKey = $isPasswordProviderKey;
    }

    #[Override]
    public function getLabel(): string
    {
        $label = $this->config['label'] ?? null;

        return is_string($label) && '' !== trim($label) ? $label : $this->key;
    }

    /**
     * Validates the configuration, without any network call.
     *
     * @throws OpenidException
     */
    #[Override]
    public function checkRequirements(): void
    {
        $fail = fn (string $reason): OpenidException => new OpenidException(sprintf('OpenID Connect provider "%s": %s', $this->safeKey(), $reason));

        if (1 !== preg_match(self::KEY_PATTERN, $this->key)) {
            throw $fail('the provider key must match ^[a-z][a-z0-9_-]*$.');
        }
        if (self::RESERVED_KEY === $this->key) {
            // Users of the "internal" provider would all be considered OpenID Connect accounts and lose password login.
            throw $fail(sprintf('the provider key "%s" is reserved.', self::RESERVED_KEY));
        }

        foreach (['issuer', 'client_id', 'client_secret'] as $option) {
            if (!is_string($this->config[$option] ?? null) || '' === $this->config[$option]) {
                throw $fail(sprintf('"%s" is required.', $option));
            }
        }

        if (!ProviderMetadata::isSecureUrl($this->config['issuer'])) {
            throw $fail('"issuer" must be an absolute https URL (http is only allowed for localhost).');
        }

        foreach (['scopes', 'allowed_groups', 'allowed_domains', 'admin_groups'] as $option) {
            if (array_key_exists($option, $this->config) && null === self::stringList($this->config[$option])) {
                throw $fail(sprintf('"%s" must be a list of non-empty strings.', $option));
            }
        }

        if (array_key_exists('groups_claim', $this->config)
            && (!is_string($this->config['groups_claim']) || '' === $this->config['groups_claim'])
        ) {
            throw $fail('"groups_claim" must be a non-empty string.');
        }

        foreach (['allow_any_user', 'link_existing_users', 'trust_email'] as $option) {
            if (array_key_exists($option, $this->config) && !is_bool($this->config[$option])) {
                throw $fail(sprintf('"%s" must be a boolean.', $option));
            }
        }

        if ([] === $this->listOption('allowed_groups')
            && [] === $this->listOption('allowed_domains')
            && true !== ($this->config['allow_any_user'] ?? false)
        ) {
            throw $fail('an access filter is required (allowed_groups, allowed_domains or allow_any_user: true).');
        }
    }

    #[Override]
    public function provisionUser(?string $identifier): ?User
    {
        return null;
    }

    #[Override]
    public function getAuthorizationUrl(string $redirectUri, SessionInterface $session): string
    {
        $state = Client::generateRandomToken();
        $nonce = Client::generateRandomToken();
        $codeVerifier = Client::generateRandomToken();

        $url = $this->client()->buildAuthorizationUrl(
            $redirectUri,
            $this->listOption('scopes') ?: self::DEFAULT_SCOPES,
            $state,
            $nonce,
            $codeVerifier,
        );

        $session->set($this->sessionKey(), [
            'state' => $state,
            'nonce' => $nonce,
            'code_verifier' => $codeVerifier,
            'created_at' => $this->clock->now()->getTimestamp(),
        ]);

        return $url;
    }

    #[Override]
    public function handleCallback(Request $request, string $redirectUri, SessionInterface $session): User
    {
        // Single use: the flow state is consumed before anything else, whatever happens next.
        $flow = $session->get($this->sessionKey());
        $session->remove($this->sessionKey());

        try {
            return $this->completeFlow($flow, $request->query->all(), $redirectUri);
        } catch (AccessDeniedException $e) {
            $this->logger()->warning(sprintf('OpenID Connect login refused: %s', $e->getMessage()));

            throw $e;
        } catch (OpenidException $e) {
            $this->logger()->error(sprintf('OpenID Connect login failed: provider=%s reason=%s', $this->key, $e->getMessage()));

            throw $e;
        } catch (Throwable $e) {
            // Unknown exception types may carry anything (SQL values, emails): only the class is logged.
            $this->logger()->error(sprintf('OpenID Connect login failed: provider=%s reason=%s', $this->key, $e::class));

            throw $e;
        }
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @throws OpenidException
     */
    private function completeFlow(
        #[SensitiveParameter]
        mixed $flow,
        #[SensitiveParameter]
        array $query,
        string $redirectUri,
    ): User {
        if (array_key_exists('error', $query)) {
            $error = $query['error'];

            throw new OpenidException(sprintf('the provider returned an error (%s).', is_string($error) && 1 === preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $error) ? $error : 'unprintable'));
        }

        if (!is_array($flow)
            || !self::nonEmptyString($flow['state'] ?? null)
            || !self::nonEmptyString($flow['nonce'] ?? null)
            || !self::nonEmptyString($flow['code_verifier'] ?? null)
            || !is_int($flow['created_at'] ?? null)
        ) {
            throw new OpenidException('no valid flow state in session (expired session or replayed callback).');
        }

        $state = $query['state'] ?? null;
        $code = $query['code'] ?? null;
        if (!self::nonEmptyString($state) || !self::nonEmptyString($code)) {
            throw new OpenidException('"state" and "code" must be strings.');
        }
        if (!hash_equals($flow['state'], $state)) {
            throw new OpenidException('state mismatch.');
        }
        $age = $this->clock->now()->getTimestamp() - $flow['created_at'];
        if ($age < 0 || $age > self::STATE_LIFETIME) {
            throw new OpenidException('flow state expired or created in the future.');
        }

        $issuer = (string) $this->config['issuer'];
        if (array_key_exists('iss', $query)
            && (!is_string($query['iss']) || !hash_equals($issuer, $query['iss']))
        ) {
            throw new OpenidException('"iss" callback parameter does not match the issuer (RFC 9207).');
        }

        $client = $this->client();
        $tokens = $client->exchangeCode($code, $redirectUri, $flow['code_verifier']);
        $claims = $client->validateIdToken((string) $tokens['id_token'], $flow['nonce']);
        $claims = $this->mergeUserInfo($client, $claims, (string) $tokens['access_token']);

        return $this->resolver()->resolve($claims, $issuer);
    }

    /**
     * Spec, step 7: the ID token wins; userinfo is called only when the email is missing, or when the
     * groups claim is missing and groups are needed; email and email_verified come from the same source.
     *
     * @param array<array-key, mixed> $claims
     *
     * @return array<array-key, mixed>
     *
     * @throws OpenidException
     */
    private function mergeUserInfo(
        Client $client,
        #[SensitiveParameter]
        array $claims,
        #[SensitiveParameter]
        string $accessToken,
    ): array {
        $idTokenHasEmail = self::nonEmptyString($claims['email'] ?? null);
        $groupsClaim = is_string($this->config['groups_claim'] ?? null) && '' !== $this->config['groups_claim']
            ? $this->config['groups_claim']
            : self::DEFAULT_GROUPS;
        $groupsUsed = [] !== $this->listOption('allowed_groups') || [] !== $this->listOption('admin_groups');
        $groupsNeeded = $groupsUsed && !self::isGroupsValue($claims[$groupsClaim] ?? null);

        if ($idTokenHasEmail && !$groupsNeeded) {
            return $claims;
        }

        if (null === $client->getMetadata()->userinfoEndpoint) {
            if ($groupsNeeded) {
                // Without groups the admin sync would demote users and the group filter would refuse them.
                throw new OpenidException('the groups claim is missing from the ID token and the provider has no userinfo endpoint.');
            }

            $this->logger()->notice(sprintf('OpenID Connect provider=%s: claims missing from the ID token and no userinfo endpoint.', $this->key));

            return $claims;
        }

        $userInfo = $client->fetchUserInfo($accessToken);
        if (!is_string($userInfo['sub'] ?? null) || !hash_equals((string) $claims['sub'], $userInfo['sub'])) {
            throw new OpenidException('userinfo "sub" does not match the ID token.');
        }

        if ($groupsNeeded) {
            // The unusable ID-token value must not shadow the userinfo one in the merge below.
            unset($claims[$groupsClaim]);
        }
        $merged = $claims + $userInfo;

        $emailSource = $idTokenHasEmail ? $claims : $userInfo;
        unset($merged['email'], $merged['email_verified']);
        foreach (['email', 'email_verified'] as $field) {
            if (array_key_exists($field, $emailSource)) {
                $merged[$field] = $emailSource[$field];
            }
        }

        if ($groupsNeeded && !self::isGroupsValue($merged[$groupsClaim] ?? null)) {
            // Fail closed: without groups the admin sync would demote users and the group filter would refuse them.
            throw new OpenidException('the groups claim is missing from both the ID token and the userinfo response.');
        }

        return $merged;
    }

    /**
     * A usable groups claim is a string or an array of strings only. Anything else (null, a number, a list holding
     * a non-string entry such as an object) counts as absent: it must never be read as "no groups".
     */
    private static function isGroupsValue(mixed $value): bool
    {
        if (is_string($value)) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        return array_all($value, static fn ($entry) => is_string($entry));
    }

    private function client(): Client
    {
        if (null === $this->client) {
            $this->checkRequirements();

            $this->client = new Client(
                (string) $this->config['issuer'],
                (string) $this->config['client_id'],
                (string) $this->config['client_secret'],
                new HttpClient(['timeout' => self::HTTP_TIMEOUT]),
                new FilesystemAdapter('openid', Client::CACHE_TTL, RUNTIME_DIR . 'cache'),
                $this->clock,
            );
        }

        return $this->client;
    }

    private function resolver(): AccountResolver
    {
        if (null === $this->resolver) {
            /** @var UserStore $users */
            $users = $this->storeRegistry->get('User');
            /** @var UserIdentityStore $identities */
            $identities = $this->storeRegistry->get('UserIdentity');

            $this->resolver = new AccountResolver(
                $users,
                $identities,
                new UserService($this->storeRegistry, $users),
                $this->key,
                $this->config,
                $this->isPasswordProviderKey,
            );
        }

        return $this->resolver;
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= new Logger('openid', [new ErrorLogHandler()]);
    }

    private function sessionKey(): string
    {
        return self::SESSION_PREFIX . $this->key;
    }

    /**
     * The key may be invalid (that is what is being reported): never echo control characters.
     */
    private function safeKey(): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_ -]/', '?', mb_substr($this->key, 0, 64));
    }

    /**
     * @return list<string>
     */
    private function listOption(string $option): array
    {
        return self::stringList($this->config[$option] ?? []) ?? [];
    }

    /**
     * @return list<string>|null Null when the value is not a list of non-empty strings
     */
    private static function stringList(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        foreach ($value as $item) {
            if (!self::nonEmptyString($item)) {
                return null;
            }
        }

        return array_values($value);
    }

    /**
     * @psalm-assert-if-true non-empty-string $value
     */
    private static function nonEmptyString(mixed $value): bool
    {
        return is_string($value) && '' !== $value;
    }
}
