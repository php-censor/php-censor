<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Store;

use PHPCensor\Model\User;
use PHPCensor\Model\UserIdentity;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use Tests\PHPCensor\BasePostgresTestCase;

class UserIdentityStorePostgresTest extends BasePostgresTestCase
{
    private const string ISSUER = 'https://idp.example.test';

    private UserIdentityStore $store;

    private UserStore $userStore;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store     = new UserIdentityStore($this->databaseManager, $this->storeRegistry);
        $this->userStore = new UserStore($this->databaseManager, $this->storeRegistry);
    }

    #[\Override]
    protected function getTestData(): array
    {
        return [
            'users' => [
                [
                    'email'    => 'John@Test.test',
                    'hash'     => 'abc1',
                    'name'     => 'user 1',
                    'is_admin' => 1,
                ],
                [
                    'email'    => 'user2@test.test',
                    'hash'     => 'abc2',
                    'name'     => 'user 2',
                    'is_admin' => 0,
                ],
            ],
            'user_identities' => [
                [
                    'user_id'     => 1,
                    'issuer'      => self::ISSUER,
                    'subject'     => 'Alice',
                    'create_date' => '2026-01-01 01:01:00',
                ],
            ],
        ];
    }

    public function testGetByIssuerAndSubject(): void
    {
        $identity = $this->store->getByIssuerAndSubject(self::ISSUER, 'Alice');

        self::assertInstanceOf(UserIdentity::class, $identity);
        self::assertSame(1, $identity->getUserId());
        self::assertSame(self::ISSUER, $identity->getIssuer());
        self::assertSame('Alice', $identity->getSubject());
        self::assertNull($identity->getLastLoginDate());

        self::assertNull($this->store->getByIssuerAndSubject(self::ISSUER, 'Bob'));
        self::assertNull($this->store->getByIssuerAndSubject('https://other.example.test', 'Alice'));
    }

    public function testSubjectIsCaseSensitive(): void
    {
        self::assertNull($this->store->getByIssuerAndSubject(self::ISSUER, 'alice'));
        self::assertNull($this->store->getByIssuerAndSubject('HTTPS://IDP.EXAMPLE.TEST', 'Alice'));
    }

    public function testUniqueIssuerSubject(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        $identity->setUserId(2);
        $identity->setIssuer(self::ISSUER);
        $identity->setSubject('Alice');
        $identity->setCreateDate(new \DateTime());

        $this->expectException(\PDOException::class);

        $this->store->save($identity);
    }

    public function testSaveAndUpdateLastLoginDate(): void
    {
        $identity = new UserIdentity($this->storeRegistry);
        $identity->setUserId(2);
        $identity->setIssuer(self::ISSUER);
        $identity->setSubject('alice');
        $identity->setCreateDate(new \DateTime());

        $saved = $this->store->save($identity);
        self::assertInstanceOf(UserIdentity::class, $saved);
        self::assertSame(2, $saved->getUserId());

        $saved->setLastLoginDate(new \DateTime());
        $this->store->save($saved);

        $found = $this->store->getByIssuerAndSubject(self::ISSUER, 'alice');
        self::assertNotNull($found->getLastLoginDate());
    }

    public function testDeleteUserCascades(): void
    {
        self::assertNotNull($this->store->getByIssuerAndSubject(self::ISSUER, 'Alice'));

        $this->connection->exec('DELETE FROM "users" WHERE "id" = 1');

        self::assertNull($this->store->getByIssuerAndSubject(self::ISSUER, 'Alice'));
    }

    public function testHasAnyForUser(): void
    {
        self::assertTrue($this->store->hasAnyForUser(1));
        self::assertFalse($this->store->hasAnyForUser(2));
        self::assertFalse($this->store->hasAnyForUser(999));
    }

    public function testGetLastLoginDatesByUser(): void
    {
        $dates = $this->store->getLastLoginDatesByUser();

        self::assertSame([1], \array_keys($dates));
        self::assertNull($dates[1]);
    }

    public function testGetByEmailCaseInsensitive(): void
    {
        $user = $this->userStore->getByEmailCaseInsensitive('john@test.TEST');

        self::assertInstanceOf(User::class, $user);
        self::assertSame('John@Test.test', $user->getEmail());

        self::assertNull($this->userStore->getByEmailCaseInsensitive('nobody@test.test'));
    }

    public function testGetByEmailCaseInsensitiveFailsClosedOnAmbiguity(): void
    {
        $this->connection->exec(
            "INSERT INTO \"users\" (\"email\", \"hash\", \"name\", \"is_admin\") VALUES ('john@test.test', 'abc3', 'user 3', 0)"
        );

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Several users match this email ignoring case.');

        $this->userStore->getByEmailCaseInsensitive('JOHN@test.test');
    }
}
