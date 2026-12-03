<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Worker;

use Exception;
use Pheanstalk\Job;
use Pheanstalk\Pheanstalk;
use PHPCensor\Worker\BuildWorker;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class BuildWorkerTest extends TestCase
{
    private function canForceRewindLoop(Pheanstalk $pheanstalk): bool
    {
        $reflection = new ReflectionClass(BuildWorker::class);
        $worker     = $reflection->newInstanceWithoutConstructor();

        (function (Pheanstalk $pheanstalk): void {
            $this->pheanstalk = $pheanstalk;
        })->call($worker, $pheanstalk);

        return $reflection->getMethod('canForceRewindLoop')->invoke($worker);
    }

    public function testCanForceRewindLoopWhenNoJobIsReady(): void
    {
        // The loop must be rewound when the queue is empty, otherwise reserve() blocks and the periodical builds are
        // never created while the worker is idle.
        $pheanstalk = $this->createMock(Pheanstalk::class);
        $pheanstalk->method('peekReady')->willReturn(null);

        self::assertTrue($this->canForceRewindLoop($pheanstalk));
    }

    public function testCanForceRewindLoopWhenJobIsReady(): void
    {
        $pheanstalk = $this->createMock(Pheanstalk::class);
        $pheanstalk->method('peekReady')->willReturn(new Job(1, '{}'));

        self::assertFalse($this->canForceRewindLoop($pheanstalk));
    }

    public function testCanForceRewindLoopWhenQueueIsUnavailable(): void
    {
        $pheanstalk = $this->createMock(Pheanstalk::class);
        $pheanstalk->method('peekReady')->willThrowException(new Exception('Connection refused'));

        self::assertTrue($this->canForceRewindLoop($pheanstalk));
    }
}
