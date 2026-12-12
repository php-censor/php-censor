<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\Openid;

use DateTimeImmutable;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPCensor\Security\Authentication\Openid\Client;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function array_filter;
use function array_merge;
use function base64_encode;
use function count;
use function get_object_vars;
use function json_encode;
use function parse_str;
use function parse_url;
use function rtrim;
use function str_repeat;
use function strtr;

/**
 * @internal
 */
#[CoversNothing]
class ClientTest extends TestCase
{
    private const string ISSUER = 'https://idp.test/app/';

    /**
     * @var array<int, array{request: RequestInterface}>
     */
    private array $history = [];

    /**
     * @param array<int, mixed> $responses
     */
    private function createClient(array $responses, string $issuer = self::ISSUER): Client
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client(
            $issuer,
            'client-id',
            'client-secret',
            new HttpClient(['handler' => $stack]),
            new ArrayAdapter(),
            new FrozenClock(new DateTimeImmutable('2026-12-04T10:00:00Z')),
        );
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function discoveryDocument(array $override = []): array
    {
        return array_merge([
            'issuer' => self::ISSUER,
            'authorization_endpoint' => 'https://idp.test/app/authorize',
            'token_endpoint' => 'https://idp.test/app/token',
            'jwks_uri' => 'https://idp.test/app/jwks',
        ], $override);
    }

