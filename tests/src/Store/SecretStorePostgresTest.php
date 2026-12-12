<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Store;

use Override;
use PHPCensor\Model\Secret;
use PHPCensor\Store;
use PHPCensor\Store\SecretStore;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\PHPCensor\BasePostgresTestCase;

/**
 * @internal
 */
#[CoversNothing]
class SecretStorePostgresTest extends BasePostgresTestCase
{
    private Store $store;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new SecretStore($this->databaseManager, $this->storeRegistry);
    }

    #[Override]
    protected function getTestData(): array
    {
        return [
            'users' => [
                [
                    'email' => 'user1@test.test',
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
                [
                    'email' => 'user3@test.test',
                    'hash' => 'abc3',
                    'name' => 'user 3',
                    'is_admin' => 0,
                ],
                [
                    'email' => 'user4@test.test',
                    'hash' => 'abc4',
                    'name' => 'user 4',
                    'is_admin' => 0,
                ],
            ],
            'secrets' => [
                [
                    'name' => 'secret 1',
                    'value' => 'value 1',
                    'create_date' => '2014-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'name' => 'secret 2',
                    'value' => 'value 2',
                    'create_date' => '2015-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'name' => 'secret 3',
                    'value' => 'value 3',
                    'create_date' => '2016-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'name' => 'secret 4',
                    'value' => 'value 4',
                    'create_date' => '2017-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'name' => 'secret 5',
                    'value' => 'value 5',
                    'create_date' => '2018-01-01 01:01:00',
                    'user_id' => 2,
                ],
                [
                    'name' => 'secret 6',
                    'value' => 'value 6',
                    'create_date' => '2018-02-01 01:01:00',
                    'user_id' => 3,
                ],
                [
                    'name' => 'secret 7',
                    'value' => 'value 7',
                    'create_date' => '2018-03-01 01:01:00',
                    'user_id' => 4,
                ],
            ],
        ];
    }

    public function testGetByNamesSuccess(): void
    {
        /** @var Secret[] $result */
        $result = $this->store->getByNames(['secret 2', 'secret 5']);

        $this->assertCount(2, $result);

        $this->assertInstanceOf(Secret::class, $result['secret 2']);
        $this->assertSame('secret 2', $result['secret 2']->getName());
        $this->assertSame('value 2', $result['secret 2']->getValue());
        $this->assertSame(1, $result['secret 2']->getUserId());

        $this->assertInstanceOf(Secret::class, $result['secret 5']);
        $this->assertSame('secret 5', $result['secret 5']->getName());
        $this->assertSame('value 5', $result['secret 5']->getValue());
        $this->assertSame(2, $result['secret 5']->getUserId());
    }

    public function testGetByIdFailed(): void
    {
        /** @var Secret[] $result */
        $result = $this->store->getByNames(['secret 20', 'secret 50']);

        $this->assertCount(0, $result);
    }
}
