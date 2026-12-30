<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Store;

use Override;
use PHPCensor\Model\Build;
use PHPCensor\Store\BuildStore;
use Tests\PHPCensor\BasePostgresTestCase;

/**
 * @internal
 */
class BuildStorePostgresTest extends BasePostgresTestCase
{
    private BuildStore $store;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new BuildStore($this->databaseManager, $this->storeRegistry);
    }

    #[Override]
    protected function getTestData(): array
    {
        $build = static fn (int $projectId, int $status): array => [
            'project_id' => $projectId,
            'commit_id' => 'abc',
            'status' => $status,
            'branch' => 'master',
            'create_date' => '2026-01-01 01:01:00',
        ];
        $project = static fn (string $title): array => [
            'title' => $title,
            'reference' => $title,
            'default_branch' => 'master',
            'type' => 'git',
            'group_id' => 1,
            'create_date' => '2026-01-01 01:01:00',
        ];

        return [
            'project_groups' => [['title' => 'group 1', 'create_date' => '2026-01-01 01:01:00']],
            'projects' => [$project('project 1'), $project('project 2')],
            'builds' => [
                $build(1, Build::STATUS_SUCCESS), // 1
                $build(1, Build::STATUS_PENDING), // 2
                $build(2, Build::STATUS_PENDING), // 3
                $build(1, Build::STATUS_PENDING), // 4
                $build(1, Build::STATUS_RUNNING), // 5
                $build(1, Build::STATUS_PENDING), // 6
            ],
        ];
    }

    public function testGetPreviousPendingBuildIdReturnsTheOldestOfTheProject(): void
    {
        $this->assertSame(2, $this->store->getPreviousPendingBuildId(1, 6));
    }

    public function testGetPreviousPendingBuildIdIgnoresOtherStatusesProjectsAndNewerBuilds(): void
    {
        $this->assertNull($this->store->getPreviousPendingBuildId(1, 2));
        $this->assertNull($this->store->getPreviousPendingBuildId(2, 3));
    }
}
