<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\UserProvider;

use DateTimeImmutable;
use Override;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Openid\AccessDeniedException;
use PHPCensor\Security\Authentication\Openid\AccountResolver;
use PHPCensor\Security\Authentication\Openid\Client;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use PHPCensor\Security\Authentication\Openid\ProviderMetadata;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Security\Authentication\UserProvider\Openid;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\AbstractLogger;
use ReflectionMethod;
use Stringable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tests\PHPCensor\Security\Authentication\Openid\FrozenClock;

use function implode;
use function json_encode;
use function strlen;

/**
 * @internal
 */
#[CoversNothing]
class OpenidTest extends TestCase
{
    use ProphecyTrait;

    private const string ISSUER = 'https://idp.test/app/';
    private const string KEY = 'authentik';
    private const string SESSION_KEY = 'php-censor-openid.authentik';
    private const string REDIRECT_URI = 'https://ci.test/session/openid-callback/authentik';

    /** @var ObjectProphecy<Client> */
    private ObjectProphecy $client;

    /** @var ObjectProphecy<AccountResolver> */
    private ObjectProphecy $resolver;

    private StoreRegistry $storeRegistry;
    private Session $session;
    private FrozenClock $clock;
    private SpyLogger $logger;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->storeRegistry = $this->prophesize(StoreRegistry::class)->reveal();
        $this->client = $this->prophesize(Client::class);
        $this->resolver = $this->prophesize(AccountResolver::class);
        $this->session = new Session(new MockArraySessionStorage());
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->logger = new SpyLogger();

