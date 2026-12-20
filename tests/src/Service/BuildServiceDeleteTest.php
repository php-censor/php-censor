<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Service;

use PHPCensor\BuildFactory;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\ProjectStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class BuildServiceDeleteTest extends TestCase
{
    private function createService(
        BuildStore&MockObject $buildStore,
        BuildFactory $buildFactory,
    ): BuildService {
        return new BuildService(
            $this->createStub(ConfigurationInterface::class),
            $this->createStub(StoreRegistry::class),
            $buildFactory,
            $buildStore,
            $this->createStub(ProjectStore::class)
        );
    }

    private function createBuild(int $status): Build
    {
        return new Build($this->createStub(StoreRegistry::class), [
            'id' => 10,
            'status' => $status,
            'project_id' => 1,
            'branch' => 'master',
        ]);
    }

    public function testDeletePendingBuildRequestsCancellation(): void
    {
        $buildStore = $this->createMock(BuildStore::class);
        $buildStore->expects($this->once())->method('requestCancelAndDelete')->with(10)->willReturn(true);
        $buildStore->expects($this->never())->method('delete');

        $buildFactory = $this->createStub(BuildFactory::class);
        $service = $this->createService($buildStore, $buildFactory);

        $this->assertTrue($service->deleteBuild($this->createBuild(Build::STATUS_PENDING)));
    }

    public function testDeleteRunningBuildRequestsCancellation(): void
    {
        $buildStore = $this->createMock(BuildStore::class);
        $buildStore->expects($this->once())->method('requestCancelAndDelete')->with(10)->willReturn(true);
        $buildStore->expects($this->never())->method('delete');

        $buildFactory = $this->createStub(BuildFactory::class);
        $service = $this->createService($buildStore, $buildFactory);

        $this->assertTrue($service->deleteBuild($this->createBuild(Build::STATUS_RUNNING)));
    }

    public function testDeleteAlreadyDeletedBuildIsIdempotent(): void
    {
        $build = new Build($this->createStub(StoreRegistry::class), [
            'id' => 10,
            'status' => Build::STATUS_RUNNING,
            'deleted_at' => '2026-01-01 00:00:00',
        ]);

        $buildStore = $this->createMock(BuildStore::class);
        $buildStore->expects($this->never())->method('requestCancelAndDelete');
        $buildStore->expects($this->never())->method('delete');

        $buildFactory = $this->createStub(BuildFactory::class);
        $service = $this->createService($buildStore, $buildFactory);

        $this->assertTrue($service->deleteBuild($build));
    }

    public function testDeleteFinishedBuildDeletesItImmediately(): void
    {
        $build = $this->createBuild(Build::STATUS_SUCCESS);

        $buildStore = $this->createMock(BuildStore::class);
        $buildStore->expects($this->never())->method('requestCancelAndDelete');
        $buildStore->expects($this->once())->method('delete')->with($build)->willReturn(true);

        $buildFactory = $this->createStub(BuildFactory::class);
        $service = $this->createService($buildStore, $buildFactory);

        $this->assertTrue($service->deleteBuild($build));
    }

    public function testDeleteActiveBuildThatJustFinishedDeletesItImmediately(): void
    {
        $build = $this->createBuild(Build::STATUS_RUNNING);
        $freshBuild = $this->createBuild(Build::STATUS_SUCCESS);

        $buildStore = $this->createMock(BuildStore::class);
        $buildStore->expects($this->once())->method('requestCancelAndDelete')->with(10)->willReturn(false);
        $buildStore->expects($this->once())->method('delete')->with($freshBuild)->willReturn(true);

        $buildFactory = $this->createMock(BuildFactory::class);
        $buildFactory
            ->expects($this->once())
            ->method('getBuildById')
            ->with(10)
            ->willReturn($freshBuild)
        ;

        $service = $this->createService($buildStore, $buildFactory);

        $this->assertTrue($service->deleteBuild($build));
    }
}
