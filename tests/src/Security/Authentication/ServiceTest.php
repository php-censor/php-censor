<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication;

use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\LoginPasswordProviderInterface;
use PHPCensor\Security\Authentication\Oidc\OidcException;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\AbstractProvider;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Security\Authentication\UserProvider\Oidc;
use PHPCensor\Security\Authentication\UserProviderInterface;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class ServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @var ConfigurationInterface&\PHPUnit\Framework\MockObject\Stub
     */
    private \PHPUnit\Framework\MockObject\Stub $configuration;
    private StoreRegistry $storeRegistry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createStub(ConfigurationInterface::class);
        $databaseManager     = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub();
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub();
    }

    public function testBuildBuiltinProvider(): void
    {
        $provider = Service::buildProvider($this->storeRegistry, 'test', ['type' => 'internal']);

        self::assertInstanceOf(Internal::class, $provider);
    }

    public function testBuildAnyProvider(): void
    {
        $config   = ['type' => DummyProvider::class];
        $provider = Service::buildProvider($this->storeRegistry, 'test', $config);

        self::assertInstanceOf(DummyProvider::class, $provider);
        self::assertEquals('test', $provider->getKey());
        self::assertEquals($config, $provider->getConfig());
    }

    public function testGetProviders(): void
    {
        $a         = $this->prophesize(UserProviderInterface::class)->reveal();
        $b         = $this->prophesize(UserProviderInterface::class)->reveal();
        $providers = ['a' => $a, 'b' => $b];

        $service = new Service($this->configuration, $this->storeRegistry, $providers);

        self::assertEquals($providers, $service->getProviders());
    }

    public function testGetLoginPasswordProviders(): void
    {
        $a         = $this->prophesize(UserProviderInterface::class)->reveal();
        $b         = $this->prophesize(LoginPasswordProviderInterface::class)->reveal();
        $providers = ['a' => $a, 'b' => $b];

        $service = new Service($this->configuration, $this->storeRegistry, $providers);

        self::assertEquals(['b' => $b], $service->getLoginPasswordProviders());
    }

    /**
     * @return array<string, mixed>
     */
    private static function oidcConfig(array $override = []): array
    {
        return $override + [
            'type'           => 'oidc',
            'label'          => 'Example SSO',
            'issuer'         => 'https://idp.test/app/',
            'client_id'      => 'php-censor',
            'client_secret'  => 'top-secret-value',
            'allow_any_user' => true,
        ];
    }

    private function serviceFromConfig(array $authProviders, ?ServiceTestLogger $logger = null): Service
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $configuration->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => 'php-censor.security.auth_providers' === $key ? $authProviders : $default
        );

        return new Service($configuration, $this->storeRegistry, [], $logger ?? new ServiceTestLogger());
    }

    public function testBuildOidcProvider(): void
    {
        $provider = Service::buildProvider($this->storeRegistry, 'authentik', self::oidcConfig());

        self::assertInstanceOf(Oidc::class, $provider);
        self::assertInstanceOf(RedirectProviderInterface::class, $provider);
        self::assertSame('authentik', $provider->getKey());
        self::assertSame('Example SSO', $provider->getLabel());
    }

    public function testGetRedirectProviders(): void
    {
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(),
            'google'    => self::oidcConfig(['label' => 'Google', 'issuer' => 'https://accounts.google.test']),
        ]);

        $redirect = $service->getRedirectProviders();
        self::assertSame(['authentik', 'google'], \array_keys($redirect));
        self::assertContainsOnlyInstancesOf(RedirectProviderInterface::class, $redirect);
        self::assertSame(['internal'], \array_keys($service->getLoginPasswordProviders()));
    }

    public function testGetRedirectProvidersWithInjectedProviders(): void
    {
        $redirect = $this->prophesize(RedirectProviderInterface::class);
        $redirect->checkRequirements()->shouldBeCalledOnce();
        $password = $this->prophesize(LoginPasswordProviderInterface::class)->reveal();

        $service = new Service($this->configuration, $this->storeRegistry, ['sso' => $redirect->reveal(), 'internal' => $password], new ServiceTestLogger());

        self::assertSame(['sso' => $redirect->reveal()], $service->getRedirectProviders());
    }

    public function testMisconfiguredOidcProviderIsSkippedNotFatal(): void
    {
        $logger  = new ServiceTestLogger();
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(['issuer' => 'http://idp.test/']),
            'nofilter'  => self::oidcConfig(['allow_any_user' => false]),
            'good'      => self::oidcConfig(),
        ], $logger);

        self::assertSame(['good'], \array_keys($service->getRedirectProviders()));
        self::assertArrayHasKey('internal', $service->getLoginPasswordProviders());
        self::assertArrayNotHasKey('authentik', $service->getProviders());
        self::assertStringContainsString('authentik', $logger->all());
        self::assertStringContainsString('nofilter', $logger->all());
        self::assertStringNotContainsString('top-secret-value', $logger->all());
    }

    public function testInjectedRedirectProviderFailingRequirementsIsSkipped(): void
    {
        $redirect = $this->prophesize(RedirectProviderInterface::class);
        $redirect->checkRequirements()->willThrow(new OidcException('bad config'));
        $logger = new ServiceTestLogger();

        $service = new Service($this->configuration, $this->storeRegistry, ['sso' => $redirect->reveal()], $logger);

        self::assertSame([], $service->getRedirectProviders());
        self::assertStringContainsString('bad config', $logger->all());
    }

    public function testNumericProviderKeyIsNotFatal(): void
    {
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            123        => self::oidcConfig(),
        ]);

        self::assertSame([], $service->getRedirectProviders());
        self::assertArrayHasKey('internal', $service->getLoginPasswordProviders());
    }

    public function testBrokenOidcEntriesAreSkippedNotFatal(): void
    {
        $logger  = new ServiceTestLogger();
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(['type' => 'OIDC', 'issuer' => 'http://idp.test/']),
            'good'      => self::oidcConfig(),
        ], $logger);

        self::assertSame(['internal', 'good'], \array_keys($service->getProviders()));
        self::assertStringContainsString('"authentik" disabled', $logger->all());
        self::assertTrue($service->isPasswordLocked($this->userWithKey('authentik')));
    }

    public function testHasRedirectProviderConfigured(): void
    {
        self::assertFalse($this->serviceFromConfig(['internal' => ['type' => 'internal']])->hasRedirectProviderConfigured());
        self::assertTrue($this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(),
        ])->hasRedirectProviderConfigured());
    }

    public function testHasRedirectProviderConfiguredWithOidcEntryFailingRequirements(): void
    {
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(['issuer' => 'http://idp.test/']),
        ]);

        self::assertSame([], $service->getRedirectProviders());
        self::assertTrue($service->hasRedirectProviderConfigured());
    }

    public function testHasRedirectProviderConfiguredWithOidcEntryFailingToBuild(): void
    {
        // "OIDC" (upper case) is recognised as an OIDC entry; on a case-sensitive filesystem no provider class can
        // be built from it (build loop), elsewhere it is built and kept as a valid provider. Either way it counts.
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(['type' => 'OIDC']),
        ]);

        self::assertTrue($service->hasRedirectProviderConfigured());
        self::assertTrue($service->isPasswordLocked($this->userWithKey('authentik')));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function brokenNonOidcEntries(): array
    {
        return [
            'not a map'           => [['internal' => ['type' => 'internal'], 'other' => null]],
            'missing type'        => [['internal' => ['type' => 'internal'], 'other' => ['issuer' => 'https://idp.test/']]],
            'unknown type'        => [['internal' => ['type' => 'internl']]],
            'internal not a map'  => [['internal' => null, 'sso' => self::oidcConfig()]],
            'oidc keyed internal' => [['internal' => self::oidcConfig()]],
        ];
    }

    /**
     * @param array<string, mixed> $authProviders
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenNonOidcEntries')]
    public function testBrokenNonOidcEntryIsFatal(array $authProviders): void
    {
        $this->expectException(\Throwable::class);

        $this->serviceFromConfig($authProviders);
    }

    public function testBuildProviderWithoutTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Service::buildProvider($this->storeRegistry, 'x', []);
    }

    public function testInjectedLoggerReachesOidcProvidersBuiltFromConfig(): void
    {
        $logger  = new ServiceTestLogger();
        $service = $this->serviceFromConfig(['authentik' => self::oidcConfig()], $logger);

        $session = new Session(new MockArraySessionStorage());

        try {
            $service->getRedirectProviders()['authentik']->handleCallback(
                new Request(['code' => 'c', 'state' => 's']),
                'https://ci.test/session/oidc-callback/authentik',
                $session
            );
            self::fail('Expected OidcException');
        } catch (OidcException) {
        }

        self::assertStringContainsString('OIDC login failed: provider=authentik', $logger->all());
    }

    private function userWithKey(?string $key): User
    {
        $user = $this->prophesize(User::class);
        $user->getProviderKey()->willReturn($key);

        return $user->reveal();
    }

    public function testIsPasswordLocked(): void
    {
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'ldap'      => ['type' => 'ldap'],
            'authentik' => self::oidcConfig(),
            'broken'    => self::oidcConfig(['client_secret' => '']),
        ]);

        $user = function (?string $key): User {
            $user = $this->prophesize(User::class);
            $user->getProviderKey()->willReturn($key);

            return $user->reveal();
        };

        self::assertFalse($service->isPasswordLocked($user('internal')));
        self::assertFalse($service->isPasswordLocked($user(null)));
        self::assertFalse($service->isPasswordLocked($user('')));
        self::assertFalse($service->isPasswordLocked($user('ldap')));
        self::assertTrue($service->isPasswordLocked($user('authentik')));
        self::assertTrue($service->isPasswordLocked($user('broken')));
        self::assertTrue($service->isPasswordLocked($user('unknown')));
    }

    public function testIsPasswordProviderKey(): void
    {
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(),
        ]);

        self::assertTrue($service->isPasswordProviderKey(null));
        self::assertTrue($service->isPasswordProviderKey(''));
        self::assertTrue($service->isPasswordProviderKey('internal'));
        self::assertFalse($service->isPasswordProviderKey('authentik'));
        self::assertFalse($service->isPasswordProviderKey('ldap'));
    }

    public function testOidcProviderReceivesPasswordProviderKeyChecker(): void
    {
        $service  = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::oidcConfig(),
        ]);
        $provider = $service->getRedirectProviders()['authentik'];
        self::assertInstanceOf(Oidc::class, $provider);

        $checker = (new \ReflectionProperty(Oidc::class, 'isPasswordProviderKey'))->getValue($provider);
        self::assertInstanceOf(\Closure::class, $checker);
        self::assertTrue($checker('internal'));
        self::assertFalse($checker('authentik'));
    }
}

class DummyProvider extends AbstractProvider
{
    public function checkRequirements(): void
    {
    }

    public function provisionUser(?string $identifier): ?User
    {
        return null;
    }
}

class ServiceTestLogger extends AbstractLogger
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