        $this->client->getMetadata()->willReturn(new ProviderMetadata(
            self::ISSUER,
            'https://idp.test/authorize',
            'https://idp.test/token',
            'https://idp.test/jwks',
            'https://idp.test/userinfo',
        ));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function provider(array $config = []): Openid
    {
        return new Openid(
            $this->storeRegistry,
            self::KEY,
            $config + $this->baseConfig(),
            $this->client->reveal(),
            $this->resolver->reveal(),
            $this->logger,
            $this->clock,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function baseConfig(): array
    {
        return [
            'type' => 'openid',
            'issuer' => self::ISSUER,
            'client_id' => 'php-censor',
            'client_secret' => 's3cr3t-value',
            'allow_any_user' => true,
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    private function storeState(array $override = []): void
    {
        $this->session->set(self::SESSION_KEY, $override + [
            'state' => 'the-state',
            'nonce' => 'the-nonce',
            'code_verifier' => 'the-verifier',
            'created_at' => $this->clock->now()->getTimestamp(),
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function callbackRequest(array $query = []): Request
    {
        return new Request($query + ['code' => 'the-code', 'state' => 'the-state']);
    }

    /**
     * @param array<string, mixed> $idClaims
     */
    private function expectTokens(array $idClaims): void
    {
        $this->client
            ->exchangeCode('the-code', self::REDIRECT_URI, 'the-verifier')
            ->shouldBeCalledOnce()
            ->willReturn(['id_token' => 'the-id-token', 'access_token' => 'the-access-token'])
        ;
        $this->client
            ->validateIdToken('the-id-token', 'the-nonce')
            ->shouldBeCalledOnce()
            ->willReturn($idClaims)
        ;
    }

    private function assertCallbackFails(Openid $provider, Request $request, string $exception = OpenidException::class): void
    {
        $this->client->exchangeCode(Argument::cetera())->shouldNotBeCalled();
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        try {
            $provider->handleCallback($request, self::REDIRECT_URI, $this->session);
            $this->fail('Expected ' . $exception);
        } catch (OpenidException $e) {
            $this->assertInstanceOf($exception, $e);
        }

        $this->assertFalse($this->session->has(self::SESSION_KEY));
    }

    public function testImplementsRedirectProviderInterface(): void
    {
        $provider = $this->provider(['label' => 'Example SSO']);

        $this->assertInstanceOf(RedirectProviderInterface::class, $provider);
        $this->assertSame(self::KEY, $provider->getKey());
        $this->assertSame('Example SSO', $provider->getLabel());
        $this->assertNull($provider->provisionUser('someone'));
    }

    public function testLabelDefaultsToKey(): void
    {
        $this->assertSame(self::KEY, $this->provider()->getLabel());
    }

    public function testAuthorizationUrlStoresStateInSession(): void
    {
        $this->client
            ->buildAuthorizationUrl(
                self::REDIRECT_URI,
                ['openid', 'email', 'profile'],
                Argument::type('string'),
                Argument::type('string'),
                Argument::type('string'),
            )
            ->shouldBeCalledOnce()
            ->will(static fn (array $args): string => 'https://idp.test/authorize?state=' . $args[2] . '&nonce=' . $args[3] . '&v=' . $args[4])
        ;

        $url = $this->provider()->getAuthorizationUrl(self::REDIRECT_URI, $this->session);

        $stored = $this->session->get(self::SESSION_KEY);
        $this->assertIsArray($stored);
        $this->assertSame($this->clock->now()->getTimestamp(), $stored['created_at']);
        foreach (['state', 'nonce', 'code_verifier'] as $field) {
            $this->assertIsString($stored[$field]);
            $this->assertGreaterThanOrEqual(43, strlen($stored[$field]));
        }
        $this->assertNotSame($stored['state'], $stored['nonce']);
        $this->assertSame(
            'https://idp.test/authorize?state=' . $stored['state'] . '&nonce=' . $stored['nonce'] . '&v=' . $stored['code_verifier'],
            $url
        );
    }

    public function testAuthorizationUrlUsesConfiguredScopes(): void
    {
        $this->client
            ->buildAuthorizationUrl(self::REDIRECT_URI, ['openid', 'email', 'groups'], Argument::cetera())
            ->shouldBeCalledOnce()
            ->willReturn('https://idp.test/authorize')
        ;

        $this->provider(['scopes' => ['openid', 'email', 'groups']])->getAuthorizationUrl(self::REDIRECT_URI, $this->session);
    }

    public function testCallbackWithoutSessionStateFails(): void
    {
        $this->assertCallbackFails($this->provider(), $this->callbackRequest());
    }

    public function testCallbackStateEntryWithoutNonceFails(): void
    {
        $this->storeState(['nonce' => '']);
        $this->assertCallbackFails($this->provider(), $this->callbackRequest());

        $this->session->set(self::SESSION_KEY, [
            'state' => 'the-state',
            'code_verifier' => 'the-verifier',
            'created_at' => $this->clock->now()->getTimestamp(),
        ]);
        $this->assertCallbackFails($this->provider(), $this->callbackRequest());
    }

    public function testCallbackStateMismatchFails(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['state' => 'another-state']));
    }

    public function testCallbackStateArrayParamFails(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['state' => ['x']]));
    }

    public function testCallbackCodeArrayParamFails(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['code' => ['x']]));
    }

    public function testCallbackMissingCodeFails(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), new Request(['state' => 'the-state']));
    }

    public function testCallbackConsumesStateEvenOnFailure(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['state' => 'wrong']));

        // A replay with the right state no longer works: the entry is gone.
        $this->assertCallbackFails($this->provider(), $this->callbackRequest());
    }

    public function testCallbackExpiredStateFails(): void
    {
        $this->storeState();
        $this->clock->modify('+601 seconds');

        $this->assertCallbackFails($this->provider(), $this->callbackRequest());
    }

    public function testCallbackStateAtLimitIsAccepted(): void
    {
        $this->storeState();
        $this->clock->modify('+600 seconds');
        $this->expectTokens(['sub' => 'abc', 'email' => 'a@b.test', 'iss' => self::ISSUER]);
        $user = $this->prophesize(User::class)->reveal();
        $this->resolver->resolve(Argument::cetera())->willReturn($user);

        $this->assertSame($user, $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session));
    }

    public function testCallbackStateCreatedInTheFutureFails(): void
    {
        $this->storeState(['created_at' => $this->clock->now()->getTimestamp() + 10]);

        $this->assertCallbackFails($this->provider(), $this->callbackRequest());
    }

    public function testCallbackIdpErrorParamFails(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest([
            'error' => 'access_denied',
            'error_description' => 'secret-ish description',
        ]));

        $this->assertStringNotContainsString('secret-ish', $this->logger->all());
    }

    public function testCallbackIdpErrorParamIsNotLoggedVerbatimWhenSuspicious(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['error' => "evil\nINJECTED log line"]));

        $this->assertStringNotContainsString('INJECTED', $this->logger->all());
    }

    public function testCallbackIssParamMismatchFails(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['iss' => 'https://evil.test/']));
    }

    public function testCallbackIssParamArrayFails(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['iss' => [self::ISSUER]]));
    }

    public function testCallbackSuccessDelegatesToResolver(): void
    {
        $this->storeState();
        $claims = ['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'email_verified' => true];
        $this->expectTokens($claims);
        $this->client->fetchUserInfo(Argument::any())->shouldNotBeCalled();

        $user = $this->prophesize(User::class)->reveal();
        $this->resolver->resolve($claims, self::ISSUER)->shouldBeCalledOnce()->willReturn($user);

        $result = $this->provider()->handleCallback(
            $this->callbackRequest(['iss' => self::ISSUER]),
            self::REDIRECT_URI,
            $this->session
        );

        $this->assertSame($user, $result);
        $this->assertFalse($this->session->has(self::SESSION_KEY));
        $this->assertStringNotContainsString('the-code', $this->logger->all());
        $this->assertStringNotContainsString('the-id-token', $this->logger->all());
    }

    public function testCallbackAccessDeniedIsPropagatedAndLogged(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->resolver->resolve(Argument::cetera())->willThrow(new AccessDeniedException('openid_error_not_allowed', 'provider=authentik reason=no allowed group'));

        try {
            $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException $e) {
            $this->assertSame('openid_error_not_allowed', $e->getLangKey());
        }

        $this->assertStringContainsString('no allowed group', $this->logger->all());
        $this->assertStringNotContainsString('a@b.test', $this->logger->all());
    }

    public function testCallbackClientFailureIsPropagatedAndLogged(): void
    {
        $this->storeState();
        $this->client->exchangeCode(Argument::cetera())->willThrow(new OpenidException('OpenID Connect token request failed (HTTP 400).'));
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OpenidException::class);

        try {
            $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
        } finally {
            $this->assertStringContainsString('HTTP 400', $this->logger->all());
            $this->assertFalse($this->session->has(self::SESSION_KEY));
        }
    }

    public function testUserInfoFetchedWhenEmailMissing(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'name' => 'From ID token']);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn([
            'sub' => 'abc',
            'email' => 'a@b.test',
            'email_verified' => true,
            'name' => 'From userinfo',
        ]);

        $user = $this->prophesize(User::class)->reveal();
        $this->resolver->resolve([
            'iss' => self::ISSUER,
            'sub' => 'abc',
            'name' => 'From ID token',
            'email' => 'a@b.test',
            'email_verified' => true,
        ], self::ISSUER)->shouldBeCalledOnce()->willReturn($user);

        $this->assertSame($user, $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session));
    }

    public function testUserInfoNotFetchedForGroupsWhenNoGroupConfig(): void
    {
        $this->storeState();
        $claims = ['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test'];
        $this->expectTokens($claims);
        $this->client->fetchUserInfo(Argument::any())->shouldNotBeCalled();
        $this->resolver->resolve($claims, self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testUserInfoFetchedForGroupsWhenAllowedGroupsConfigured(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => ['staff']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['staff']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal())
        ;

        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testUserInfoFetchedForGroupsWhenAdminGroupsConfigured(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'roles' => ['ci-admins']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'roles' => ['ci-admins']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal())
        ;

        $this->provider(['admin_groups' => ['ci-admins'], 'groups_claim' => 'roles'])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testUserInfoNotFetchedWhenGroupsClaimPresentEvenEmpty(): void
    {
        $this->storeState();
        $claims = ['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => []];
        $this->expectTokens($claims);
        $this->client->fetchUserInfo(Argument::any())->shouldNotBeCalled();
        $this->resolver->resolve($claims, self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testNullGroupsClaimTreatedAsAbsent(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => null]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => ['ci-admins']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['ci-admins']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal())
        ;

        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testNonListGroupsClaimTreatedAsAbsent(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => 42]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => ['staff']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['staff']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal())
        ;

        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testLazyClientAndResolverAreBuiltWithoutNetwork(): void
    {
        $storeRegistry = $this->prophesize(StoreRegistry::class);
        $storeRegistry->get('User')->willReturn($this->prophesize(UserStore::class)->reveal());
        $storeRegistry->get('UserIdentity')->willReturn($this->prophesize(UserIdentityStore::class)->reveal());

        $provider = new Openid($storeRegistry->reveal(), self::KEY, $this->baseConfig(), null, null, $this->logger, $this->clock);
        $provider->setPasswordProviderKeyChecker(static fn (?string $key): bool => 'internal' === $key);

        // Private builders: constructing the real objects performs no HTTP request.
        $client = new ReflectionMethod(Openid::class, 'client')->invoke($provider);
        $resolver = new ReflectionMethod(Openid::class, 'resolver')->invoke($provider);

        $this->assertInstanceOf(Client::class, $client);
        $this->assertInstanceOf(AccountResolver::class, $resolver);
        $this->assertSame($client, new ReflectionMethod(Openid::class, 'client')->invoke($provider));
    }

    public function testUserInfoSkippedWhenEndpointNotAdvertised(): void
    {
        $this->client->getMetadata()->willReturn(new ProviderMetadata(
            self::ISSUER,
            'https://idp.test/authorize',
            'https://idp.test/token',
            'https://idp.test/jwks',
        ));
        $this->storeState();
        $claims = ['iss' => self::ISSUER, 'sub' => 'abc'];
        $this->expectTokens($claims);
        $this->client->fetchUserInfo(Argument::any())->shouldNotBeCalled();
        $this->resolver->resolve($claims, self::ISSUER)->shouldBeCalledOnce()->willThrow(new AccessDeniedException('openid_error_no_email'));

        $this->expectException(AccessDeniedException::class);
        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testMissingGroupsWithoutUserInfoEndpointFailsWhenGroupsNeeded(): void
    {
        $this->client->getMetadata()->willReturn(new ProviderMetadata(
            self::ISSUER,
            'https://idp.test/authorize',
            'https://idp.test/token',
            'https://idp.test/jwks',
        ));
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo(Argument::any())->shouldNotBeCalled();
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OpenidException::class);
        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('provideGroupsMissingFromIdTokenAndUserInfoFailsClosedCases')]
    public function testGroupsMissingFromIdTokenAndUserInfoFailsClosed(array $config): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        try {
            $this->provider($config)->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
            $this->fail('Expected OpenidException');
        } catch (OpenidException $e) {
            $this->assertNotInstanceOf(AccessDeniedException::class, $e);
            $this->assertStringContainsString('groups claim', $e->getMessage());
        }

        $this->assertStringContainsString('groups claim', $this->logger->all());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function provideGroupsMissingFromIdTokenAndUserInfoFailsClosedCases(): iterable
    {
        return [
            'admin_groups' => [['admin_groups' => ['ci-admins']]],
            'allowed_groups' => [['allow_any_user' => false, 'allowed_groups' => ['staff']]],
        ];
    }

    public function testMalformedGroupsInIdTokenAndUserInfoFailsClosed(): void
    {
        // A list holding a non-string entry is unusable: it must not be read as "no groups" (silent demotion).
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => [['name' => 'ci-admins']]]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => [['name' => 'ci-admins']]]);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        try {
            $this->provider(['admin_groups' => ['ci-admins']])->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
            $this->fail('Expected OpenidException');
        } catch (OpenidException $e) {
            $this->assertNotInstanceOf(AccessDeniedException::class, $e);
            $this->assertStringContainsString('groups claim', $e->getMessage());
        }
    }

    public function testMixedGroupsListTreatedAsAbsent(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['staff', 42]]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OpenidException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testMalformedGroupsInIdTokenFallsBackToUserInfoList(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => [['name' => 'ci-admins']]]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => ['ci-admins']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['ci-admins']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal())
        ;

        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testUserInfoFetchFailurePropagates(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo(Argument::any())->willThrow(new OpenidException('OpenID Connect userinfo request failed.'));
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OpenidException::class);
        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testUserInfoSubMismatchFails(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc']);
        $this->client->fetchUserInfo('the-access-token')->willReturn(['sub' => 'someone-else', 'email' => 'a@b.test']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OpenidException::class);
        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testUserInfoWithoutSubFails(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc']);
        $this->client->fetchUserInfo('the-access-token')->willReturn(['email' => 'a@b.test']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OpenidException::class);
        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testIdTokenClaimsWinOverUserInfo(): void
    {
        $this->storeState();
        $this->expectTokens([
            'iss' => self::ISSUER,
            'sub' => 'abc',
            'preferred_username' => 'id-user',
        ]);
        $this->client->fetchUserInfo('the-access-token')->willReturn([
            'sub' => 'abc',
            'iss' => 'https://evil.test/',
            'preferred_username' => 'userinfo-user',
            'email' => 'a@b.test',
            'locale' => 'fr',
        ]);
        $this->resolver->resolve([
            'iss' => self::ISSUER,
            'sub' => 'abc',
            'preferred_username' => 'id-user',
            'locale' => 'fr',
            'email' => 'a@b.test',
        ], self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testEmailAndEmailVerifiedTakenFromSameSource(): void
    {
        // ID token has the email but no email_verified: userinfo's email_verified must not be borrowed.
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'id@b.test']);
        $this->client->fetchUserInfo('the-access-token')->willReturn([
            'sub' => 'abc',
            'email' => 'other@b.test',
            'email_verified' => true,
            'groups' => ['staff'],
        ]);
        $this->resolver->resolve([
            'iss' => self::ISSUER,
            'sub' => 'abc',
            'email' => 'id@b.test',
            'groups' => ['staff'],
        ], self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session)
        ;
    }

    public function testEmailVerifiedFromIdTokenIgnoredWhenEmailComesFromUserInfo(): void
    {
        // ID token says email_verified=true but has no email: the pair comes from userinfo.
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email_verified' => true]);
        $this->client->fetchUserInfo('the-access-token')->willReturn([
            'sub' => 'abc',
            'email' => 'a@b.test',
        ]);
        $this->resolver->resolve([
            'iss' => self::ISSUER,
            'sub' => 'abc',
            'email' => 'a@b.test',
        ], self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testCheckRequirementsAcceptsValidConfig(): void
    {
        $this->provider()->checkRequirements();
        $this->provider(['allow_any_user' => false, 'allowed_domains' => ['example.com']])->checkRequirements();
        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])->checkRequirements();
        $this->provider([
            'scopes' => ['openid', 'email'],
            'groups_claim' => 'roles',
            'admin_groups' => ['admins'],
            'label' => 'SSO',
        ])->checkRequirements();

        $this->expectNotToPerformAssertions();
    }

    public function testCheckRequirementsAllowAnyUserAloneAccepted(): void
    {
        $this->provider(['allow_any_user' => true])->checkRequirements();

        $this->expectNotToPerformAssertions();
    }

    public function testCheckRequirementsHttpIssuerRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['issuer' => 'http://idp.test/'])->checkRequirements();
    }

    public function testCheckRequirementsHttpLocalhostAccepted(): void
    {
        $this->provider(['issuer' => 'http://localhost:9000/realms/test'])->checkRequirements();
        $this->provider(['issuer' => 'http://127.0.0.1/'])->checkRequirements();

        $this->expectNotToPerformAssertions();
    }

    public function testCheckRequirementsHttpLookalikeLocalhostRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['issuer' => 'http://localhost.evil.test/'])->checkRequirements();
    }

    public function testCheckRequirementsIssuerWithoutHostRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['issuer' => 'https:///path'])->checkRequirements();
    }

    public function testCheckRequirementsMissingSecretRefused(): void
    {
        $config = $this->baseConfig();
        unset($config['client_secret']);

        try {
            new Openid($this->storeRegistry, self::KEY, $config, $this->client->reveal(), $this->resolver->reveal(), $this->logger, $this->clock)
                ->checkRequirements()
            ;
            $this->fail('Expected OpenidException');
        } catch (OpenidException $e) {
            $this->assertStringContainsString('client_secret', $e->getMessage());
        }
    }

    public function testCheckRequirementsMissingClientIdRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['client_id' => ''])->checkRequirements();
    }

    public function testCheckRequirementsErrorDoesNotLeakSecret(): void
    {
        try {
            $this->provider(['issuer' => 'http://idp.test/', 'client_secret' => 'very-secret'])->checkRequirements();
            $this->fail('Expected OpenidException');
        } catch (OpenidException $e) {
            $this->assertStringNotContainsString('very-secret', $e->getMessage());
        }
    }

    public function testCheckRequirementsReservedInternalKeyRefused(): void
    {
        try {
            new Openid($this->storeRegistry, 'internal', $this->baseConfig(), $this->client->reveal(), $this->resolver->reveal(), $this->logger, $this->clock)
                ->checkRequirements()
            ;
            $this->fail('Expected OpenidException');
        } catch (OpenidException $e) {
            $this->assertStringContainsString('reserved', $e->getMessage());
        }
    }

    #[DataProvider('provideCheckRequirementsBadKeyRefusedCases')]
    public function testCheckRequirementsBadKeyRefused(string $key): void
    {
        $this->expectException(OpenidException::class);
        new Openid($this->storeRegistry, $key, $this->baseConfig(), $this->client->reveal(), $this->resolver->reveal(), $this->logger, $this->clock)
            ->checkRequirements()
        ;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provideCheckRequirementsBadKeyRefusedCases(): iterable
    {
        return [
            'space' => ['Bad Key'],
            'numeric' => ['123'],
            'uppercase' => ['Authentik'],
            'newline' => ["authentik\n"],
            'empty' => [''],
        ];
    }

    public function testCheckRequirementsNoAccessFilterRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['allow_any_user' => false])->checkRequirements();
    }

    public function testCheckRequirementsEmptyFiltersRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => [], 'allowed_domains' => []])->checkRequirements();
    }

    public function testCheckRequirementsScalarAllowedGroupsRefused(): void
    {
        // A scalar would be normalised to [] by the resolver and admit everyone.
        $this->expectException(OpenidException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => 'staff'])->checkRequirements();
    }

    public function testCheckRequirementsNonStringGroupEntriesRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => [123]])->checkRequirements();
    }

    public function testCheckRequirementsNonBooleanAllowAnyUserRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['allow_any_user' => 'yes'])->checkRequirements();
    }

    public function testCheckRequirementsInvalidScopesRefused(): void
    {
        $this->expectException(OpenidException::class);
        $this->provider(['scopes' => 'openid email'])->checkRequirements();
    }

    public function testConstructorNeverThrowsOnBrokenConfig(): void
    {
        $provider = new Openid($this->storeRegistry, self::KEY, ['type' => 'openid', 'issuer' => ['x'], 'label' => 42]);

        $this->assertSame(self::KEY, $provider->getLabel());
    }
}

/**
 * Collects log lines for assertions.
 */
class SpyLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    #[Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = $level . ' ' . $message . ' ' . json_encode($context);
    }

    public function all(): string
    {
        return implode("\n", $this->lines);
    }
}
