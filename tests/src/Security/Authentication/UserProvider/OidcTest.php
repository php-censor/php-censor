<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\UserProvider;

use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Oidc\AccessDeniedException;
use PHPCensor\Security\Authentication\Oidc\AccountResolver;
use PHPCensor\Security\Authentication\Oidc\Client;
use PHPCensor\Security\Authentication\Oidc\OidcException;
use PHPCensor\Security\Authentication\Oidc\ProviderMetadata;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Security\Authentication\UserProvider\Oidc;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tests\PHPCensor\Security\Authentication\Oidc\FrozenClock;

/**
 * @package    PHP Censor
 * @subpackage Application
 */
class OidcTest extends TestCase
{
    use ProphecyTrait;

    private const ISSUER       = 'https://idp.test/app/';
    private const KEY          = 'authentik';
    private const SESSION_KEY  = 'php-censor-oidc.authentik';
    private const REDIRECT_URI = 'https://ci.test/session/oidc-callback/authentik';

    /** @var ObjectProphecy<Client> */
    private ObjectProphecy $client;

    /** @var ObjectProphecy<AccountResolver> */
    private ObjectProphecy $resolver;

    private StoreRegistry $storeRegistry;
    private Session $session;
    private FrozenClock $clock;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeRegistry = $this->prophesize(StoreRegistry::class)->reveal();
        $this->client        = $this->prophesize(Client::class);
        $this->resolver      = $this->prophesize(AccountResolver::class);
        $this->session       = new Session(new MockArraySessionStorage());
        $this->clock         = new FrozenClock(new \DateTimeImmutable('2026-12-07 12:00:00'));
        $this->logger        = new SpyLogger();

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
    private function provider(array $config = []): Oidc
    {
        return new Oidc(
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
            'type'           => 'oidc',
            'issuer'         => self::ISSUER,
            'client_id'      => 'php-censor',
            'client_secret'  => 's3cr3t-value',
            'allow_any_user' => true,
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    private function storeState(array $override = []): void
    {
        $this->session->set(self::SESSION_KEY, $override + [
            'state'         => 'the-state',
            'nonce'         => 'the-nonce',
            'code_verifier' => 'the-verifier',
            'created_at'    => $this->clock->now()->getTimestamp(),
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
            ->willReturn(['id_token' => 'the-id-token', 'access_token' => 'the-access-token']);
        $this->client
            ->validateIdToken('the-id-token', 'the-nonce')
            ->shouldBeCalledOnce()
            ->willReturn($idClaims);
    }

    private function assertCallbackFails(Oidc $provider, Request $request, string $exception = OidcException::class): void
    {
        $this->client->exchangeCode(Argument::cetera())->shouldNotBeCalled();
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        try {
            $provider->handleCallback($request, self::REDIRECT_URI, $this->session);
            self::fail('Expected ' . $exception);
        } catch (OidcException $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertFalse($this->session->has(self::SESSION_KEY));
    }

    public function testImplementsRedirectProviderInterface(): void
    {
        $provider = $this->provider(['label' => 'Example SSO']);

        self::assertInstanceOf(RedirectProviderInterface::class, $provider);
        self::assertSame(self::KEY, $provider->getKey());
        self::assertSame('Example SSO', $provider->getLabel());
        self::assertNull($provider->provisionUser('someone'));
    }

    public function testLabelDefaultsToKey(): void
    {
        self::assertSame(self::KEY, $this->provider()->getLabel());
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
            ->will(fn (array $args): string => 'https://idp.test/authorize?state=' . $args[2] . '&nonce=' . $args[3] . '&v=' . $args[4]);

        $url = $this->provider()->getAuthorizationUrl(self::REDIRECT_URI, $this->session);

        $stored = $this->session->get(self::SESSION_KEY);
        self::assertIsArray($stored);
        self::assertSame($this->clock->now()->getTimestamp(), $stored['created_at']);
        foreach (['state', 'nonce', 'code_verifier'] as $field) {
            self::assertIsString($stored[$field]);
            self::assertGreaterThanOrEqual(43, \strlen($stored[$field]));
        }
        self::assertNotSame($stored['state'], $stored['nonce']);
        self::assertSame(
            'https://idp.test/authorize?state=' . $stored['state'] . '&nonce=' . $stored['nonce'] . '&v=' . $stored['code_verifier'],
            $url
        );
    }

    public function testAuthorizationUrlUsesConfiguredScopes(): void
    {
        $this->client
            ->buildAuthorizationUrl(self::REDIRECT_URI, ['openid', 'email', 'groups'], Argument::cetera())
            ->shouldBeCalledOnce()
            ->willReturn('https://idp.test/authorize');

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
            'state'         => 'the-state',
            'code_verifier' => 'the-verifier',
            'created_at'    => $this->clock->now()->getTimestamp(),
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

        self::assertSame($user, $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session));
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
            'error'             => 'access_denied',
            'error_description' => 'secret-ish description',
        ]));

        self::assertStringNotContainsString('secret-ish', $this->logger->all());
    }

    public function testCallbackIdpErrorParamIsNotLoggedVerbatimWhenSuspicious(): void
    {
        $this->storeState();
        $this->assertCallbackFails($this->provider(), $this->callbackRequest(['error' => "evil\nINJECTED log line"]));

        self::assertStringNotContainsString('INJECTED', $this->logger->all());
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

        self::assertSame($user, $result);
        self::assertFalse($this->session->has(self::SESSION_KEY));
        self::assertStringNotContainsString('the-code', $this->logger->all());
        self::assertStringNotContainsString('the-id-token', $this->logger->all());
    }

    public function testCallbackAccessDeniedIsPropagatedAndLogged(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->resolver->resolve(Argument::cetera())->willThrow(new AccessDeniedException('oidc_error_not_allowed', 'provider=authentik reason=no allowed group'));

        try {
            $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
            self::fail('Expected AccessDeniedException');
        } catch (AccessDeniedException $e) {
            self::assertSame('oidc_error_not_allowed', $e->getLangKey());
        }

        self::assertStringContainsString('no allowed group', $this->logger->all());
        self::assertStringNotContainsString('a@b.test', $this->logger->all());
    }

    public function testCallbackClientFailureIsPropagatedAndLogged(): void
    {
        $this->storeState();
        $this->client->exchangeCode(Argument::cetera())->willThrow(new OidcException('OIDC token request failed (HTTP 400).'));
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OidcException::class);

        try {
            $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
        } finally {
            self::assertStringContainsString('HTTP 400', $this->logger->all());
            self::assertFalse($this->session->has(self::SESSION_KEY));
        }
    }

