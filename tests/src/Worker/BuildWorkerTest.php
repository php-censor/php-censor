<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Worker;

use Exception;
use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Values\Job;
use Pheanstalk\Values\JobId;
use PHPCensor\Worker\BuildWorker;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

/**
 * PHPUnit cannot double an intersection of interfaces that share a parent method (disconnect()).
 * A single interface extending all of them can be doubled and still satisfies the intersection type.
 */
interface PheanstalkMockInterface extends PheanstalkManagerInterface, PheanstalkSubscriberInterface, PheanstalkPublisherInterface
{
}

/**
 * @internal
 */
#[CoversNothing]
class BuildWorkerTest extends TestCase
{
    private function canForceRewindLoop(
        PheanstalkManagerInterface&PheanstalkSubscriberInterface&PheanstalkPublisherInterface $pheanstalk,
    ): bool {
        $reflection = new ReflectionClass(BuildWorker::class);
        $worker = $reflection->newInstanceWithoutConstructor();

        (function (
            PheanstalkManagerInterface&PheanstalkSubscriberInterface&PheanstalkPublisherInterface $pheanstalk,
        ): void {
            $this->pheanstalk = $pheanstalk;
            $this->queueTube = 'test';
            $this->logger = new NullLogger();
        })->call($worker, $pheanstalk);

        return $reflection->getMethod('canForceRewindLoop')->invoke($worker);
    }

    public function testCanForceRewindLoopWhenNoJobIsReady(): void
    {
        // The loop must be rewound when the queue is empty, otherwise reserve() blocks and the periodical builds are
        // never created while the worker is idle.
        $pheanstalk = $this->createStub(PheanstalkMockInterface::class);
        $pheanstalk->method('peekReady')->willReturn(null);

        $this->assertTrue($this->canForceRewindLoop($pheanstalk));
    }

    public function testCanForceRewindLoopWhenJobIsReady(): void
    {
        $pheanstalk = $this->createStub(PheanstalkMockInterface::class);
        $pheanstalk->method('peekReady')->willReturn(new Job(new JobId(1), '{}'));

        $this->assertFalse($this->canForceRewindLoop($pheanstalk));
    }

    public function testCanForceRewindLoopWhenQueueIsUnavailable(): void
    {
        $pheanstalk = $this->createStub(PheanstalkMockInterface::class);
        $pheanstalk->method('peekReady')->willThrowException(new Exception('Connection refused'));

        $this->assertTrue($this->canForceRewindLoop($pheanstalk));
    }
}
