<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\Openid;

use Closure;
use DateTime;
use Override;
use PHPCensor\Model\User;
use PHPCensor\Model\UserIdentity;
use PHPCensor\Security\Authentication\Openid\AccessDeniedException;
use PHPCensor\Security\Authentication\Openid\AccountResolver;
use PHPCensor\Service\UserService;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use RuntimeException;
use UnexpectedValueException;

use function array_merge;
use function ctype_xdigit;
use function in_array;
use function str_repeat;
use function strlen;

/**
 * @internal
 */
#[CoversNothing]
class AccountResolverTest extends TestCase
{
    use ProphecyTrait;

    private const string ISSUER = 'https://idp.test/app/';
    private const string KEY = 'authentik';

    /** @var ObjectProphecy<UserStore> */
    private ObjectProphecy $users;

    /** @var ObjectProphecy<UserIdentityStore> */
    private ObjectProphecy $identities;

    /** @var ObjectProphecy<UserService> */
    private ObjectProphecy $userService;

    private StoreRegistry $registry;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = $this->prophesize(StoreRegistry::class)->reveal();
        $this->users = $this->prophesize(UserStore::class);
        $this->identities = $this->prophesize(UserIdentityStore::class);
        $this->userService = $this->prophesize(UserService::class);

        $this->identities->getByIssuerAndSubject(Argument::cetera())->willReturn(null);
        $this->identities->hasAnyForUser(Argument::any())->willReturn(true);
        $registry = $this->registry;
        $this->identities->newIdentity()->will(static fn (): UserIdentity => new UserIdentity($registry));
        $this->identities->save(Argument::type(UserIdentity::class))->will(static fn (array $args) => $args[0]);
        $this->users->getByEmailCaseInsensitive(Argument::any())->willReturn(null);
        $this->users->getByEmailOrName(Argument::any())->willReturn(null);
        $this->users->delete(Argument::any())->willReturn(true);
        $this->users->save(Argument::type(User::class))->will(static fn (array $args) => $args[0]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolver(array $options = [], ?Closure $isPassword = null): AccountResolver
    {
        return new AccountResolver(
            $this->users->reveal(),
            $this->identities->reveal(),
            $this->userService->reveal(),
            self::KEY,
            $options,
            $isPassword ?? static fn (?string $key): bool => null === $key || '' === $key || in_array($key, ['internal', 'ldap'], true),
        );
    }

    private function user(int $id = 7, string $providerKey = 'internal', bool $admin = false, string $email = 'john@example.com'): User
    {
        return new User($this->registry, [
            'id' => $id,
            'email' => $email,
            'name' => 'John',
            'is_admin' => $admin ? 1 : 0,
            'provider_key' => $providerKey,
            'language' => 'fr',
            'per_page' => 50,
        ]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertDenied(string $langKey, AccountResolver $resolver, array $claims): AccessDeniedException
    {
        try {
            $resolver->resolve($claims, self::ISSUER);
        } catch (AccessDeniedException $e) {
            $this->assertSame($langKey, $e->getLangKey());

            return $e;
        }

        $this->fail('AccessDeniedException expected.');
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(array $extra = []): array
    {
        return array_merge([
            'sub' => 'sub-1',
            'email' => 'john@example.com',
            'email_verified' => true,
            'preferred_username' => 'john',
        ], $extra);
    }

    private function expectCreation(User $created, string $name = 'john'): void
    {
        $this->userService
            ->createUser($name, Argument::type('string'), self::KEY, Argument::type('array'), Argument::that(
                static fn (string $p): bool => 64 === strlen($p) && ctype_xdigit($p)
            ), false)
            ->shouldBeCalled()
            ->willReturn($created)
        ;
    }

    public function testNoEmailDenied(): void
    {
        $e = $this->assertDenied('openid_error_no_email', $this->resolver(), ['sub' => 'x']);
        $this->assertStringNotContainsString('@', $e->getMessage());
        $this->assertDenied('openid_error_no_email', $this->resolver(), ['sub' => 'x', 'email' => '']);
        $this->assertDenied('openid_error_no_email', $this->resolver(), ['sub' => 'x', 'email' => ['a@b.c']]);
    }

    public function testMalformedEmailsDeniedWithoutCreateOrSave(): void
    {
        $this->userService->createUser(Argument::cetera())->shouldNotBeCalled();
        $this->users->save(Argument::any())->shouldNotBeCalled();
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $resolver = $this->resolver(['allowed_domains' => ['example.com']]);
        $this->assertDenied('openid_error_no_email', $resolver, $this->claims(['email' => 'x@evil.com@example.com']));
        $this->assertDenied('openid_error_no_email', $this->resolver(), $this->claims(['email' => 'admin@x.com ']));
        $this->assertDenied('openid_error_no_email', $this->resolver(), $this->claims(['email' => ' admin@x.com']));
    }

    public function testNameIsTrimmedAndBlankFallsThrough(): void
    {
        $this->userService->createUser('Jo Name', 'john@example.com', self::KEY, Argument::cetera())->shouldBeCalled()->willReturn($this->user(9, self::KEY));

        $this->resolver()->resolve($this->claims(['preferred_username' => '   ', 'name' => '  Jo Name ']), self::ISSUER);
    }

    public function testEvilPrefixDomainNotAllowed(): void
    {
        $this->assertDenied('openid_error_not_allowed', $this->resolver(['allowed_domains' => ['example.com']]), $this->claims(['email' => 'john@evil-example.com']));
    }

    #[DataProvider('malformedGroups')]
    public function testMalformedGroupsDeniedForAllowedGroups(mixed $groups): void
    {
        $this->assertDenied('openid_error_not_allowed', $this->resolver(['allowed_groups' => ['admins', '1']]), $this->claims(['groups' => $groups]));
    }

    #[DataProvider('malformedGroups')]
    public function testMalformedGroupsDoNotPromoteAdmin(mixed $groups): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $user = $this->user(7, self::KEY, false);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($user);

        $this->resolver(['admin_groups' => ['admins', '1']])->resolve($this->claims(['groups' => $groups]), self::ISSUER);

        $this->assertFalse($user->getIsAdmin());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedGroups(): iterable
    {
        return ['nested' => [[['admins']]], 'int' => [[1]], 'null' => [null]];
    }

    public function testAllowedDomainsRequiresVerifiedEmail(): void
    {
        $resolver = $this->resolver(['allowed_domains' => ['example.com']]);

        $this->assertDenied('openid_error_email_not_verified', $resolver, $this->claims(['email_verified' => false]));
        $this->assertDenied('openid_error_email_not_verified', $resolver, $this->claims(['email_verified' => 'true']));
    }

    public function testAllowedDomainsCaseInsensitive(): void
    {
        $created = $this->user(9, self::KEY, false, 'John@Example.COM');
        $this->expectCreation($created);

        $resolver = $this->resolver(['allowed_domains' => ['example.com']]);

        $this->assertSame($created, $resolver->resolve($this->claims(['email' => 'John@Example.COM']), self::ISSUER));
    }

    public function testDomainNotAllowedDenied(): void
    {
        $resolver = $this->resolver(['allowed_domains' => ['example.com']]);

        $this->assertDenied('openid_error_not_allowed', $resolver, $this->claims(['email' => 'john@evil.test']));
        $this->assertDenied('openid_error_not_allowed', $resolver, $this->claims(['email' => 'john@example.com.evil.test']));
        $this->assertDenied('openid_error_not_allowed', $resolver, $this->claims(['email' => 'example.com@evil.test']));
    }

    public function testAllowedGroupsNoIntersectionDenied(): void
    {
        $resolver = $this->resolver(['allowed_groups' => ['ci']]);

        $this->assertDenied('openid_error_not_allowed', $resolver, $this->claims(['groups' => ['other']]));
        $this->assertDenied('openid_error_not_allowed', $resolver, $this->claims());
    }

    public function testAllowedGroupsStringClaimAccepted(): void
    {
        $created = $this->user(9, self::KEY);
        $this->expectCreation($created);

        $resolver = $this->resolver(['allowed_groups' => ['ci']]);

        $this->assertSame($created, $resolver->resolve($this->claims(['groups' => 'ci']), self::ISSUER));
    }

    public function testCustomGroupsClaim(): void
    {
        $resolver = $this->resolver(['allowed_groups' => ['ci'], 'groups_claim' => 'roles']);

        $this->assertDenied('openid_error_not_allowed', $resolver, $this->claims(['groups' => ['ci']]));
    }

    public function testKnownIdentityReturnsUserAndUpdatesLastLogin(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $user = $this->user(7, self::KEY);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($user);
        $this->identities->save($identity)->shouldBeCalled()->willReturn($identity);
        $this->users->getByEmailCaseInsensitive(Argument::any())->shouldNotBeCalled();
        $this->userService->createUser(Argument::cetera())->shouldNotBeCalled();

        $result = $this->resolver()->resolve($this->claims(['email' => 'new@example.com', 'name' => 'Other']), self::ISSUER);

        $this->assertSame($user, $result);
        $this->assertSame('john@example.com', $result->getEmail());
        $this->assertSame('John', $result->getName());
        $this->assertInstanceOf(DateTime::class, $identity->getLastLoginDate());
    }

    public function testKnownIdentityWithMissingUserDenied(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn(null);

        $this->assertDenied('openid_error_not_allowed', $this->resolver(), $this->claims());
    }

    public function testKnownIdentityStillSubjectToAccessFilters(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($this->user(7, self::KEY));

        $this->assertDenied('openid_error_not_allowed', $this->resolver(['allowed_groups' => ['ci']]), $this->claims(['groups' => []]));
    }

    public function testExistingEmailRefusedWhenLinkingDisabledByDefault(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user());
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $this->assertDenied('openid_error_account_exists', $this->resolver(), $this->claims());
    }

    public function testAmbiguousEmailDeniedFailClosed(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willThrow(new UnexpectedValueException('Several users match this email ignoring case.'));
        $this->userService->createUser(Argument::cetera())->shouldNotBeCalled();

        $e = $this->assertDenied('openid_error_account_exists', $this->resolver(['link_existing_users' => true]), $this->claims());
        $this->assertStringNotContainsString('john@example.com', $e->getMessage());
    }

    public function testLinkLocalNonAdminWhenEnabledAndVerified(): void
    {
        $user = $this->user(7, 'internal');
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($user);
        $this->identities->save(Argument::that(
            static fn (UserIdentity $i): bool => 7 === $i->getUserId()
                && self::ISSUER === $i->getIssuer()
                && 'sub-1' === $i->getSubject()
                && $i->getLastLoginDate() instanceof DateTime
        ))->shouldBeCalled()->will(static fn (array $args) => $args[0]);
        $this->userService->createUser(Argument::cetera())->shouldNotBeCalled();

        $result = $this->resolver(['link_existing_users' => true])->resolve($this->claims(), self::ISSUER);

        $this->assertSame($user, $result);
        $this->assertSame('internal', $result->getProviderKey());
    }

    public function testLinkRefusedForAdminAccount(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user(7, 'internal', true));
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $this->assertDenied('openid_error_account_exists', $this->resolver(['link_existing_users' => true]), $this->claims());
    }

    public function testLinkRefusedForOpenidAccount(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user(7, 'otheridp'));
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $this->assertDenied('openid_error_account_exists', $this->resolver(['link_existing_users' => true]), $this->claims());
        // Own provider key is a redirect provider too.
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user(7, self::KEY));
        $this->assertDenied('openid_error_account_exists', $this->resolver(['link_existing_users' => true]), $this->claims());
    }

