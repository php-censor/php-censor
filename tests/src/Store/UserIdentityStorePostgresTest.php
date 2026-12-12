<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Store;

use DateTime;
use Override;
use PDOException;
use PHPCensor\Model\User;
use PHPCensor\Model\UserIdentity;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\PHPCensor\BasePostgresTestCase;
use UnexpectedValueException;

use function array_keys;

/**
 * @internal
 */
#[CoversNothing]
class UserIdentityStorePostgresTest extends BasePostgresTestCase
{
    private const string ISSUER = 'https://idp.example.test';

    private UserIdentityStore $store;

    private UserStore $userStore;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new UserIdentityStore($this->databaseManager, $this->storeRegistry);
        $this->userStore = new UserStore($this->databaseManager, $this->storeRegistry);
    }

    #[Override]
    protected function getTestData(): array
    {
        return [
            'users' => [
                [
                    'email' => 'John@Test.test',
                    'hash' => 'abc1',
                    'name' => 'user 1',
                    'is_admin' => 1,
                ],
                [
                    'email' => 'user2@test.test',
                    'hash' => 'abc2',
                    'name' => 'user 2',
                    'is_admin' => 0,
                ],
            ],
            'user_identities' => [
                [
                    'user_id' => 1,
                    'issuer' => self::ISSUER,
                    'subject' => 'Alice',
                    'create_date' => '2026-01-01 01:01:00',
                ],
            ],
        ];
    }

    public function testGetByIssuerAndSubject(): void
    {
        $identity = $this->store->getByIssuerAndSubject(self::ISSUER, 'Alice');

        $this->assertInstanceOf(UserIdentity::class, $identity);
        $this->assertSame(1, $identity->getUserId());
        $this->assertSame(self::ISSUER, $identity->getIssuer());
        $this->assertSame('Alice', $identity->getSubject());
        $this->assertNull($identity->getLastLoginDate());

        $this->assertNull($this->store->getByIssuerAndSubject(self::ISSUER, 'Bob'));
        $this->assertNull($this->store->getByIssuerAndSubject('https://other.example.test', 'Alice'));
    }

    public function testSubjectIsCaseSensitive(): void
    {
        $this->assertNull($this->store->getByIssuerAndSubject(self::ISSUER, 'alice'));
        $this->assertNull($this->store->getByIssuerAndSubject('HTTPS://IDP.EXAMPLE.TEST', 'Alice'));
    }

    public function testUniqueIssuerSubject(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        $identity->setUserId(2);
        $identity->setIssuer(self::ISSUER);
        $identity->setSubject('Alice');
        $identity->setCreateDate(new DateTime());

        $this->expectException(PDOException::class);

        $this->store->save($identity);
    }

    public function testSaveAndUpdateLastLoginDate(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        $identity->setUserId(2);
        $identity->setIssuer(self::ISSUER);
        $identity->setSubject('alice');
        $identity->setCreateDate(new DateTime());

        $saved = $this->store->save($identity);
        $this->assertInstanceOf(UserIdentity::class, $saved);
        $this->assertSame(2, $saved->getUserId());

        $saved->setLastLoginDate(new DateTime());
        $this->store->save($saved);

        $found = $this->store->getByIssuerAndSubject(self::ISSUER, 'alice');
        $this->assertNotNull($found->getLastLoginDate());
    }

    public function testDeleteUserCascades(): void
    {
        $this->assertNotNull($this->store->getByIssuerAndSubject(self::ISSUER, 'Alice'));

        $this->connection->exec('DELETE FROM "users" WHERE "id" = 1');

        $this->assertNull($this->store->getByIssuerAndSubject(self::ISSUER, 'Alice'));
    }

    public function testHasAnyForUser(): void
    {
        $this->assertTrue($this->store->hasAnyForUser(1));
        $this->assertFalse($this->store->hasAnyForUser(2));
        $this->assertFalse($this->store->hasAnyForUser(999));
    }

    public function testGetLastLoginDatesByUser(): void
    {
        $dates = $this->store->getLastLoginDatesByUser();

        $this->assertSame([1], array_keys($dates));
        $this->assertNull($dates[1]);
    }

    public function testGetByEmailCaseInsensitive(): void
    {
        $user = $this->userStore->getByEmailCaseInsensitive('john@test.TEST');

        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('John@Test.test', $user->getEmail());

        $this->assertNull($this->userStore->getByEmailCaseInsensitive('nobody@test.test'));
    }

    public function testGetByEmailCaseInsensitiveFailsClosedOnAmbiguity(): void
    {
        $this->connection->exec(
            "INSERT INTO \"users\" (\"email\", \"hash\", \"name\", \"is_admin\") VALUES ('john@test.test', 'abc3', 'user 3', 0)"
        );

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Several users match this email ignoring case.');

        $this->userStore->getByEmailCaseInsensitive('JOHN@test.test');
    }
}
