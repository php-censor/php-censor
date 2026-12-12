<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use DateTime;
use Override;
use PDOException;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\Model\Project;
use PHPCensor\Model\ProjectGroup;
use PHPCensor\Store;
use PHPCensor\Store\ProjectGroupStore;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * @internal
 */
#[CoversNothing]
class StorePostgresTest extends BasePostgresTestCase
{
    private Store $store;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new ProjectGroupStore($this->databaseManager, $this->storeRegistry);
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
            'project_groups' => [
                [
                    'title' => 'group 1',
                    'create_date' => '2014-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'title' => 'group 2',
                    'create_date' => '2015-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'title' => 'group 3',
                    'create_date' => '2016-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'title' => 'group 4',
                    'create_date' => '2017-01-01 01:01:00',
                    'user_id' => 1,
                ],
                [
                    'title' => 'group 5',
                    'create_date' => '2018-01-01 01:01:00',
                    'user_id' => 2,
                ],
                [
                    'title' => 'group 6',
                    'create_date' => '2018-02-01 01:01:00',
                    'user_id' => 3,
                ],
                [
                    'title' => 'group 7',
                    'create_date' => '2018-03-01 01:01:00',
                    'user_id' => 4,
                ],
            ],
        ];
    }

    public function testGetByIdSuccess(): void
    {
        /** @var ProjectGroup $newModel */
        $model = $this->store->getById(4);

        $this->assertInstanceOf(ProjectGroup::class, $model);
        $this->assertSame(4, $model->getId());
        $this->assertSame('group 4', $model->getTitle());
        $this->assertSame(1, $model->getUserId());
    }

    public function testGetByIdFailed(): void
    {
        /** @var ProjectGroup $newModel */
        $model = $this->store->getById(10);

        $this->assertNull($model);
    }

    public function testGetWhere(): void
    {
        $data = $this->store->getWhere([], 3, 1, ['id' => 'DESC']);
        $this->assertSame(7, $data['count']);
        $this->assertCount(3, $data['items']);

        $this->assertSame(6, $data['items'][0]->getId());
        $this->assertSame(5, $data['items'][1]->getId());
        $this->assertSame(4, $data['items'][2]->getId());

        $data = $this->store->getWhere(['project_groups.user_id' => 1], 100, 0, ['id' => 'ASC']);
        $this->assertSame(4, $data['count']);
        $this->assertCount(4, $data['items']);

        $this->assertSame(1, $data['items'][0]->getId());
        $this->assertSame(2, $data['items'][1]->getId());
        $this->assertSame(3, $data['items'][2]->getId());
        $this->assertSame(4, $data['items'][3]->getId());

        try {
            $data = $this->store->getWhere(['' => 0], 100, 0, ['id' => 'ASC']);
        } catch (InvalidArgumentException $e) {
            $this->assertSame('You cannot have an empty field name.', $e->getMessage());
        }

        try {
            $data = $this->store->getWhere(['unknown' => 0], 1, 0, ['id' => 'ASC']);
        } catch (PDOException $e) {
            $this->assertInstanceOf('\PDOException', $e);
        }
    }

    public function testSaveByInsert(): void
    {
        $model = new ProjectGroup($this->storeRegistry);

        $model->setTitle('group 8');
        $model->setCreateDate(new DateTime());
        $model->setUserId(1);

        $this->store->save($model);

        /** @var ProjectGroup $newModel */
        $newModel = $this->store->getById(8);

        $this->assertSame(8, $newModel->getId());
        $this->assertSame('group 8', $newModel->getTitle());
        $this->assertSame(1, $newModel->getUserId());
    }

    public function testSaveByUpdate(): void
    {
        $model = $this->store->getById(7);
        $model->setTitle('group 100');

        $this->store->save($model);
        $newModel = $this->store->getById(7);

        $this->assertSame(7, $newModel->getId());
        $this->assertSame('group 100', $newModel->getTitle());

        // Without changes
        $model = $this->store->getById(6);

        $this->store->save($model);

        $newModel = $this->store->getById(6);

        $this->assertSame(6, $newModel->getId());
        $this->assertSame('group 6', $newModel->getTitle());

        // Wrong Model
        try {
            $model = new Project($this->storeRegistry);
            $model->setId(10);
            $model->setCreateDate(new DateTime());
            $model->setUserId(1);

            $this->store->save($model);
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'PHPCensor\Model\Project is an invalid model type for this store.',
                $e->getMessage()
            );
        }
    }

    public function testDelete(): void
    {
        $model = $this->store->getById(5);
        $this->store->delete($model);

        $newModel = $this->store->getById(5);

        $this->assertNull($newModel);

        // Wrong Model
        try {
            $model = new Project($this->storeRegistry);
            $model->setId(20);
            $model->setCreateDate(new DateTime());
            $model->setUserId(5);

            $this->store->delete($model);
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'PHPCensor\Model\Project is an invalid model type for this store.',
                $e->getMessage()
            );
        }
    }
}
