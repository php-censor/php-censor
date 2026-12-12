<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication;

use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\LoginPasswordProviderInterface;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use PHPCensor\Security\Authentication\RedirectProviderInterface;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Security\Authentication\UserProvider\AbstractProvider;
use PHPCensor\Security\Authentication\UserProvider\Internal;
use PHPCensor\Security\Authentication\UserProvider\Openid;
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

    #[\Override]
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
    private static function openidConfig(array $override = []): array
    {
        return $override + [
            'type'           => 'openid',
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

    public function testBuildOpenidProvider(): void
    {
        $provider = Service::buildProvider($this->storeRegistry, 'authentik', self::openidConfig());

        self::assertInstanceOf(Openid::class, $provider);
        self::assertInstanceOf(RedirectProviderInterface::class, $provider);
        self::assertSame('authentik', $provider->getKey());
        self::assertSame('Example SSO', $provider->getLabel());
    }

    public function testGetRedirectProviders(): void
    {
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::openidConfig(),
            'google'    => self::openidConfig(['label' => 'Google', 'issuer' => 'https://accounts.google.test']),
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

    public function testMisconfiguredOpenidProviderIsSkippedNotFatal(): void
    {
        $logger  = new ServiceTestLogger();
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::openidConfig(['issuer' => 'http://idp.test/']),
            'nofilter'  => self::openidConfig(['allow_any_user' => false]),
            'good'      => self::openidConfig(),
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
        $redirect->checkRequirements()->willThrow(new OpenidException('bad config'));
        $logger = new ServiceTestLogger();

        $service = new Service($this->configuration, $this->storeRegistry, ['sso' => $redirect->reveal()], $logger);

        self::assertSame([], $service->getRedirectProviders());
        self::assertStringContainsString('bad config', $logger->all());
    }

    public function testNumericProviderKeyIsNotFatal(): void
    {
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            123        => self::openidConfig(),
        ]);

        self::assertSame([], $service->getRedirectProviders());
        self::assertArrayHasKey('internal', $service->getLoginPasswordProviders());
    }

    public function testBrokenOpenidEntriesAreSkippedNotFatal(): void
    {
        $logger  = new ServiceTestLogger();
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::openidConfig(['type' => 'OPENID', 'issuer' => 'http://idp.test/']),
            'good'      => self::openidConfig(),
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
            'authentik' => self::openidConfig(),
        ])->hasRedirectProviderConfigured());
    }

    public function testHasRedirectProviderConfiguredWithOpenidEntryFailingRequirements(): void
    {
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::openidConfig(['issuer' => 'http://idp.test/']),
        ]);

        self::assertSame([], $service->getRedirectProviders());
        self::assertTrue($service->hasRedirectProviderConfigured());
    }

    public function testHasRedirectProviderConfiguredWithOpenidEntryFailingToBuild(): void
    {
        // "OpenID Connect" (upper case) is recognised as an OpenID Connect entry; on a case-sensitive filesystem no provider class can
        // be built from it (build loop), elsewhere it is built and kept as a valid provider. Either way it counts.
        $service = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::openidConfig(['type' => 'OPENID']),
        ]);

        self::assertTrue($service->hasRedirectProviderConfigured());
        self::assertTrue($service->isPasswordLocked($this->userWithKey('authentik')));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function brokenNonOpenidEntries(): array
    {
        return [
            'not a map'           => [['internal' => ['type' => 'internal'], 'other' => null]],
            'missing type'        => [['internal' => ['type' => 'internal'], 'other' => ['issuer' => 'https://idp.test/']]],
            'unknown type'        => [['internal' => ['type' => 'internl']]],
            'internal not a map'  => [['internal' => null, 'sso' => self::openidConfig()]],
            'openid keyed internal' => [['internal' => self::openidConfig()]],
        ];
    }

    /**
     * @param array<string, mixed> $authProviders
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenNonOpenidEntries')]
    public function testBrokenNonOpenidEntryIsFatal(array $authProviders): void
    {
        $this->expectException(\Throwable::class);

        $this->serviceFromConfig($authProviders);
    }

    public function testBuildProviderWithoutTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Service::buildProvider($this->storeRegistry, 'x', []);
    }

    public function testInjectedLoggerReachesOpenidProvidersBuiltFromConfig(): void
    {
        $logger  = new ServiceTestLogger();
        $service = $this->serviceFromConfig(['authentik' => self::openidConfig()], $logger);

        $session = new Session(new MockArraySessionStorage());

        try {
            $service->getRedirectProviders()['authentik']->handleCallback(
                new Request(['code' => 'c', 'state' => 's']),
                'https://ci.test/session/openid-callback/authentik',
                $session
            );
            self::fail('Expected OpenidException');
        } catch (OpenidException) {
        }

        self::assertStringContainsString('OpenID Connect login failed: provider=authentik', $logger->all());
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
            'authentik' => self::openidConfig(),
            'broken'    => self::openidConfig(['client_secret' => '']),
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
            'authentik' => self::openidConfig(),
        ]);

        self::assertTrue($service->isPasswordProviderKey(null));
        self::assertTrue($service->isPasswordProviderKey(''));
        self::assertTrue($service->isPasswordProviderKey('internal'));
        self::assertFalse($service->isPasswordProviderKey('authentik'));
        self::assertFalse($service->isPasswordProviderKey('ldap'));
    }

    public function testOpenidProviderReceivesPasswordProviderKeyChecker(): void
    {
        $service  = $this->serviceFromConfig([
            'internal'  => ['type' => 'internal'],
            'authentik' => self::openidConfig(),
        ]);
        $provider = $service->getRedirectProviders()['authentik'];
        self::assertInstanceOf(Openid::class, $provider);

        $checker = new \ReflectionProperty(Openid::class, 'isPasswordProviderKey')->getValue($provider);
        self::assertInstanceOf(\Closure::class, $checker);
        self::assertTrue($checker('internal'));
        self::assertFalse($checker('authentik'));
    }
}

class DummyProvider extends AbstractProvider
{
    #[\Override]
    public function checkRequirements(): void
    {
    }

    #[\Override]
    public function provisionUser(?string $identifier): ?User
    {
        return null;
    }
}

class ServiceTestLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = $level . ' ' . $message . ' ' . \json_encode($context);
    }

    public function all(): string
    {
        return \implode("\n", $this->lines);
    }
}
