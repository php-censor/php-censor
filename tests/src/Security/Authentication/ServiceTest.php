<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication;

use Closure;
use InvalidArgumentException;
use Override;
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
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use Stringable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Throwable;

use function array_keys;
use function implode;
use function json_encode;

/**
 * @internal
 */
#[CoversNothing]
class ServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @var ConfigurationInterface&Stub
     */
    private Stub $configuration;
    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$this->configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;
    }

    public function testBuildBuiltinProvider(): void
    {
        $provider = Service::buildProvider($this->storeRegistry, 'test', ['type' => 'internal']);

        $this->assertInstanceOf(Internal::class, $provider);
    }

    public function testBuildAnyProvider(): void
    {
        $config = ['type' => DummyProvider::class];
        $provider = Service::buildProvider($this->storeRegistry, 'test', $config);

        $this->assertInstanceOf(DummyProvider::class, $provider);
        $this->assertSame('test', $provider->getKey());
        $this->assertSame($config, $provider->getConfig());
    }

    public function testGetProviders(): void
    {
        $a = $this->prophesize(UserProviderInterface::class)->reveal();
        $b = $this->prophesize(UserProviderInterface::class)->reveal();
        $providers = ['a' => $a, 'b' => $b];

        $service = new Service($this->configuration, $this->storeRegistry, $providers);

        $this->assertSame($providers, $service->getProviders());
    }

    public function testGetLoginPasswordProviders(): void
    {
        $a = $this->prophesize(UserProviderInterface::class)->reveal();
        $b = $this->prophesize(LoginPasswordProviderInterface::class)->reveal();
        $providers = ['a' => $a, 'b' => $b];

        $service = new Service($this->configuration, $this->storeRegistry, $providers);

        $this->assertSame(['b' => $b], $service->getLoginPasswordProviders());
    }

    /**
     * @return array<string, mixed>
     */
    private static function openidConfig(array $override = []): array
    {
        return $override + [
            'type' => 'openid',
            'label' => 'Example SSO',
            'issuer' => 'https://idp.test/app/',
            'client_id' => 'php-censor',
            'client_secret' => 'top-secret-value',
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

        $this->assertInstanceOf(Openid::class, $provider);
        $this->assertInstanceOf(RedirectProviderInterface::class, $provider);
        $this->assertSame('authentik', $provider->getKey());
        $this->assertSame('Example SSO', $provider->getLabel());
    }

    public function testGetRedirectProviders(): void
    {
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(),
            'google' => self::openidConfig(['label' => 'Google', 'issuer' => 'https://accounts.google.test']),
        ]);

        $redirect = $service->getRedirectProviders();
        $this->assertSame(['authentik', 'google'], array_keys($redirect));
        $this->assertContainsOnlyInstancesOf(RedirectProviderInterface::class, $redirect);
        $this->assertSame(['internal'], array_keys($service->getLoginPasswordProviders()));
    }

    public function testGetRedirectProvidersWithInjectedProviders(): void
    {
        $redirect = $this->prophesize(RedirectProviderInterface::class);
        $redirect->checkRequirements()->shouldBeCalledOnce();
        $password = $this->prophesize(LoginPasswordProviderInterface::class)->reveal();

        $service = new Service($this->configuration, $this->storeRegistry, ['sso' => $redirect->reveal(), 'internal' => $password], new ServiceTestLogger());

        $this->assertSame(['sso' => $redirect->reveal()], $service->getRedirectProviders());
    }

    public function testMisconfiguredOpenidProviderIsSkippedNotFatal(): void
    {
        $logger = new ServiceTestLogger();
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(['issuer' => 'http://idp.test/']),
            'nofilter' => self::openidConfig(['allow_any_user' => false]),
            'good' => self::openidConfig(),
        ], $logger);

        $this->assertSame(['good'], array_keys($service->getRedirectProviders()));
        $this->assertArrayHasKey('internal', $service->getLoginPasswordProviders());
        $this->assertArrayNotHasKey('authentik', $service->getProviders());
        $this->assertStringContainsString('authentik', $logger->all());
        $this->assertStringContainsString('nofilter', $logger->all());
        $this->assertStringNotContainsString('top-secret-value', $logger->all());
    }

    public function testInjectedRedirectProviderFailingRequirementsIsSkipped(): void
    {
        $redirect = $this->prophesize(RedirectProviderInterface::class);
        $redirect->checkRequirements()->willThrow(new OpenidException('bad config'));
        $logger = new ServiceTestLogger();

        $service = new Service($this->configuration, $this->storeRegistry, ['sso' => $redirect->reveal()], $logger);

        $this->assertSame([], $service->getRedirectProviders());
        $this->assertStringContainsString('bad config', $logger->all());
    }

    public function testNumericProviderKeyIsNotFatal(): void
    {
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            123 => self::openidConfig(),
        ]);

        $this->assertSame([], $service->getRedirectProviders());
        $this->assertArrayHasKey('internal', $service->getLoginPasswordProviders());
    }

    public function testBrokenOpenidEntriesAreSkippedNotFatal(): void
    {
        $logger = new ServiceTestLogger();
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(['type' => 'OPENID', 'issuer' => 'http://idp.test/']),
            'good' => self::openidConfig(),
        ], $logger);

        $this->assertSame(['internal', 'good'], array_keys($service->getProviders()));
        $this->assertStringContainsString('"authentik" disabled', $logger->all());
        $this->assertTrue($service->isPasswordLocked($this->userWithKey('authentik')));
    }

    public function testHasRedirectProviderConfigured(): void
    {
        $this->assertFalse($this->serviceFromConfig(['internal' => ['type' => 'internal']])->hasRedirectProviderConfigured());
        $this->assertTrue($this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(),
        ])->hasRedirectProviderConfigured());
    }

    public function testHasRedirectProviderConfiguredWithOpenidEntryFailingRequirements(): void
    {
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(['issuer' => 'http://idp.test/']),
        ]);

        $this->assertSame([], $service->getRedirectProviders());
        $this->assertTrue($service->hasRedirectProviderConfigured());
    }

    public function testHasRedirectProviderConfiguredWithOpenidEntryFailingToBuild(): void
    {
        // "OpenID Connect" (upper case) is recognised as an OpenID Connect entry; on a case-sensitive filesystem no provider class can
        // be built from it (build loop), elsewhere it is built and kept as a valid provider. Either way it counts.
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(['type' => 'OPENID']),
        ]);

        $this->assertTrue($service->hasRedirectProviderConfigured());
        $this->assertTrue($service->isPasswordLocked($this->userWithKey('authentik')));
    }

    /**
     * @param array<string, mixed> $authProviders
     */
    #[DataProvider('provideBrokenNonOpenidEntryIsFatalCases')]
    public function testBrokenNonOpenidEntryIsFatal(array $authProviders): void
    {
        $this->expectException(Throwable::class);

        $this->serviceFromConfig($authProviders);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function provideBrokenNonOpenidEntryIsFatalCases(): iterable
    {
        return [
            'not a map' => [['internal' => ['type' => 'internal'], 'other' => null]],
            'missing type' => [['internal' => ['type' => 'internal'], 'other' => ['issuer' => 'https://idp.test/']]],
            'unknown type' => [['internal' => ['type' => 'internl']]],
            'internal not a map' => [['internal' => null, 'sso' => self::openidConfig()]],
            'openid keyed internal' => [['internal' => self::openidConfig()]],
        ];
    }

    public function testBuildProviderWithoutTypeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Service::buildProvider($this->storeRegistry, 'x', []);
    }

    public function testInjectedLoggerReachesOpenidProvidersBuiltFromConfig(): void
    {
        $logger = new ServiceTestLogger();
        $service = $this->serviceFromConfig(['authentik' => self::openidConfig()], $logger);

        $session = new Session(new MockArraySessionStorage());

        try {
            $service->getRedirectProviders()['authentik']->handleCallback(
                new Request(['code' => 'c', 'state' => 's']),
                'https://ci.test/session/openid-callback/authentik',
                $session
            );
            $this->fail('Expected OpenidException');
        } catch (OpenidException) {
        }

        $this->assertStringContainsString('OpenID Connect login failed: provider=authentik', $logger->all());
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
            'internal' => ['type' => 'internal'],
            'ldap' => ['type' => 'ldap'],
            'authentik' => self::openidConfig(),
            'broken' => self::openidConfig(['client_secret' => '']),
        ]);

        $user = function (?string $key): User {
            $user = $this->prophesize(User::class);
            $user->getProviderKey()->willReturn($key);

            return $user->reveal();
        };

        $this->assertFalse($service->isPasswordLocked($user('internal')));
        $this->assertFalse($service->isPasswordLocked($user(null)));
        $this->assertFalse($service->isPasswordLocked($user('')));
        $this->assertFalse($service->isPasswordLocked($user('ldap')));
        $this->assertTrue($service->isPasswordLocked($user('authentik')));
        $this->assertTrue($service->isPasswordLocked($user('broken')));
        $this->assertTrue($service->isPasswordLocked($user('unknown')));
    }

    public function testIsPasswordProviderKey(): void
    {
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(),
        ]);

        $this->assertTrue($service->isPasswordProviderKey(null));
        $this->assertTrue($service->isPasswordProviderKey(''));
        $this->assertTrue($service->isPasswordProviderKey('internal'));
        $this->assertFalse($service->isPasswordProviderKey('authentik'));
        $this->assertFalse($service->isPasswordProviderKey('ldap'));
    }

    public function testOpenidProviderReceivesPasswordProviderKeyChecker(): void
    {
        $service = $this->serviceFromConfig([
            'internal' => ['type' => 'internal'],
            'authentik' => self::openidConfig(),
        ]);
        $provider = $service->getRedirectProviders()['authentik'];
        $this->assertInstanceOf(Openid::class, $provider);

        $checker = new ReflectionProperty(Openid::class, 'isPasswordProviderKey')->getValue($provider);
        $this->assertInstanceOf(Closure::class, $checker);
        $this->assertTrue($checker('internal'));
        $this->assertFalse($checker('authentik'));
    }
}

class DummyProvider extends AbstractProvider
{
    #[Override]
    public function checkRequirements(): void
    {
    }

    #[Override]
    public function provisionUser(?string $identifier): ?User
    {
        return null;
    }
}

class ServiceTestLogger extends AbstractLogger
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
