<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\Openid;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ResponseException;
use Jose\Component\Checker\AlgorithmChecker;
use Jose\Component\Checker\AudienceChecker;
use Jose\Component\Checker\ClaimCheckerManager;
use Jose\Component\Checker\ExpirationTimeChecker;
use Jose\Component\Checker\HeaderCheckerManager;
use Jose\Component\Checker\IssuedAtChecker;
use Jose\Component\Checker\IssuerChecker;
use Jose\Component\Checker\NotBeforeChecker;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Core\JWKSet;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\Algorithm\ES384;
use Jose\Component\Signature\Algorithm\ES512;
use Jose\Component\Signature\Algorithm\PS256;
use Jose\Component\Signature\Algorithm\PS384;
use Jose\Component\Signature\Algorithm\PS512;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\Algorithm\RS384;
use Jose\Component\Signature\Algorithm\RS512;
use Jose\Component\Signature\JWSLoader;
use Jose\Component\Signature\JWSTokenSupport;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Jose\Component\Signature\Serializer\JWSSerializerManager;
use JsonException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

use function array_key_exists;
use function array_unshift;
use function base64_decode;
use function base64_encode;
use function explode;
use function hash;
use function hash_equals;
use function http_build_query;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function random_bytes;
use function rtrim;
use function sha1;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strtr;
use function urlencode;

/**
 * OpenID Connect relying-party client (discovery, authorization URL, code exchange,
 * ID token validation, userinfo).
 */
class Client
{
    public const CACHE_TTL = 3600;

    private const int HTTP_TIMEOUT = 10;
    private const int CONNECT_TIMEOUT = 5;
    private const int CLOCK_LEEWAY = 60;

    /**
     * The only signature algorithms ever accepted: never "none", HS* or RSA1_5.
     */
    private const array ALLOWED_ALGORITHMS = [
        'RS256', 'RS384', 'RS512',
        'PS256', 'PS384', 'PS512',
        'ES256', 'ES384', 'ES512',
    ];

    public function __construct(
        private readonly string $issuer,
        private readonly string $clientId,
        #[SensitiveParameter]
        private readonly string $clientSecret,
        private readonly ClientInterface $http,
        private readonly CacheInterface $cache,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
    }

    /**
     * @throws OpenidException
     */
    public function getMetadata(): ProviderMetadata
    {
        try {
            /** @var array<array-key, mixed> $doc */
            $doc = $this->cache->get(
                'openid_discovery_' . sha1($this->issuer),
                function (ItemInterface $item): array {
                    $item->expiresAfter(self::CACHE_TTL);

                    $doc = $this->fetchDiscoveryDocument();
                    // Validate before caching: a rejected document must never be cached.
                    $this->validateDiscovery($doc);

                    return $doc;
                }
            );
        } catch (OpenidException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new OpenidException('OpenID Connect discovery failed: ' . $e->getMessage(), 0, $e);
        }

        return $this->validateDiscovery($doc);
    }