    public function testLinkRefusedWhenEmailNotVerified(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user());
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $this->assertDenied('openid_error_email_not_verified', $this->resolver(['link_existing_users' => true]), $this->claims(['email_verified' => false]));
    }

    public function testEmailVerifiedStringTrueIsNotVerified(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user());

        $this->assertDenied('openid_error_email_not_verified', $this->resolver(['link_existing_users' => true]), $this->claims(['email_verified' => 'true']));
        $this->assertDenied('openid_error_email_not_verified', $this->resolver(['link_existing_users' => true]), $this->claims(['email_verified' => 1]));
    }

    public function testTrustEmailIgnoresFalseEmailVerifiedClaim(): void
    {
        $created = $this->user(9, self::KEY);
        $this->expectCreation($created);

        $result = $this->resolver(['trust_email' => true])->resolve($this->claims(['email_verified' => false]), self::ISSUER);

        $this->assertSame($created, $result);
    }

    public function testTrustEmailAllowsCreateWithoutEmailVerified(): void
    {
        $created = $this->user(9, self::KEY);
        $this->expectCreation($created);

        $claims = $this->claims();
        unset($claims['email_verified']);

        $this->assertSame($created, $this->resolver(['trust_email' => true])->resolve($claims, self::ISSUER));
    }

    public function testCreateUserWhenVerified(): void
    {
        $created = $this->user(9, self::KEY, false);
        $this->expectCreation($created, 'john');
        $this->identities->save(Argument::that(
            static fn (UserIdentity $i): bool => 9 === $i->getUserId() && self::ISSUER === $i->getIssuer() && 'sub-1' === $i->getSubject()
        ))->shouldBeCalled()->will(static fn (array $args) => $args[0]);

        $result = $this->resolver()->resolve($this->claims(), self::ISSUER);

        $this->assertSame($created, $result);
        $this->assertSame(self::KEY, $result->getProviderKey());
        $this->assertFalse($result->getIsAdmin());
    }

    public function testNameFallbacks(): void
    {
        $this->userService->createUser('Jo Name', 'john@example.com', self::KEY, Argument::cetera())->shouldBeCalled()->willReturn($this->user(9, self::KEY));
        $this->resolver()->resolve($this->claims(['preferred_username' => null, 'name' => 'Jo Name']), self::ISSUER);

        $claims = $this->claims();
        unset($claims['preferred_username']);
        $this->userService->createUser('john', 'john@example.com', self::KEY, Argument::cetera())->shouldBeCalled()->willReturn($this->user(9, self::KEY));
        $this->resolver()->resolve($claims, self::ISSUER);
    }

    public function testNameTruncatedTo250Characters(): void
    {
        $long = str_repeat('a', 300);
        $this->userService
            ->createUser(str_repeat('a', 250), Argument::cetera())
            ->shouldBeCalled()
            ->willReturn($this->user(9, self::KEY))
        ;

        $this->resolver()->resolve($this->claims(['preferred_username' => $long]), self::ISSUER);
    }

    public function testCreateRefusedWhenEmailNotVerified(): void
    {
        $this->userService->createUser(Argument::cetera())->shouldNotBeCalled();

        $this->assertDenied('openid_error_email_not_verified', $this->resolver(), $this->claims(['email_verified' => false]));
    }

    public function testCreatedNameCollidingWithExistingUserFallsBackToEmail(): void
    {
        $this->users->getByEmailOrName('john')->willReturn($this->user(2, 'internal', false, 'other@example.com'));
        $this->userService
            ->createUser('john@example.com', 'john@example.com', self::KEY, Argument::cetera())
            ->shouldBeCalled()
            ->willReturn($this->user(9, self::KEY))
        ;

        $this->resolver()->resolve($this->claims(), self::ISSUER);
    }

    public function testIdentityInsertFailureDeletesCreatedUser(): void
    {
        $created = $this->user(9, self::KEY);
        $this->expectCreation($created);
        $this->identities->save(Argument::type(UserIdentity::class))->willThrow(new RuntimeException('duplicate'));
        $this->users->delete($created)->shouldBeCalled()->willReturn(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate');

        $this->resolver()->resolve($this->claims(), self::ISSUER);
    }

    public function testAdminSyncPromotesAndDemotesOwnUsers(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $user = $this->user(7, self::KEY, false);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($user);
        $saved = [];
        $this->users->save($user)->will(static function (array $args) use (&$saved) {
            $saved[] = $args[0]->getIsAdmin();

            return $args[0];
        });
        $resolver = $this->resolver(['admin_groups' => ['admins']]);

        $resolver->resolve($this->claims(['groups' => ['admins', 'x']]), self::ISSUER);
        $this->assertTrue($user->getIsAdmin());

        $resolver->resolve($this->claims(['groups' => ['x']]), self::ISSUER);
        $this->assertFalse($user->getIsAdmin());

        $this->users->save($user)->shouldHaveBeenCalledTimes(2);
        $this->assertSame([true, false], $saved);
    }

    public function testAdminSyncAppliesToNewlyCreatedUser(): void
    {
        $created = $this->user(9, self::KEY, false);
        $this->userService->createUser('john', Argument::cetera())->willReturn($created);

        $this->resolver(['admin_groups' => ['admins']])->resolve($this->claims(['groups' => ['admins']]), self::ISSUER);

        $this->assertTrue($created->getIsAdmin());
        $this->users->save($created)->shouldHaveBeenCalled();
    }

    public function testAdminSyncNeverTouchesLinkedLocalUser(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $admin = $this->user(7, 'internal', true);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($admin);
        $this->users->save(Argument::any())->shouldNotBeCalled();

        $this->resolver(['admin_groups' => ['admins']])->resolve($this->claims(['groups' => []]), self::ISSUER);

        $this->assertTrue($admin->getIsAdmin());
    }

    public function testNoAdminGroupsNeverChangesAdminFlag(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $admin = $this->user(7, self::KEY, true);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($admin);
        $this->users->save(Argument::any())->shouldNotBeCalled();

        $this->resolver()->resolve($this->claims(['groups' => ['admins']]), self::ISSUER);

        $this->assertTrue($admin->getIsAdmin());
    }

    public function testAdminSyncDoesNotResetLanguageOrPerPage(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $user = $this->user(7, self::KEY, false);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($user);
        $this->userService->updateUser(Argument::cetera())->shouldNotBeCalled();
        $this->users->save(Argument::that(
            static fn (User $u): bool => 'fr' === $u->getLanguage() && 50 === $u->getPerPage() && $u->getIsAdmin()
        ))->shouldBeCalled()->will(static fn (array $args) => $args[0]);

        $this->resolver(['admin_groups' => ['admins']])->resolve($this->claims(['groups' => ['admins']]), self::ISSUER);
    }

    public function testAdminSyncAppliesToAccountCreatedUnderRenamedKey(): void
    {
        // Created by this IdP under an old (renamed) provider key: still an OpenID Connect account, still synced.
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $user = $this->user(7, 'old-sso', true);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($user);

        $this->resolver(['admin_groups' => ['admins']])->resolve($this->claims(['groups' => ['x']]), self::ISSUER);

        $this->assertFalse($user->getIsAdmin());
        $this->users->save($user)->shouldHaveBeenCalled();
    }

    public function testAdminSyncNeverTouchesLinkedLdapUser(): void
    {
        $identity = new UserIdentity($this->registry, ['id' => 3, 'user_id' => 7, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
        $user = $this->user(7, 'ldap', false);
        $this->identities->getByIssuerAndSubject(self::ISSUER, 'sub-1')->willReturn($identity);
        $this->users->getById(7)->willReturn($user);
        $this->users->save(Argument::any())->shouldNotBeCalled();

        $this->resolver(['admin_groups' => ['admins']])->resolve($this->claims(['groups' => ['admins']]), self::ISSUER);

        $this->assertFalse($user->getIsAdmin());
    }

    public function testOrphanAccountOfThisProviderIsAdopted(): void
    {
        // Left behind by a creation whose identity insert failed: same provider, no identity at all.
        $orphan = $this->user(7, self::KEY, false);
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($orphan);
        $this->identities->hasAnyForUser(7)->willReturn(false);
        $this->identities->save(Argument::that(
            static fn (UserIdentity $i): bool => 7 === $i->getUserId()
                && self::ISSUER === $i->getIssuer()
                && 'sub-1' === $i->getSubject()
                && $i->getLastLoginDate() instanceof DateTime
        ))->shouldBeCalledOnce()->will(static fn (array $args) => $args[0]);
        $this->userService->createUser(Argument::cetera())->shouldNotBeCalled();

        $result = $this->resolver(['admin_groups' => ['admins']])->resolve($this->claims(['groups' => ['admins']]), self::ISSUER);

        $this->assertSame($orphan, $result);
        $this->assertTrue($orphan->getIsAdmin());
    }

    public function testAccountOfThisProviderWithAnotherIdentityStillRefused(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user(7, self::KEY));
        $this->identities->hasAnyForUser(7)->willReturn(true);
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $this->assertDenied('openid_error_account_exists', $this->resolver(), $this->claims());
        $this->assertDenied('openid_error_account_exists', $this->resolver(['link_existing_users' => true]), $this->claims());
    }

    public function testOrphanAccountNotAdoptedWithoutVerifiedEmail(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user(7, self::KEY));
        $this->identities->hasAnyForUser(7)->willReturn(false);
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $this->assertDenied('openid_error_account_exists', $this->resolver(), $this->claims(['email_verified' => false]));
    }

    public function testAdminAccountOfThisProviderWithoutIdentityIsNotAdopted(): void
    {
        // A genuine orphan is never admin: an admin carrying this key (e.g. a reused key) must not be adopted.
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user(7, self::KEY, true));
        $this->identities->hasAnyForUser(7)->willReturn(false);
        $this->identities->save(Argument::any())->shouldNotBeCalled();
        $this->users->save(Argument::any())->shouldNotBeCalled();
        $this->userService->createUser(Argument::cetera())->shouldNotBeCalled();

        $this->assertDenied('openid_error_account_exists', $this->resolver(['admin_groups' => ['admins']]), $this->claims(['groups' => ['admins']]));
        $this->assertDenied('openid_error_account_exists', $this->resolver(['link_existing_users' => true]), $this->claims());
    }

    public function testOrphanCheckNotDoneForAccountOfAnotherProvider(): void
    {
        $this->users->getByEmailCaseInsensitive('john@example.com')->willReturn($this->user(7, 'internal'));
        $this->identities->hasAnyForUser(Argument::any())->shouldNotBeCalled();
        $this->identities->save(Argument::any())->shouldNotBeCalled();

        $this->assertDenied('openid_error_account_exists', $this->resolver(), $this->claims());
    }

    public function testNameWithCharacterOutsideBmpFallsBackToEmail(): void
    {
        $this->userService
            ->createUser('john@example.com', 'john@example.com', self::KEY, Argument::cetera())
            ->shouldBeCalled()
            ->willReturn($this->user(9, self::KEY))
        ;

        $this->resolver()->resolve($this->claims(['preferred_username' => "John \u{1F600}"]), self::ISSUER);
    }

    public function testInvalidUtf8NameFallsBackToEmail(): void
    {
        $this->userService
            ->createUser('john@example.com', 'john@example.com', self::KEY, Argument::cetera())
            ->shouldBeCalled()
            ->willReturn($this->user(9, self::KEY))
        ;

        $this->resolver()->resolve($this->claims(['preferred_username' => "John \xC3\x28"]), self::ISSUER);
    }

    public function testNameWithBmpCharactersKept(): void
    {
        $this->userService
            ->createUser('Zoë 東京', 'john@example.com', self::KEY, Argument::cetera())
            ->shouldBeCalled()
            ->willReturn($this->user(9, self::KEY))
        ;

        $this->resolver()->resolve($this->claims(['preferred_username' => 'Zoë 東京']), self::ISSUER);
    }
}