    /**
     * @param array<string, mixed> $doc
     */
    private function jsonResponse(array $doc): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($doc, \JSON_THROW_ON_ERROR));
    }

    public function testDiscoveryFetchesWellKnownOnceAndCaches(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        $first = $client->getMetadata();
        $second = $client->getMetadata();

        $this->assertCount(1, $this->history);
        $this->assertSame(
            'https://idp.test/app/.well-known/openid-configuration',
            (string) $this->history[0]['request']->getUri()
        );
        $this->assertSame(self::ISSUER, $first->issuer);
        $this->assertSame('https://idp.test/app/token', $first->tokenEndpoint);
        $this->assertSame('https://idp.test/app/jwks', $first->jwksUri);
        $this->assertNull($first->userinfoEndpoint);
        $this->assertSame([], $first->tokenEndpointAuthMethods);
        // The cache adapter may serialize values, so object identity is not guaranteed: compare the data instead.
        $this->assertSame(get_object_vars($first), get_object_vars($second));
    }

    public function testDiscoveryKeepsTrailingSlashIssuer(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        $this->assertSame('https://idp.test/app/', $client->getMetadata()->issuer);
    }

    public function testDiscoveryWithoutTrailingSlashIssuer(): void
    {
        $client = $this->createClient(
            [$this->jsonResponse($this->discoveryDocument(['issuer' => 'https://idp.test/app']))],
            'https://idp.test/app',
        );

        $this->assertSame('https://idp.test/app', $client->getMetadata()->issuer);
        $this->assertSame(
            'https://idp.test/app/.well-known/openid-configuration',
            (string) $this->history[0]['request']->getUri()
        );
    }

    #[DataProvider('provideDiscoveryRejectsIssuerMismatchCases')]
    public function testDiscoveryRejectsIssuerMismatch(string $discovered): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument(['issuer' => $discovered]))]);

        $this->expectException(OpenidException::class);
        $this->expectExceptionMessageMatches('/issuer does not match/');
        $client->getMetadata();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideDiscoveryRejectsIssuerMismatchCases(): iterable
    {
        return [
            'no trailing slash' => ['https://idp.test/app'],
            'other host' => ['https://evil.test/'],
        ];
    }

    public function testRejectedDiscoveryIsNotCached(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument(['issuer' => 'https://evil.test/'])),
            $this->jsonResponse($this->discoveryDocument()),
        ]);

        try {
            $client->getMetadata();
            $this->fail('Expected OpenidException');
        } catch (OpenidException) {
        }

        $this->assertSame(self::ISSUER, $client->getMetadata()->issuer);
        $this->assertCount(2, $this->history);
    }

    public function testDiscoveryDisablesRedirects(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);
        $client->getMetadata();

        $this->assertFalse($this->history[0]['options']['allow_redirects']);
    }

    #[DataProvider('provideDiscoveryRejectsMissingEndpointsCases')]
    public function testDiscoveryRejectsMissingEndpoints(string $field): void
    {
        $doc = $this->discoveryDocument();
        unset($doc[$field]);
        $client = $this->createClient([$this->jsonResponse($doc)]);

        $this->expectException(OpenidException::class);
        $client->getMetadata();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideDiscoveryRejectsMissingEndpointsCases(): iterable
    {
        return [
            'issuer' => ['issuer'],
            'authorization_endpoint' => ['authorization_endpoint'],
            'token_endpoint' => ['token_endpoint'],
            'jwks_uri' => ['jwks_uri'],
        ];
    }

    public function testDiscoveryRejectsNonStringEndpoint(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument(['token_endpoint' => ['x']]))]);

        $this->expectException(OpenidException::class);
        $client->getMetadata();
    }

    #[DataProvider('provideDiscoveryRejectsUnsafeEndpointCases')]
    public function testDiscoveryRejectsUnsafeEndpoint(string $field, string $url): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument([$field => $url]))]);

        $this->expectException(OpenidException::class);
        $this->expectExceptionMessageMatches('/' . $field . '/');
        $client->getMetadata();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideDiscoveryRejectsUnsafeEndpointCases(): iterable
    {
        $fields = ['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint'];
        $urls = [
            'http' => 'http://idp.test/app/x',
            'relative' => '/app/x',
            'no scheme' => 'idp.test/app/x',
            'no host' => 'https:///app/x',
            'javascript' => 'javascript:alert(1)',
            'http lookalike' => 'http://localhost.evil.test/x',
        ];

        $cases = [];
        foreach ($fields as $field) {
            foreach ($urls as $name => $url) {
                $cases[$field . ' ' . $name] = [$field, $url];
            }
        }

        return $cases;
    }

    public function testDiscoveryAcceptsHttpEndpointsOnLocalhost(): void
    {
        $issuer = 'http://localhost:9000/realms/test';
        $client = $this->createClient([$this->jsonResponse([
            'issuer' => $issuer,
            'authorization_endpoint' => 'http://localhost:9000/auth',
            'token_endpoint' => 'http://127.0.0.1:9000/token',
            'jwks_uri' => 'HTTP://LOCALHOST/jwks',
            'userinfo_endpoint' => 'http://localhost/userinfo',
        ])], $issuer);

        $metadata = $client->getMetadata();

        $this->assertSame('http://localhost:9000/auth', $metadata->authorizationEndpoint);
        $this->assertSame('http://127.0.0.1:9000/token', $metadata->tokenEndpoint);
        $this->assertSame('http://localhost/userinfo', $metadata->userinfoEndpoint);
    }

    public function testDiscoveryNetworkErrorThrowsOpenidException(): void
    {
        $client = $this->createClient([new ConnectException('boom', new Request('GET', self::ISSUER))]);

        $this->expectException(OpenidException::class);
        $client->getMetadata();
    }

    public function testDiscoveryInvalidJsonThrowsOpenidException(): void
    {
        $client = $this->createClient([new Response(200, [], 'not json')]);

        $this->expectException(OpenidException::class);
        $client->getMetadata();
    }

    public function testDiscoveryHttpErrorThrowsOpenidException(): void
    {
        $client = $this->createClient([new Response(500, [], 'oops')]);

        $this->expectException(OpenidException::class);
        $client->getMetadata();
    }

    public function testDiscoveryExposesOptionalFields(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument([
            'userinfo_endpoint' => 'https://idp.test/app/userinfo',
            'token_endpoint_auth_methods_supported' => ['client_secret_post'],
        ]))]);

        $metadata = $client->getMetadata();
        $this->assertSame('https://idp.test/app/userinfo', $metadata->userinfoEndpoint);
        $this->assertSame(['client_secret_post'], $metadata->tokenEndpointAuthMethods);
    }

    public function testBuildAuthorizationUrlContainsPkceAndNonce(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);
        $verifier = Client::generateRandomToken();

        $url = $client->buildAuthorizationUrl(
            'https://ci.test/session/openid-callback/idp',
            ['openid', 'email', 'profile'],
            'state-1',
            'nonce-1',
            $verifier,
        );
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);

        $this->assertSame('https://idp.test/app/authorize', $parts['scheme'] . '://' . $parts['host'] . $parts['path']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('https://ci.test/session/openid-callback/idp', $query['redirect_uri']);
        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame('state-1', $query['state']);
        $this->assertSame('nonce-1', $query['nonce']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(Client::codeChallenge($verifier), $query['code_challenge']);
        $this->assertStringNotContainsString($verifier, $url);
    }

    public function testBuildAuthorizationUrlAddsOpenidScope(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        $url = $client->buildAuthorizationUrl('https://ci.test/cb', ['email'], 's', 'n', 'v');
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        $this->assertSame('openid email', $query['scope']);
    }

    public function testBuildAuthorizationUrlKeepsExistingQuery(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument([
            'authorization_endpoint' => 'https://idp.test/app/authorize?tenant=abc',
        ]))]);

        $url = $client->buildAuthorizationUrl('https://ci.test/cb', ['openid'], 's', 'n', 'v');
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        $this->assertSame('abc', $query['tenant']);
        $this->assertSame('code', $query['response_type']);
        $this->assertStringContainsString('authorize?tenant=abc&', $url);
    }

    public function testCodeChallengeMatchesRfc7636Vector(): void
    {
        $this->assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            Client::codeChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk')
        );
    }

    public function testGenerateRandomTokenIsBase64UrlWithoutPadding(): void
    {
        $token = Client::generateRandomToken();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        $this->assertNotSame($token, Client::generateRandomToken());
    }

    private const int NOW = 1796378400; // 2026-12-04T10:00:00Z

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function claims(array $override = []): array
    {
        return array_merge([
            'iss' => self::ISSUER,
            'sub' => 'user-1',
            'aud' => 'client-id',
            'exp' => self::NOW + 300,
            'iat' => self::NOW - 10,
            'nonce' => 'the-nonce',
        ], $override);
    }

    private function validate(string $token, array $jwks = []): array
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse($jwks ?: TestKeys::publicJwks()),
            // Served if a failed signature check refreshes the key set.
            $this->jsonResponse($jwks ?: TestKeys::publicJwks()),
        ]);

        return $client->validateIdToken($token, 'the-nonce');
    }

    private function assertRejected(string $token, ?array $jwks = null): void
    {
        try {
            $this->validate($token, $jwks ?? []);
            $this->fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            $this->assertStringNotContainsString($token, $e->getMessage());
            $this->assertStringNotContainsString('the-nonce', $e->getMessage());
        }
    }

    public function testExchangeCodeSendsVerifierAndBasicAuth(): void
    {
        $client = new Client(
            self::ISSUER,
            'client',
            'a b:c',
            $this->createHttp([
                $this->jsonResponse($this->discoveryDocument()),
                $this->jsonResponse(['id_token' => 'x.y.z', 'access_token' => 'at']),
            ]),
            new ArrayAdapter(),
            new FrozenClock(new DateTimeImmutable('2026-12-04T10:00:00Z')),
        );

        $result = $client->exchangeCode('the-code', 'https://ci.test/cb', 'the-verifier');

        $this->assertSame('at', $result['access_token']);
        $request = $this->history[1]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://idp.test/app/token', (string) $request->getUri());
        $this->assertSame('Basic ' . base64_encode('client:a+b%3Ac'), $request->getHeaderLine('Authorization'));
        parse_str((string) $request->getBody(), $body);
        $this->assertSame('authorization_code', $body['grant_type']);
        $this->assertSame('the-code', $body['code']);
        $this->assertSame('https://ci.test/cb', $body['redirect_uri']);
        $this->assertSame('the-verifier', $body['code_verifier']);
        $this->assertArrayNotHasKey('client_secret', $body);
    }

    public function testExchangeCodeUsesPostAuthWhenOnlyPostAdvertised(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument([
                'token_endpoint_auth_methods_supported' => ['client_secret_post'],
            ])),
            $this->jsonResponse(['id_token' => 'x.y.z', 'access_token' => 'at']),
        ]);

        $client->exchangeCode('the-code', 'https://ci.test/cb', 'the-verifier');

        $request = $this->history[1]['request'];
        $this->assertSame('', $request->getHeaderLine('Authorization'));
        parse_str((string) $request->getBody(), $body);
        $this->assertSame('client-id', $body['client_id']);
        $this->assertSame('client-secret', $body['client_secret']);
    }

    public function testExchangeCodeErrorResponseThrows(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            new Response(400, [], '{"error":"invalid_grant","error_description":"leaky-body-text"}'),
        ]);

        try {
            $client->exchangeCode('the-code', 'https://ci.test/cb', 'the-verifier');
            $this->fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            $this->assertStringNotContainsString('the-code', $e->getMessage());
            $this->assertStringNotContainsString('the-verifier', $e->getMessage());
            $this->assertStringNotContainsString('invalid_grant', $e->getMessage());
            $this->assertStringNotContainsString('leaky-body-text', $e->getMessage());
        }
    }

    public function testExchangeCodeMissingIdTokenThrows(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(['access_token' => 'at']),
        ]);

        $this->expectException(OpenidException::class);
        $client->exchangeCode('the-code', 'https://ci.test/cb', 'the-verifier');
    }

    public function testValidRs256IdTokenReturnsClaims(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims(['email' => 'a@b.c'])));

        $this->assertSame('user-1', $claims['sub']);
        $this->assertSame('a@b.c', $claims['email']);
    }

    public function testValidEs256IdTokenReturnsClaims(): void
    {
        $claims = $this->validate(
            TestKeys::sign($this->claims(), 'ec1', 'ES256'),
            TestKeys::publicJwks(['ec1'])
        );

        $this->assertSame('user-1', $claims['sub']);
    }

    public function testJwksKeyWithoutAlgAccepted(): void
    {
        $claims = $this->validate(
            TestKeys::sign($this->claims()),
            TestKeys::publicJwks(['rsa1'], true)
        );

        $this->assertSame('user-1', $claims['sub']);
    }

    public function testJwksKeyDeclaringAlgRejectsTokenWithDifferentAlg(): void
    {
        // The key declares RS256: a PS256-signed token must not verify against it.
        $this->assertRejected(TestKeys::sign($this->claims(), 'rsa1', 'PS256'));
    }

    public function testRejectsEmptyExpectedNonce(): void
    {
        $client = $this->createClient([]);

        $this->expectException(OpenidException::class);
        $client->validateIdToken(TestKeys::sign($this->claims()), '');
    }

    public function testRejectionReasonIsReportedWithoutClaimValues(): void
    {
        try {
            $this->validate(TestKeys::sign($this->claims(['aud' => 'secret-other-audience'])));
            $this->fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            $this->assertStringContainsString('Bad audience', $e->getMessage());
            $this->assertStringNotContainsString('secret-other-audience', $e->getMessage());
        }
    }

    public function testKidMatchingOnlyKeyWithOtherIdIsNotUsed(): void
    {
        // Token says kid=rsa2 but the JWKS only has rsa1 (even though rsa1 could verify it).
        $token = TestKeys::sign($this->claims(), 'rsa1', 'RS256', ['kid' => 'rsa2']);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            $this->fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            $this->assertStringContainsString('kid', $e->getMessage());
            $this->assertSame(2, $this->countJwksRequests());
        }
    }

    public function testTokenWithoutKidSignedByRotatedKeyRefreshesJwksOnce(): void
    {
        // Cached key set still holds rsa1 only; the IdP now signs with rsa2 and sends no kid.
        $token = TestKeys::sign($this->claims(), 'rsa2', 'RS256', ['kid' => null]);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa2'])),
        ]);

        $claims = $client->validateIdToken($token, 'the-nonce');

        $this->assertSame('user-1', $claims['sub']);
        $this->assertSame(2, $this->countJwksRequests());
    }

    public function testBadClaimNeverRefreshesJwks(): void
    {
        $token = TestKeys::sign($this->claims(['aud' => 'someone-else']));
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            $this->fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            $this->assertStringContainsString('Bad audience', $e->getMessage());
            $this->assertSame(1, $this->countJwksRequests());
        }
    }

    public function testBadSignatureAfterRefreshFailsWithExactlyOneRefetch(): void
    {
        // Signed with rsa2, header claims rsa1: no key set can verify it.
        $token = TestKeys::sign($this->claims(), 'rsa2', 'RS256', ['kid' => 'rsa1']);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            $this->fail('Expected OpenidException.');
        } catch (OpenidException) {
            $this->assertSame(2, $this->countJwksRequests());
        }
    }

    public function testBadSignatureAfterKidRefreshDoesNotRefetchAgain(): void
    {
        // Unknown kid forces the first refresh; the verification failure that follows must not fetch again.
        $token = TestKeys::sign($this->claims(), 'rsa1', 'RS256', ['kid' => 'rsa2']);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1', 'rsa2'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1', 'rsa2'])),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            $this->fail('Expected OpenidException.');
        } catch (OpenidException) {
            $this->assertSame(2, $this->countJwksRequests());
        }
    }

    public function testAudienceArrayWithClientIdAccepted(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims(['aud' => ['other', 'client-id'], 'azp' => 'client-id'])));

        $this->assertSame('user-1', $claims['sub']);
    }

    public function testRejectsBadSignature(): void
    {
        // Signed with rsa2, verified against rsa1's public key (same kid in the header).
        $token = TestKeys::sign($this->claims(), 'rsa2', 'RS256', ['kid' => 'rsa1']);

        $this->assertRejected($token);
    }

    public function testRejectsAlgNone(): void
    {
        // A "none" key in the JWKS would make the token verify if "none" were ever registered.
        $jwks = TestKeys::publicJwks();
        $jwks['keys'][] = ['kty' => 'none', 'alg' => 'none', 'use' => 'sig'];

        $this->assertRejected(TestKeys::unsignedToken($this->claims()), $jwks);
    }

    public function testRejectsHs256(): void
    {
        $secret = str_repeat('s', 32);
        // The secret is published as an oct key: the token would verify if HS256 were ever allowed.
        $jwks = TestKeys::publicJwks();
        $jwks['keys'][] = ['kty' => 'oct', 'k' => rtrim(strtr(base64_encode($secret), '+/', '-_'), '=')];
        $client = new Client(
            self::ISSUER,
            'client-id',
            $secret,
            $this->createHttp([
                $this->jsonResponse($this->discoveryDocument()),
                $this->jsonResponse($jwks),
                $this->jsonResponse($jwks),
            ]),
            new ArrayAdapter(),
            new FrozenClock(new DateTimeImmutable('2026-12-04T10:00:00Z')),
        );

        $this->expectException(OpenidException::class);
        $client->validateIdToken(TestKeys::signHmac($this->claims(), $secret), 'the-nonce');
    }

    public function testRejectsWrongIssuer(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['iss' => 'https://evil.test/app/'])));
    }

    public function testRejectsIssuerWithoutTrailingSlash(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['iss' => 'https://idp.test/app'])));
    }

    public function testRejectsWrongAudience(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['aud' => 'someone-else'])));
    }

    public function testRejectsAzpMismatch(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['azp' => 'someone-else'])));
    }

    public function testRejectsExpired(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['exp' => self::NOW - 61])));
    }

    public function testAcceptsWithinLeeway(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims(['exp' => self::NOW - 30])));

        $this->assertSame('user-1', $claims['sub']);
    }

    public function testRejectsNotBeforeInTheFuture(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['nbf' => self::NOW + 61])));
    }

    public function testAcceptsNotBeforeWithinLeeway(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims(['nbf' => self::NOW + 30])));

        $this->assertSame(self::NOW + 30, $claims['nbf']);
    }

    public function testAcceptsMissingNotBefore(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims()));

        $this->assertArrayNotHasKey('nbf', $claims);
    }

    public function testJwksKeyForEncryptionIsNotUsedToVerify(): void
    {
        // Right kid, right key material, but published for encryption only.
        $jwks = TestKeys::publicJwks();
        $jwks['keys'][0]['use'] = 'enc';

        try {
            $this->validate(TestKeys::sign($this->claims()), $jwks);
            $this->fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            // Rejected by web-token's key usage check, not by some unrelated failure.
            $this->assertStringContainsString('Key cannot be used to sign or verify a signature', $e->getMessage());
            $this->assertStringNotContainsString('the-nonce', $e->getMessage());
        }
    }

    public function testRejectsIssuedInTheFuture(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['iat' => self::NOW + 61])));
    }

    #[DataProvider('provideRejectsMissingMandatoryClaimCases')]
    public function testRejectsMissingMandatoryClaim(string $claim): void
    {
        $claims = $this->claims();
        unset($claims[$claim]);

        $this->assertRejected(TestKeys::sign($claims));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideRejectsMissingMandatoryClaimCases(): iterable
    {
        return [
            'exp' => ['exp'],
            'iat' => ['iat'],
            'nonce' => ['nonce'],
            'sub' => ['sub'],
            'iss' => ['iss'],
            'aud' => ['aud'],
        ];
    }

    public function testRejectsWrongNonce(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['nonce' => 'other-nonce'])));
    }

    public function testRejectsEmptyOrNonStringSub(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['sub' => ''])));
        $this->assertRejected(TestKeys::sign($this->claims(['sub' => 42])));
    }

    public function testRejectsGarbageToken(): void
    {
        $this->assertRejected('not-a-jwt');
    }

    public function testUnknownKidRefreshesJwksOnce(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1', 'rsa2'])),
        ]);

        $client->validateIdToken(TestKeys::sign($this->claims()), 'the-nonce');
        $claims = $client->validateIdToken(TestKeys::sign($this->claims(), 'rsa2'), 'the-nonce');

        $this->assertSame('user-1', $claims['sub']);
        $this->assertSame(2, $this->countJwksRequests());

        // The fresh set was stored: no further request.
        $client->validateIdToken(TestKeys::sign($this->claims(), 'rsa2'), 'the-nonce');
        $this->assertSame(2, $this->countJwksRequests());
    }

    public function testUnknownKidAfterRefreshFails(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1'])),
        ]);

        $client->validateIdToken(TestKeys::sign($this->claims()), 'the-nonce');

        try {
            $client->validateIdToken(TestKeys::sign($this->claims(), 'rsa2'), 'the-nonce');
            $this->fail('Expected OpenidException.');
        } catch (OpenidException) {
            $this->assertSame(2, $this->countJwksRequests());
        }
    }

    public function testInvalidJwksIsNotCached(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(['nope' => true]),
            $this->jsonResponse(TestKeys::publicJwks()),
        ]);

        try {
            $client->validateIdToken(TestKeys::sign($this->claims()), 'the-nonce');
            $this->fail('Expected OpenidException.');
        } catch (OpenidException) {
        }

        $claims = $client->validateIdToken(TestKeys::sign($this->claims()), 'the-nonce');
        $this->assertSame('user-1', $claims['sub']);
    }

    public function testFetchUserInfoSendsBearer(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument(['userinfo_endpoint' => 'https://idp.test/app/userinfo'])),
            $this->jsonResponse(['sub' => 'user-1', 'email' => 'a@b.c']),
        ]);

        $info = $client->fetchUserInfo('the-access-token');

        $this->assertSame('a@b.c', $info['email']);
        $request = $this->history[1]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://idp.test/app/userinfo', (string) $request->getUri());
        $this->assertSame('Bearer the-access-token', $request->getHeaderLine('Authorization'));
    }

    public function testFetchUserInfoWithoutEndpointThrows(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        $this->expectException(OpenidException::class);
        $client->fetchUserInfo('the-access-token');
    }

    private function countJwksRequests(): int
    {
        return count(array_filter(
            $this->history,
            static fn (array $entry): bool => 'https://idp.test/app/jwks' === (string) $entry['request']->getUri()
        ));
    }

    /**
     * @param array<int, mixed> $responses
     */
    private function createHttp(array $responses): HttpClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new HttpClient(['handler' => $stack]);
    }
}