    /**
     * @param string[] $scopes
     *
     * @throws OpenidException
     */
    public function buildAuthorizationUrl(
        string $redirectUri,
        array $scopes,
        string $state,
        #[SensitiveParameter]
        string $nonce,
        #[SensitiveParameter]
        string $codeVerifier,
    ): string {
        if (!in_array('openid', $scopes, true)) {
            array_unshift($scopes, 'openid');
        }

        $endpoint = $this->getMetadata()->authorizationEndpoint;
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $scopes),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::codeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ], '', '&', \PHP_QUERY_RFC3986);

        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $query;
    }

    /**
     * 32 random bytes, base64url without padding.
     */
    public static function generateRandomToken(): string
    {
        return self::base64UrlEncode(random_bytes(32));
    }

    /**
     * PKCE S256 code challenge (RFC 7636).
     */
    public static function codeChallenge(#[SensitiveParameter] string $verifier): string
    {
        return self::base64UrlEncode(hash('sha256', $verifier, true));
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Exchanges an authorization code for tokens (PKCE verifier included).
     *
     * @return array<array-key, mixed>
     *
     * @throws OpenidException
     */
    public function exchangeCode(
        #[SensitiveParameter]
        string $code,
        string $redirectUri,
        #[SensitiveParameter]
        string $codeVerifier,
    ): array {
        $metadata = $this->getMetadata();

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ];
        $headers = ['Accept' => 'application/json'];

        $methods = $metadata->tokenEndpointAuthMethods;
        if ([] === $methods || in_array('client_secret_basic', $methods, true)) {
            // RFC 6749 section 2.3.1: id and secret are form-urlencoded before Base64.
            $headers['Authorization'] = 'Basic ' . base64_encode(
                urlencode($this->clientId) . ':' . urlencode($this->clientSecret)
            );
        } else {
            $form['client_id'] = $this->clientId;
            $form['client_secret'] = $this->clientSecret;
        }

        $tokens = $this->requestJson('POST', $metadata->tokenEndpoint, 'token', [
            'headers' => $headers,
            'form_params' => $form,
        ]);

        foreach (['id_token', 'access_token'] as $field) {
            if (!isset($tokens[$field]) || !is_string($tokens[$field]) || '' === $tokens[$field]) {
                throw new OpenidException(sprintf('OpenID Connect token response: "%s" is missing or invalid.', $field));
            }
        }

        return $tokens;
    }

    /**
     * Verifies the ID token (signature, iss, aud, azp, exp, iat, nbf, nonce, sub) and returns its claims.
     *
     * @return array<array-key, mixed>
     *
     * @throws OpenidException
     */
    public function validateIdToken(
        #[SensitiveParameter]
        string $idToken,
        #[SensitiveParameter]
        string $expectedNonce,
    ): array {
        if ('' === $expectedNonce) {
            throw new OpenidException('OpenID Connect expected nonce must not be empty.');
        }

        $this->getMetadata();

        try {
            $kid = self::peekKeyId($idToken);
            $refreshed = false;
            $jwks = $this->getJwks(false);
            if (null !== $kid && [] === self::keysWithId($jwks, $kid)) {
                // Possible key rotation: refresh the key set once, bypassing the cache.
                $jwks = $this->getJwks(true);
                $refreshed = true;
            }

            try {
                $result = $this->createLoader()->loadAndVerify($idToken, self::verificationKeys($jwks, $kid));
            } catch (OpenidException $e) {
                throw $e;
            } catch (Throwable $e) {
                if ($refreshed) {
                    throw $e;
                }
                // Key rotated without a kid change (or no kid at all): refresh once and retry once.
                $result = $this->createLoader()->loadAndVerify($idToken, self::verificationKeys($this->getJwks(true), $kid));
            }
            $claims = json_decode($result->getJws()->getPayload() ?? '', true, 512, \JSON_THROW_ON_ERROR);
            if (!is_array($claims)) {
                throw new OpenidException('OpenID Connect ID token payload is not a JSON object.');
            }

            new ClaimCheckerManager([
                new IssuerChecker([$this->issuer]),
                new AudienceChecker($this->clientId),
                new ExpirationTimeChecker($this->clock, self::CLOCK_LEEWAY),
                new IssuedAtChecker($this->clock, self::CLOCK_LEEWAY),
                // Optional claim: checked only when present.
                new NotBeforeChecker($this->clock, self::CLOCK_LEEWAY),
            ])->check($claims, ['iss', 'sub', 'aud', 'exp', 'iat', 'nonce']);
        } catch (OpenidException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new OpenidException('OpenID Connect ID token validation failed: ' . self::describe($e), 0, $e);
        }

        if (array_key_exists('azp', $claims) && $claims['azp'] !== $this->clientId) {
            throw new OpenidException('OpenID Connect ID token "azp" does not match the client id.');
        }
        if (!is_string($claims['nonce']) || !hash_equals($expectedNonce, $claims['nonce'])) {
            throw new OpenidException('OpenID Connect ID token nonce mismatch.');
        }
        if (!is_string($claims['sub']) || '' === $claims['sub']) {
            throw new OpenidException('OpenID Connect ID token "sub" is missing or invalid.');
        }

        return $claims;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws OpenidException
     */
    public function fetchUserInfo(
        #[SensitiveParameter]
        string $accessToken,
    ): array {
        $endpoint = $this->getMetadata()->userinfoEndpoint;
        if (null === $endpoint) {
            throw new OpenidException('The provider does not advertise a userinfo endpoint.');
        }

        return $this->requestJson('GET', $endpoint, 'userinfo', [
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
            ],
        ]);
    }

    /**
     * Returns the JWKS, cached. An invalid key set is never cached.
     *
     * @throws OpenidException
     */
    private function getJwks(bool $forceRefresh): JWKSet
    {
        $cacheKey = 'openid_jwks_' . sha1($this->issuer);
        if ($forceRefresh) {
            try {
                $this->cache->delete($cacheKey);
            } catch (Throwable) {
                // Best effort: the callback below still validates what it stores.
            }
        }

        try {
            /** @var array<array-key, mixed> $data */
            $data = $this->cache->get($cacheKey, function (ItemInterface $item): array {
                $item->expiresAfter(self::CACHE_TTL);

                $data = $this->requestJson('GET', $this->getMetadata()->jwksUri, 'JWKS', [
                    'headers' => ['Accept' => 'application/json'],
                ]);
                // Validate before caching.
                JWKSet::createFromKeyData($data);

                return $data;
            });

            return JWKSet::createFromKeyData($data);
        } catch (OpenidException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new OpenidException('OpenID Connect JWKS is invalid: ' . self::describe($e), 0, $e);
        }
    }

    /**
     * Keys allowed to verify the token: only those carrying its kid, when it has one.
     *
     * @throws OpenidException When the token's kid is not in the key set
     */
    private static function verificationKeys(JWKSet $jwks, ?string $kid): JWKSet
    {
        if (null === $kid) {
            return $jwks;
        }

        $candidates = self::keysWithId($jwks, $kid);
        if ([] === $candidates) {
            throw new OpenidException('OpenID Connect ID token "kid" is not present in the provider JWKS.');
        }

        return new JWKSet($candidates);
    }

    /**
     * @return JWK[]
     */
    private static function keysWithId(JWKSet $jwks, string $kid): array
    {
        $keys = [];
        foreach ($jwks->all() as $key) {
            if ($key->has('kid') && $key->get('kid') === $kid) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Reason of a failure, loggable: web-token messages carry no token values ("Bad audience."),
     * any other exception type is reduced to its class name.
     */
    private static function describe(Throwable $e): string
    {
        if (!str_starts_with($e::class, 'Jose\\')) {
            return $e::class;
        }

        $reason = $e->getMessage();
        $prev = $e->getPrevious();
        if (null !== $prev && str_starts_with($prev::class, 'Jose\\')) {
            $reason .= ' ' . $prev->getMessage();
        }

        return $reason;
    }

    private function createLoader(): JWSLoader
    {
        return new JWSLoader(
            new JWSSerializerManager([new CompactSerializer()]),
            new JWSVerifier(new AlgorithmManager([
                new RS256(), new RS384(), new RS512(),
                new PS256(), new PS384(), new PS512(),
                new ES256(), new ES384(), new ES512(),
            ])),
            new HeaderCheckerManager([new AlgorithmChecker(self::ALLOWED_ALGORITHMS)], [new JWSTokenSupport()]),
        );
    }

    /**
     * Reads the "kid" of the (still unverified) token header, used only to decide whether the JWKS
     * must be refreshed. Never trusted for anything else.
     */
    private static function peekKeyId(#[SensitiveParameter] string $token): ?string
    {
        $header = json_decode(
            (string) base64_decode(strtr(explode('.', $token, 2)[0], '-_', '+/'), true),
            true
        );

        return is_array($header) && isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : null;
    }

    /**
     * Single HTTP entry point for the token, JWKS and userinfo requests.
     *
     * The URL always comes from the provider metadata, whose endpoints ProviderMetadata::fromArray() has validated
     * (absolute https URLs, http only on localhost); never from user input.
     *
     * @param array<string, mixed> $options
     *
     * @return array<array-key, mixed>
     *
     * @throws OpenidException
     */
    private function requestJson(string $method, string $url, string $what, array $options): array
    {
        $options += [
            'timeout' => self::HTTP_TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'allow_redirects' => false,
        ];

        try {
            $response = $this->http->request($method, $url, $options);
        } catch (ResponseException $e) {
            // The message is deliberately limited to the status code: bodies may echo secrets.
            throw new OpenidException(sprintf('OpenID Connect %s request failed (HTTP %d).', $what, $e->getResponse()->getStatusCode()));
        } catch (GuzzleException) {
            throw new OpenidException(sprintf('OpenID Connect %s request failed.', $what));
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new OpenidException(sprintf('OpenID Connect %s request failed (HTTP %d).', $what, $response->getStatusCode()));
        }

        try {
            $data = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new OpenidException(sprintf('OpenID Connect %s response is not valid JSON.', $what));
        }

        if (!is_array($data)) {
            throw new OpenidException(sprintf('OpenID Connect %s response is not a JSON object.', $what));
        }

        return $data;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws OpenidException
     */
    private function fetchDiscoveryDocument(): array
    {
        // The trailing slash is dropped only to build the well-known URL.
        $url = rtrim($this->issuer, '/') . '/.well-known/openid-configuration';

        try {
            $response = $this->http->request('GET', $url, [
                'headers' => ['Accept' => 'application/json'],
                'timeout' => self::HTTP_TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'allow_redirects' => false,
            ]);
            $doc = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (GuzzleException|JsonException $e) {
            throw new OpenidException('OpenID Connect discovery request failed: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($doc)) {
            throw new OpenidException('OpenID Connect discovery document is not a JSON object.');
        }

        return $doc;
    }

    /**
     * @param array<array-key, mixed> $doc
     *
     * @throws OpenidException
     */
    private function validateDiscovery(array $doc): ProviderMetadata
    {
        $metadata = ProviderMetadata::fromArray($doc);

        // Byte-for-byte comparison with the configured issuer.
        if ($metadata->issuer !== $this->issuer) {
            throw new OpenidException('OpenID Connect discovery issuer does not match the configured issuer.');
        }

        return $metadata;
    }
}