    public function testUserInfoFetchedWhenEmailMissing(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'name' => 'From ID token']);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn([
            'sub'            => 'abc',
            'email'          => 'a@b.test',
            'email_verified' => true,
            'name'           => 'From userinfo',
        ]);

        $user = $this->prophesize(User::class)->reveal();
        $this->resolver->resolve([
            'iss'            => self::ISSUER,
            'sub'            => 'abc',
            'name'           => 'From ID token',
            'email'          => 'a@b.test',
            'email_verified' => true,
        ], self::ISSUER)->shouldBeCalledOnce()->willReturn($user);

        self::assertSame($user, $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session));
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
            ->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testUserInfoFetchedForGroupsWhenAdminGroupsConfigured(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'roles' => ['ci-admins']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'roles' => ['ci-admins']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['admin_groups' => ['ci-admins'], 'groups_claim' => 'roles'])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testUserInfoNotFetchedWhenGroupsClaimPresentEvenEmpty(): void
    {
        $this->storeState();
        $claims = ['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => []];
        $this->expectTokens($claims);
        $this->client->fetchUserInfo(Argument::any())->shouldNotBeCalled();
        $this->resolver->resolve($claims, self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testNullGroupsClaimTreatedAsAbsent(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => null]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => ['ci-admins']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['ci-admins']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testNonListGroupsClaimTreatedAsAbsent(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => 42]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => ['staff']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['staff']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testLazyClientAndResolverAreBuiltWithoutNetwork(): void
    {
        $storeRegistry = $this->prophesize(StoreRegistry::class);
        $storeRegistry->get('User')->willReturn($this->prophesize(UserStore::class)->reveal());
        $storeRegistry->get('UserIdentity')->willReturn($this->prophesize(UserIdentityStore::class)->reveal());

        $provider = new Oidc($storeRegistry->reveal(), self::KEY, $this->baseConfig(), null, null, $this->logger, $this->clock);
        $provider->setPasswordProviderKeyChecker(static fn (?string $key): bool => 'internal' === $key);

        // Private builders: constructing the real objects performs no HTTP request.
        $client   = (new \ReflectionMethod(Oidc::class, 'client'))->invoke($provider);
        $resolver = (new \ReflectionMethod(Oidc::class, 'resolver'))->invoke($provider);

        self::assertInstanceOf(Client::class, $client);
        self::assertInstanceOf(AccountResolver::class, $resolver);
        self::assertSame($client, (new \ReflectionMethod(Oidc::class, 'client'))->invoke($provider));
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
        $this->resolver->resolve($claims, self::ISSUER)->shouldBeCalledOnce()->willThrow(new AccessDeniedException('oidc_error_no_email'));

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

        $this->expectException(OidcException::class);
        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function groupConfigs(): array
    {
        return [
            'admin_groups'   => [['admin_groups' => ['ci-admins']]],
            'allowed_groups' => [['allow_any_user' => false, 'allowed_groups' => ['staff']]],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('groupConfigs')]
    public function testGroupsMissingFromIdTokenAndUserInfoFailsClosed(array $config): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        try {
            $this->provider($config)->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
            self::fail('Expected OidcException');
        } catch (OidcException $e) {
            self::assertNotInstanceOf(AccessDeniedException::class, $e);
            self::assertStringContainsString('groups claim', $e->getMessage());
        }

        self::assertStringContainsString('groups claim', $this->logger->all());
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
            self::fail('Expected OidcException');
        } catch (OidcException $e) {
            self::assertNotInstanceOf(AccessDeniedException::class, $e);
            self::assertStringContainsString('groups claim', $e->getMessage());
        }
    }

    public function testMixedGroupsListTreatedAsAbsent(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['staff', 42]]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OidcException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testMalformedGroupsInIdTokenFallsBackToUserInfoList(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => [['name' => 'ci-admins']]]);
        $this->client->fetchUserInfo('the-access-token')->shouldBeCalledOnce()->willReturn(['sub' => 'abc', 'groups' => ['ci-admins']]);
        $this->resolver
            ->resolve(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test', 'groups' => ['ci-admins']], self::ISSUER)
            ->shouldBeCalledOnce()
            ->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testUserInfoFetchFailurePropagates(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'a@b.test']);
        $this->client->fetchUserInfo(Argument::any())->willThrow(new OidcException('OIDC userinfo request failed.'));
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OidcException::class);
        $this->provider(['admin_groups' => ['ci-admins']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testUserInfoSubMismatchFails(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc']);
        $this->client->fetchUserInfo('the-access-token')->willReturn(['sub' => 'someone-else', 'email' => 'a@b.test']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OidcException::class);
        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testUserInfoWithoutSubFails(): void
    {
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc']);
        $this->client->fetchUserInfo('the-access-token')->willReturn(['email' => 'a@b.test']);
        $this->resolver->resolve(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(OidcException::class);
        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testIdTokenClaimsWinOverUserInfo(): void
    {
        $this->storeState();
        $this->expectTokens([
            'iss'                => self::ISSUER,
            'sub'                => 'abc',
            'preferred_username' => 'id-user',
        ]);
        $this->client->fetchUserInfo('the-access-token')->willReturn([
            'sub'                => 'abc',
            'iss'                => 'https://evil.test/',
            'preferred_username' => 'userinfo-user',
            'email'              => 'a@b.test',
            'locale'             => 'fr',
        ]);
        $this->resolver->resolve([
            'iss'                => self::ISSUER,
            'sub'                => 'abc',
            'preferred_username' => 'id-user',
            'locale'             => 'fr',
            'email'              => 'a@b.test',
        ], self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider()->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testEmailAndEmailVerifiedTakenFromSameSource(): void
    {
        // ID token has the email but no email_verified: userinfo's email_verified must not be borrowed.
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email' => 'id@b.test']);
        $this->client->fetchUserInfo('the-access-token')->willReturn([
            'sub'            => 'abc',
            'email'          => 'other@b.test',
            'email_verified' => true,
            'groups'         => ['staff'],
        ]);
        $this->resolver->resolve([
            'iss'    => self::ISSUER,
            'sub'    => 'abc',
            'email'  => 'id@b.test',
            'groups' => ['staff'],
        ], self::ISSUER)->shouldBeCalledOnce()->willReturn($this->prophesize(User::class)->reveal());

        $this->provider(['allow_any_user' => false, 'allowed_groups' => ['staff']])
            ->handleCallback($this->callbackRequest(), self::REDIRECT_URI, $this->session);
    }

    public function testEmailVerifiedFromIdTokenIgnoredWhenEmailComesFromUserInfo(): void
    {
        // ID token says email_verified=true but has no email: the pair comes from userinfo.
        $this->storeState();
        $this->expectTokens(['iss' => self::ISSUER, 'sub' => 'abc', 'email_verified' => true]);
        $this->client->fetchUserInfo('the-access-token')->willReturn([
            'sub'   => 'abc',
            'email' => 'a@b.test',
        ]);
        $this->resolver->resolve([
            'iss'   => self::ISSUER,
            'sub'   => 'abc',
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
            'scopes'       => ['openid', 'email'],
            'groups_claim' => 'roles',
            'admin_groups' => ['admins'],
            'label'        => 'SSO',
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
        $this->expectException(OidcException::class);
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
        $this->expectException(OidcException::class);
        $this->provider(['issuer' => 'http://localhost.evil.test/'])->checkRequirements();
    }

    public function testCheckRequirementsIssuerWithoutHostRefused(): void
    {
        $this->expectException(OidcException::class);
        $this->provider(['issuer' => 'https:///path'])->checkRequirements();
    }

    public function testCheckRequirementsMissingSecretRefused(): void
    {
        $config = $this->baseConfig();
        unset($config['client_secret']);

        try {
            (new Oidc($this->storeRegistry, self::KEY, $config, $this->client->reveal(), $this->resolver->reveal(), $this->logger, $this->clock))
                ->checkRequirements();
            self::fail('Expected OidcException');
        } catch (OidcException $e) {
            self::assertStringContainsString('client_secret', $e->getMessage());
        }
    }

    public function testCheckRequirementsMissingClientIdRefused(): void
    {
        $this->expectException(OidcException::class);
        $this->provider(['client_id' => ''])->checkRequirements();
    }

    public function testCheckRequirementsErrorDoesNotLeakSecret(): void
    {
        try {
            $this->provider(['issuer' => 'http://idp.test/', 'client_secret' => 'very-secret'])->checkRequirements();
            self::fail('Expected OidcException');
        } catch (OidcException $e) {
            self::assertStringNotContainsString('very-secret', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badKeys(): array
    {
        return [
            'space'     => ['Bad Key'],
            'numeric'   => ['123'],
            'uppercase' => ['Authentik'],
            'newline'   => ["authentik\n"],
            'empty'     => [''],
        ];
    }

    public function testCheckRequirementsReservedInternalKeyRefused(): void
    {
        try {
            (new Oidc($this->storeRegistry, 'internal', $this->baseConfig(), $this->client->reveal(), $this->resolver->reveal(), $this->logger, $this->clock))
                ->checkRequirements();
            self::fail('Expected OidcException');
        } catch (OidcException $e) {
            self::assertStringContainsString('reserved', $e->getMessage());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badKeys')]
    public function testCheckRequirementsBadKeyRefused(string $key): void
    {
        $this->expectException(OidcException::class);
        (new Oidc($this->storeRegistry, $key, $this->baseConfig(), $this->client->reveal(), $this->resolver->reveal(), $this->logger, $this->clock))
            ->checkRequirements();
    }

    public function testCheckRequirementsNoAccessFilterRefused(): void
    {
        $this->expectException(OidcException::class);
        $this->provider(['allow_any_user' => false])->checkRequirements();
    }

    public function testCheckRequirementsEmptyFiltersRefused(): void
    {
        $this->expectException(OidcException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => [], 'allowed_domains' => []])->checkRequirements();
    }

    public function testCheckRequirementsScalarAllowedGroupsRefused(): void
    {
        // A scalar would be normalised to [] by the resolver and admit everyone.
        $this->expectException(OidcException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => 'staff'])->checkRequirements();
    }

    public function testCheckRequirementsNonStringGroupEntriesRefused(): void
    {
        $this->expectException(OidcException::class);
        $this->provider(['allow_any_user' => false, 'allowed_groups' => [123]])->checkRequirements();
    }

    public function testCheckRequirementsNonBooleanAllowAnyUserRefused(): void
    {
        $this->expectException(OidcException::class);
        $this->provider(['allow_any_user' => 'yes'])->checkRequirements();
    }

    public function testCheckRequirementsInvalidScopesRefused(): void
    {
        $this->expectException(OidcException::class);
        $this->provider(['scopes' => 'openid email'])->checkRequirements();
    }

    public function testConstructorNeverThrowsOnBrokenConfig(): void
    {
        $provider = new Oidc($this->storeRegistry, self::KEY, ['type' => 'oidc', 'issuer' => ['x'], 'label' => 42]);

        self::assertSame(self::KEY, $provider->getLabel());
    }
}

/**
 * Collects log lines for assertions.
 */
class SpyLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = $level . ' ' . $message . ' ' . \json_encode($context);
    }

    public function all(): string
    {
        return \implode("\n", $this->lines);
    }
}
