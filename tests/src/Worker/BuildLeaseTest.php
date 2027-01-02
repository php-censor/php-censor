<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Worker;

use Closure;
use PHPCensor\Model\Build;
use PHPCensor\Store\BuildStore;
use PHPCensor\StoreRegistry;
use PHPCensor\Worker\BuildLease;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * @internal
 */
class BuildLeaseTest extends TestCase
{
    private function createBuild(array $data = []): Build
    {
        return new Build($this->createStub(StoreRegistry::class), array_merge([
            'id' => 10,
            'status' => Build::STATUS_RUNNING,
            'cancel_requested_at' => null,
            'deleted_at' => null,
        ], $data));
    }

    private function createLease(BuildStore $store, ?Closure $onHeartbeat = null): BuildLease
    {
        $lease = new BuildLease($store, 10, 'worker-1', 'token-1', 30, $onHeartbeat, null, 0);

        $lastHeartbeatAt = new ReflectionProperty(BuildLease::class, 'lastHeartbeatAt');
        $lastHeartbeatAt->setValue($lease, 0);

        return $lease;
    }

    public function testTickRenewsLeaseAndTouchesQueue(): void
    {
        $store = $this->createMock(BuildStore::class);
        $store->method('getOwnedBuild')->willReturn($this->createBuild());
        $store
            ->expects($this->once())
            ->method('renewLease')
            ->with(10, 'worker-1', 'token-1', 30)
            ->willReturn(true)
        ;

        $touched = 0;
        $lease = $this->createLease($store, static function () use (&$touched): void {
            ++$touched;
        });

        $this->assertTrue($lease->tick());
        $this->assertSame(1, $touched);
        $this->assertFalse($lease->isCancelRequested());
        $this->assertFalse($lease->isLeaseLost());
    }

    public function testTickFailsWhenLeaseIsLostOnHeartbeat(): void
    {
        $store = $this->createStub(BuildStore::class);
        $store->method('getOwnedBuild')->willReturn($this->createBuild());
        $store->method('renewLease')->willReturn(false);

        $touched = 0;
        $lease = $this->createLease($store, static function () use (&$touched): void {
            ++$touched;
        });

        $this->assertFalse($lease->tick());
        $this->assertSame(0, $touched);
        $this->assertTrue($lease->isLeaseLost());
        $this->assertFalse($lease->isCancelRequested());
    }

    public function testTickDetectsCancellation(): void
    {
        $store = $this->createMock(BuildStore::class);
        $store->method('getOwnedBuild')->willReturn(
            $this->createBuild(['cancel_requested_at' => '2026-01-01 00:00:00'])
        );
        $store->expects($this->never())->method('renewLease');

        $lease = $this->createLease($store);

        $this->assertFalse($lease->tick());
        $this->assertTrue($lease->isCancelRequested());
        $this->assertFalse($lease->isLeaseLost());
    }

    public function testTickDetectsDeletionAsCancellation(): void
    {
        $store = $this->createMock(BuildStore::class);
        $store->method('getOwnedBuild')->willReturn(
            $this->createBuild(['deleted_at' => '2026-01-01 00:00:00'])
        );
        $store->expects($this->never())->method('renewLease');

        $lease = $this->createLease($store);

        $this->assertFalse($lease->tick());
        $this->assertTrue($lease->isCancelRequested());
    }

    public function testTickDetectsLostOwnershipWhenBuildIsTakenOver(): void
    {
        $store = $this->createStub(BuildStore::class);
        $store->method('getOwnedBuild')->willReturn(null);

        $lease = $this->createLease($store);

        $this->assertFalse($lease->tick());
        $this->assertTrue($lease->isLeaseLost());
        $this->assertFalse($lease->isCancelRequested());
    }

    public function testTickDetectsLostOwnershipWhenStatusChanged(): void
    {
        $store = $this->createStub(BuildStore::class);
        $store->method('getOwnedBuild')->willReturn(
            $this->createBuild(['status' => Build::STATUS_SUCCESS])
        );

        $lease = $this->createLease($store);

        $this->assertFalse($lease->tick());
        $this->assertTrue($lease->isLeaseLost());
    }

    public function testSetProcessGroupIdPersistsWithLeaseToken(): void
    {
        $store = $this->createMock(BuildStore::class);
        $store
            ->expects($this->once())
            ->method('updateProcessGroupId')
            ->with(10, 'worker-1', 'token-1', 1234)
            ->willReturn(true)
        ;

        $lease = $this->createLease($store);
        $lease->setProcessGroupId(1234);

        $this->assertFalse($lease->isLeaseLost());
    }

    public function testSetProcessGroupIdMarksLeaseAsLost(): void
    {
        $store = $this->createMock(BuildStore::class);
        $store
            ->expects($this->once())
            ->method('updateProcessGroupId')
            ->with(10, 'worker-1', 'token-1', 1234)
            ->willReturn(false)
        ;

        $lease = $this->createLease($store);
        $lease->setProcessGroupId(1234);

        $this->assertTrue($lease->isLeaseLost());
        $this->assertFalse($lease->tick());
    }

    public function testSaveOwnedDelegatesToStore(): void
    {
        $build = $this->createBuild();

        $store = $this->createMock(BuildStore::class);
        $store
            ->expects($this->once())
            ->method('saveOwned')
            ->with($build, 'worker-1', 'token-1')
            ->willReturn(true)
        ;

        $lease = $this->createLease($store);

        $this->assertTrue($lease->saveOwned($build));
        $this->assertFalse($lease->isLeaseLost());
    }

    public function testSaveOwnedMarksLeaseAsLostOnFencingFailure(): void
    {
        $build = $this->createBuild();

        $store = $this->createMock(BuildStore::class);
        $store
            ->expects($this->once())
            ->method('saveOwned')
            ->with($build, 'worker-1', 'token-1')
            ->willReturn(false)
        ;

        $lease = $this->createLease($store);

        $this->assertFalse($lease->saveOwned($build));
        $this->assertTrue($lease->isLeaseLost());
    }

    public function testReleasePassesLeaseToken(): void
    {
        $store = $this->createMock(BuildStore::class);
        $store
            ->expects($this->once())
            ->method('releaseLease')
            ->with(10, 'worker-1', 'token-1')
        ;

        $lease = $this->createLease($store);
        $lease->release();
    }
}
