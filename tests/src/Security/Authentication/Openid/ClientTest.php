<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\Openid;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPCensor\Security\Authentication\Openid\Client;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @package    PHP Censor
 * @subpackage Application
 */
class ClientTest extends TestCase
{
    private const string ISSUER = 'https://idp.test/app/';

    /**
     * @var array<int, array{request: \Psr\Http\Message\RequestInterface}>
     */
    private array $history = [];

    /**
     * @param array<int, mixed> $responses
     */
    private function createClient(array $responses, string $issuer = self::ISSUER): Client
    {
        $this->history = [];
        $stack         = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client(
            $issuer,
            'client-id',
            'client-secret',
            new HttpClient(['handler' => $stack]),
            new ArrayAdapter(),
            new FrozenClock(new \DateTimeImmutable('2026-12-04T10:00:00Z')),
        );
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function discoveryDocument(array $override = []): array
    {
        return \array_merge([
            'issuer'                 => self::ISSUER,
            'authorization_endpoint' => 'https://idp.test/app/authorize',
            'token_endpoint'         => 'https://idp.test/app/token',
            'jwks_uri'               => 'https://idp.test/app/jwks',
        ], $override);
    }

    /**
     * @param array<string, mixed> $doc
     */
    private function jsonResponse(array $doc): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], \json_encode($doc, JSON_THROW_ON_ERROR));
    }

    public function testDiscoveryFetchesWellKnownOnceAndCaches(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        $first  = $client->getMetadata();
        $second = $client->getMetadata();

        self::assertCount(1, $this->history);
        self::assertSame(
            'https://idp.test/app/.well-known/openid-configuration',
            (string)$this->history[0]['request']->getUri()
        );
        self::assertSame(self::ISSUER, $first->issuer);
        self::assertSame('https://idp.test/app/token', $first->tokenEndpoint);
        self::assertSame('https://idp.test/app/jwks', $first->jwksUri);
        self::assertNull($first->userinfoEndpoint);
        self::assertSame([], $first->tokenEndpointAuthMethods);
        self::assertEquals($first, $second);
    }

    public function testDiscoveryKeepsTrailingSlashIssuer(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        self::assertSame('https://idp.test/app/', $client->getMetadata()->issuer);
    }

    public function testDiscoveryWithoutTrailingSlashIssuer(): void
    {
        $client = $this->createClient(
            [$this->jsonResponse($this->discoveryDocument(['issuer' => 'https://idp.test/app']))],
            'https://idp.test/app',
        );

        self::assertSame('https://idp.test/app', $client->getMetadata()->issuer);
        self::assertSame(
            'https://idp.test/app/.well-known/openid-configuration',
            (string)$this->history[0]['request']->getUri()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mismatchedIssuers(): array
    {
        return [
            'no trailing slash' => ['https://idp.test/app'],
            'other host'        => ['https://evil.test/'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mismatchedIssuers')]
    public function testDiscoveryRejectsIssuerMismatch(string $discovered): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument(['issuer' => $discovered]))]);

        $this->expectException(OpenidException::class);
        $this->expectExceptionMessageMatches('/issuer does not match/');
        $client->getMetadata();
    }

    public function testRejectedDiscoveryIsNotCached(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument(['issuer' => 'https://evil.test/'])),
            $this->jsonResponse($this->discoveryDocument()),
        ]);

        try {
            $client->getMetadata();
            self::fail('Expected OpenidException');
        } catch (OpenidException) {
        }

        self::assertSame(self::ISSUER, $client->getMetadata()->issuer);
        self::assertCount(2, $this->history);
    }

    public function testDiscoveryDisablesRedirects(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);
        $client->getMetadata();

        self::assertFalse($this->history[0]['options']['allow_redirects']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requiredFields(): array
    {
        return [
            'issuer'                 => ['issuer'],
            'authorization_endpoint' => ['authorization_endpoint'],
            'token_endpoint'         => ['token_endpoint'],
            'jwks_uri'               => ['jwks_uri'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requiredFields')]
    public function testDiscoveryRejectsMissingEndpoints(string $field): void
    {
        $doc = $this->discoveryDocument();
        unset($doc[$field]);
        $client = $this->createClient([$this->jsonResponse($doc)]);

        $this->expectException(OpenidException::class);
        $client->getMetadata();
    }

    public function testDiscoveryRejectsNonStringEndpoint(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument(['token_endpoint' => ['x']]))]);

        $this->expectException(OpenidException::class);
        $client->getMetadata();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsafeEndpoints(): array
    {
        $fields = ['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint'];
        $urls   = [
            'http'          => 'http://idp.test/app/x',
            'relative'      => '/app/x',
            'no scheme'     => 'idp.test/app/x',
            'no host'       => 'https:///app/x',
            'javascript'    => 'javascript:alert(1)',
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

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeEndpoints')]
    public function testDiscoveryRejectsUnsafeEndpoint(string $field, string $url): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument([$field => $url]))]);

        $this->expectException(OpenidException::class);
        $this->expectExceptionMessageMatches('/' . $field . '/');
        $client->getMetadata();
    }

    public function testDiscoveryAcceptsHttpEndpointsOnLocalhost(): void
    {
        $issuer = 'http://localhost:9000/realms/test';
        $client = $this->createClient([$this->jsonResponse([
            'issuer'                 => $issuer,
            'authorization_endpoint' => 'http://localhost:9000/auth',
            'token_endpoint'         => 'http://127.0.0.1:9000/token',
            'jwks_uri'               => 'HTTP://LOCALHOST/jwks',
            'userinfo_endpoint'      => 'http://localhost/userinfo',
        ])], $issuer);

        $metadata = $client->getMetadata();

        self::assertSame('http://localhost:9000/auth', $metadata->authorizationEndpoint);
        self::assertSame('http://127.0.0.1:9000/token', $metadata->tokenEndpoint);
        self::assertSame('http://localhost/userinfo', $metadata->userinfoEndpoint);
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
            'userinfo_endpoint'                  => 'https://idp.test/app/userinfo',
            'token_endpoint_auth_methods_supported' => ['client_secret_post'],
        ]))]);

        $metadata = $client->getMetadata();
        self::assertSame('https://idp.test/app/userinfo', $metadata->userinfoEndpoint);
        self::assertSame(['client_secret_post'], $metadata->tokenEndpointAuthMethods);
    }

    public function testBuildAuthorizationUrlContainsPkceAndNonce(): void
    {
        $client   = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);
        $verifier = Client::generateRandomToken();

        $url   = $client->buildAuthorizationUrl(
            'https://ci.test/session/openid-callback/idp',
            ['openid', 'email', 'profile'],
            'state-1',
            'nonce-1',
            $verifier,
        );
        $parts = \parse_url($url);
        \parse_str($parts['query'] ?? '', $query);

        self::assertSame('https://idp.test/app/authorize', ($parts['scheme'] . '://' . $parts['host'] . $parts['path']));
        self::assertSame('code', $query['response_type']);
        self::assertSame('client-id', $query['client_id']);
        self::assertSame('https://ci.test/session/openid-callback/idp', $query['redirect_uri']);
        self::assertSame('openid email profile', $query['scope']);
        self::assertSame('state-1', $query['state']);
        self::assertSame('nonce-1', $query['nonce']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(Client::codeChallenge($verifier), $query['code_challenge']);
        self::assertStringNotContainsString($verifier, $url);
    }

    public function testBuildAuthorizationUrlAddsOpenidScope(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        $url = $client->buildAuthorizationUrl('https://ci.test/cb', ['email'], 's', 'n', 'v');
        \parse_str((string)\parse_url($url, PHP_URL_QUERY), $query);

        self::assertSame('openid email', $query['scope']);
    }

    public function testBuildAuthorizationUrlKeepsExistingQuery(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument([
            'authorization_endpoint' => 'https://idp.test/app/authorize?tenant=abc',
        ]))]);

        $url = $client->buildAuthorizationUrl('https://ci.test/cb', ['openid'], 's', 'n', 'v');
        \parse_str((string)\parse_url($url, PHP_URL_QUERY), $query);

        self::assertSame('abc', $query['tenant']);
        self::assertSame('code', $query['response_type']);
        self::assertStringContainsString('authorize?tenant=abc&', $url);
    }

    public function testCodeChallengeMatchesRfc7636Vector(): void
    {
        self::assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            Client::codeChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk')
        );
    }

    public function testGenerateRandomTokenIsBase64UrlWithoutPadding(): void
    {
        $token = Client::generateRandomToken();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        self::assertNotSame($token, Client::generateRandomToken());
    }

    private const int NOW = 1796378400; // 2026-12-04T10:00:00Z

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function claims(array $override = []): array
    {
        return \array_merge([
            'iss'   => self::ISSUER,
            'sub'   => 'user-1',
            'aud'   => 'client-id',
            'exp'   => self::NOW + 300,
            'iat'   => self::NOW - 10,
            'nonce' => 'the-nonce',
        ], $override);
    }

    /**
     * @param array<string, mixed> $claims
     */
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
            self::fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            self::assertStringNotContainsString($token, $e->getMessage());
            self::assertStringNotContainsString('the-nonce', $e->getMessage());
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
            new FrozenClock(new \DateTimeImmutable('2026-12-04T10:00:00Z')),
        );

        $result = $client->exchangeCode('the-code', 'https://ci.test/cb', 'the-verifier');

        self::assertSame('at', $result['access_token']);
        $request = $this->history[1]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://idp.test/app/token', (string)$request->getUri());
        self::assertSame('Basic ' . \base64_encode('client:a+b%3Ac'), $request->getHeaderLine('Authorization'));
        \parse_str((string)$request->getBody(), $body);
        self::assertSame('authorization_code', $body['grant_type']);
        self::assertSame('the-code', $body['code']);
        self::assertSame('https://ci.test/cb', $body['redirect_uri']);
        self::assertSame('the-verifier', $body['code_verifier']);
        self::assertArrayNotHasKey('client_secret', $body);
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
        self::assertSame('', $request->getHeaderLine('Authorization'));
        \parse_str((string)$request->getBody(), $body);
        self::assertSame('client-id', $body['client_id']);
        self::assertSame('client-secret', $body['client_secret']);
    }

    public function testExchangeCodeErrorResponseThrows(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            new Response(400, [], '{"error":"invalid_grant","error_description":"leaky-body-text"}'),
        ]);

        try {
            $client->exchangeCode('the-code', 'https://ci.test/cb', 'the-verifier');
            self::fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            self::assertStringNotContainsString('the-code', $e->getMessage());
            self::assertStringNotContainsString('the-verifier', $e->getMessage());
            self::assertStringNotContainsString('invalid_grant', $e->getMessage());
            self::assertStringNotContainsString('leaky-body-text', $e->getMessage());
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

        self::assertSame('user-1', $claims['sub']);
        self::assertSame('a@b.c', $claims['email']);
    }

    public function testValidEs256IdTokenReturnsClaims(): void
    {
        $claims = $this->validate(
            TestKeys::sign($this->claims(), 'ec1', 'ES256'),
            TestKeys::publicJwks(['ec1'])
        );

        self::assertSame('user-1', $claims['sub']);
    }

    public function testJwksKeyWithoutAlgAccepted(): void
    {
        $claims = $this->validate(
            TestKeys::sign($this->claims()),
            TestKeys::publicJwks(['rsa1'], true)
        );

        self::assertSame('user-1', $claims['sub']);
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
            self::fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            self::assertStringContainsString('Bad audience', $e->getMessage());
            self::assertStringNotContainsString('secret-other-audience', $e->getMessage());
        }
    }

    public function testKidMatchingOnlyKeyWithOtherIdIsNotUsed(): void
    {
        // Token says kid=rsa2 but the JWKS only has rsa1 (even though rsa1 could verify it).
        $token  = TestKeys::sign($this->claims(), 'rsa1', 'RS256', ['kid' => 'rsa2']);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            self::fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            self::assertStringContainsString('kid', $e->getMessage());
            self::assertSame(2, $this->countJwksRequests());
        }
    }

    public function testTokenWithoutKidSignedByRotatedKeyRefreshesJwksOnce(): void
    {
        // Cached key set still holds rsa1 only; the IdP now signs with rsa2 and sends no kid.
        $token  = TestKeys::sign($this->claims(), 'rsa2', 'RS256', ['kid' => null]);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa2'])),
        ]);

        $claims = $client->validateIdToken($token, 'the-nonce');

        self::assertSame('user-1', $claims['sub']);
        self::assertSame(2, $this->countJwksRequests());
    }

    public function testBadClaimNeverRefreshesJwks(): void
    {
        $token  = TestKeys::sign($this->claims(['aud' => 'someone-else']));
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            self::fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            self::assertStringContainsString('Bad audience', $e->getMessage());
            self::assertSame(1, $this->countJwksRequests());
        }
    }

    public function testBadSignatureAfterRefreshFailsWithExactlyOneRefetch(): void
    {
        // Signed with rsa2, header claims rsa1: no key set can verify it.
        $token  = TestKeys::sign($this->claims(), 'rsa2', 'RS256', ['kid' => 'rsa1']);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
            $this->jsonResponse(TestKeys::publicJwks()),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            self::fail('Expected OpenidException.');
        } catch (OpenidException) {
            self::assertSame(2, $this->countJwksRequests());
        }
    }

    public function testBadSignatureAfterKidRefreshDoesNotRefetchAgain(): void
    {
        // Unknown kid forces the first refresh; the verification failure that follows must not fetch again.
        $token  = TestKeys::sign($this->claims(), 'rsa1', 'RS256', ['kid' => 'rsa2']);
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument()),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1', 'rsa2'])),
            $this->jsonResponse(TestKeys::publicJwks(['rsa1', 'rsa2'])),
        ]);

        try {
            $client->validateIdToken($token, 'the-nonce');
            self::fail('Expected OpenidException.');
        } catch (OpenidException) {
            self::assertSame(2, $this->countJwksRequests());
        }
    }

    public function testAudienceArrayWithClientIdAccepted(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims(['aud' => ['other', 'client-id'], 'azp' => 'client-id'])));

        self::assertSame('user-1', $claims['sub']);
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
        $secret = \str_repeat('s', 32);
        // The secret is published as an oct key: the token would verify if HS256 were ever allowed.
        $jwks = TestKeys::publicJwks();
        $jwks['keys'][] = ['kty' => 'oct', 'k' => \rtrim(\strtr(\base64_encode($secret), '+/', '-_'), '=')];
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
            new FrozenClock(new \DateTimeImmutable('2026-12-04T10:00:00Z')),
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

        self::assertSame('user-1', $claims['sub']);
    }

    public function testRejectsNotBeforeInTheFuture(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['nbf' => self::NOW + 61])));
    }

    public function testAcceptsNotBeforeWithinLeeway(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims(['nbf' => self::NOW + 30])));

        self::assertSame(self::NOW + 30, $claims['nbf']);
    }

    public function testAcceptsMissingNotBefore(): void
    {
        $claims = $this->validate(TestKeys::sign($this->claims()));

        self::assertArrayNotHasKey('nbf', $claims);
    }

    public function testJwksKeyForEncryptionIsNotUsedToVerify(): void
    {
        // Right kid, right key material, but published for encryption only.
        $jwks = TestKeys::publicJwks();
        $jwks['keys'][0]['use'] = 'enc';

        try {
            $this->validate(TestKeys::sign($this->claims()), $jwks);
            self::fail('Expected OpenidException.');
        } catch (OpenidException $e) {
            // Rejected by web-token's key usage check, not by some unrelated failure.
            self::assertStringContainsString('Key cannot be used to sign or verify a signature', $e->getMessage());
            self::assertStringNotContainsString('the-nonce', $e->getMessage());
        }
    }

    public function testRejectsIssuedInTheFuture(): void
    {
        $this->assertRejected(TestKeys::sign($this->claims(['iat' => self::NOW + 61])));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mandatoryClaims(): array
    {
        return [
            'exp'   => ['exp'],
            'iat'   => ['iat'],
            'nonce' => ['nonce'],
            'sub'   => ['sub'],
            'iss'   => ['iss'],
            'aud'   => ['aud'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mandatoryClaims')]
    public function testRejectsMissingMandatoryClaim(string $claim): void
    {
        $claims = $this->claims();
        unset($claims[$claim]);

        $this->assertRejected(TestKeys::sign($claims));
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

        self::assertSame('user-1', $claims['sub']);
        self::assertSame(2, $this->countJwksRequests());

        // The fresh set was stored: no further request.
        $client->validateIdToken(TestKeys::sign($this->claims(), 'rsa2'), 'the-nonce');
        self::assertSame(2, $this->countJwksRequests());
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
            self::fail('Expected OpenidException.');
        } catch (OpenidException) {
            self::assertSame(2, $this->countJwksRequests());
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
            self::fail('Expected OpenidException.');
        } catch (OpenidException) {
        }

        $claims = $client->validateIdToken(TestKeys::sign($this->claims()), 'the-nonce');
        self::assertSame('user-1', $claims['sub']);
    }

    public function testFetchUserInfoSendsBearer(): void
    {
        $client = $this->createClient([
            $this->jsonResponse($this->discoveryDocument(['userinfo_endpoint' => 'https://idp.test/app/userinfo'])),
            $this->jsonResponse(['sub' => 'user-1', 'email' => 'a@b.c']),
        ]);

        $info = $client->fetchUserInfo('the-access-token');

        self::assertSame('a@b.c', $info['email']);
        $request = $this->history[1]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://idp.test/app/userinfo', (string)$request->getUri());
        self::assertSame('Bearer the-access-token', $request->getHeaderLine('Authorization'));
    }

    public function testFetchUserInfoWithoutEndpointThrows(): void
    {
        $client = $this->createClient([$this->jsonResponse($this->discoveryDocument())]);

        $this->expectException(OpenidException::class);
        $client->fetchUserInfo('the-access-token');
    }

    private function countJwksRequests(): int
    {
        return \count(\array_filter(
            $this->history,
            static fn (array $entry): bool => 'https://idp.test/app/jwks' === (string)$entry['request']->getUri()
        ));
    }

    /**
     * @param array<int, mixed> $responses
     */
    private function createHttp(array $responses): HttpClient
    {
        $this->history = [];
        $stack         = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new HttpClient(['handler' => $stack]);
    }
}
