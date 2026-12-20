<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use DateTime;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\Build;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;

use function define;

/**
 * @internal
 */
class BuildTest extends TestCase
{
    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub()
        ;
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;
    }

    public function testConstruct(): void
    {
        $build = new Build($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $build);
        $this->assertInstanceOf(Build::class, $build);

        $this->assertSame([
            'id' => null,
            'parent_id' => null,
            'project_id' => null,
            'commit_id' => null,
            'status' => null,
            'log' => null,
            'branch' => null,
            'tag' => null,
            'create_date' => null,
            'start_date' => null,
            'finish_date' => null,
            'committer_email' => null,
            'commit_message' => null,
            'extra' => [],
            'environment_id' => null,
            'source' => Build::SOURCE_UNKNOWN,
            'user_id' => null,
            'errors_total' => null,
            'errors_total_previous' => null,
            'errors_new' => null,
            'test_coverage' => null,
            'test_coverage_previous' => null,
            'worker_id' => null,
            'lease_token' => null,
            'heartbeat_at' => null,
            'lease_expires_at' => null,
            'cancel_requested_at' => null,
            'deleted_at' => null,
            'process_group_id' => null,
            'queued_at' => null,
        ], $build->getDataArray());
    }

    public function testId(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $build->getId());

        $result = $build->setId(100);
        $this->assertFalse($result);

        $this->assertSame(['id' => 'id'], $build->getModified());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testParentId(): void
    {
        $build = new Build($this->storeRegistry);

        $this->assertNull($build->getParentId());

        $result = $build->setParentId(222);
        $this->assertTrue($result);
        $this->assertSame(222, $build->getParentId());

        $result = $build->setParentId(222);
        $this->assertFalse($result);
    }

    public function testProjectId(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setProjectId(200);
        $this->assertTrue($result);
        $this->assertSame(200, $build->getProjectId());

        $result = $build->setProjectId(200);
        $this->assertFalse($result);
    }

    public function testCommitId(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setCommitId('commit');
        $this->assertTrue($result);
        $this->assertSame('commit', $build->getCommitId());

        $result = $build->setCommitId('commit');
        $this->assertFalse($result);
    }

    public function testStatus(): void
    {
        $build = new Build($this->storeRegistry);

        $build->setStatusFailed();
        $this->assertSame(Build::STATUS_FAILED, $build->getStatus());

        self::expectException(InvalidArgumentException::class);
        $build->setStatus(10);
    }

    public function testLog(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setLog('log');
        $this->assertTrue($result);
        $this->assertSame('log', $build->getLog());

        $result = $build->setLog('log');
        $this->assertFalse($result);
    }

    public function testBranch(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setBranch('branch');
        $this->assertTrue($result);
        $this->assertSame('branch', $build->getBranch());

        $result = $build->setBranch('branch');
        $this->assertFalse($result);
    }

    public function testTag(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setTag('tag');
        $this->assertTrue($result);
        $this->assertSame('tag', $build->getTag());

        $result = $build->setTag('tag');
        $this->assertFalse($result);
    }

    public function testCreateDate(): void
    {
        $build = new Build($this->storeRegistry);
        $this->assertNull($build->getCreateDate());

        $build = new Build($this->storeRegistry);
        $createDate = new DateTime();

        $result = $build->setCreateDate($createDate);
        $this->assertTrue($result);
        $this->assertSame($createDate->getTimestamp(), $build->getCreateDate()->getTimestamp());

        $result = $build->setCreateDate($createDate);
        $this->assertFalse($result);

        $build = new Build($this->storeRegistry, ['create_date' => $createDate->format('Y-m-d H:i:s')]);
        $this->assertSame($createDate->getTimestamp(), $build->getCreateDate()->getTimestamp());

        $build = new Build($this->storeRegistry, ['create_date' => 'Invalid Data']);
        $this->assertNull($build->getCreateDate());
    }

    public function testStartDate(): void
    {
        $build = new Build($this->storeRegistry);
        $this->assertNull($build->getStartDate());

        $build = new Build($this->storeRegistry);
        $startDate = new DateTime();

        $result = $build->setStartDate($startDate);
        $this->assertTrue($result);
        $this->assertSame($startDate->getTimestamp(), $build->getStartDate()->getTimestamp());

        $result = $build->setStartDate($startDate);
        $this->assertFalse($result);

        $build = new Build($this->storeRegistry, ['start_date' => $startDate->format('Y-m-d H:i:s')]);
        $this->assertSame($startDate->getTimestamp(), $build->getStartDate()->getTimestamp());

        $build = new Build($this->storeRegistry, ['start_date' => 'Invalid Data']);
        $this->assertNull($build->getStartDate());
    }

    public function testFinishDate(): void
    {
        $build = new Build($this->storeRegistry);
        $this->assertNull($build->getFinishDate());

        $build = new Build($this->storeRegistry);
        $finishDate = new DateTime();

        $result = $build->setFinishDate($finishDate);
        $this->assertTrue($result);
        $this->assertSame($finishDate->getTimestamp(), $build->getFinishDate()->getTimestamp());

        $result = $build->setFinishDate($finishDate);
        $this->assertFalse($result);

        $build = new Build($this->storeRegistry, ['finish_date' => $finishDate->format('Y-m-d H:i:s')]);
        $this->assertSame($finishDate->getTimestamp(), $build->getFinishDate()->getTimestamp());

        $build = new Build($this->storeRegistry, ['finish_date' => 'Invalid Data']);
        $this->assertNull($build->getStartDate());
    }

    public function testCommitterEmail(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setCommitterEmail('email@email.com');
        $this->assertTrue($result);
        $this->assertSame('email@email.com', $build->getCommitterEmail());

        $result = $build->setCommitterEmail('email@email.com');
        $this->assertFalse($result);
    }

    public function testCommitMessage(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setCommitMessage('message');
        $this->assertTrue($result);
        $this->assertSame('message', $build->getCommitMessage());

        $result = $build->setCommitMessage('message');
        $this->assertFalse($result);
    }

    public function testExtra(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setExtra(['key-1' => 'value-1', 'key-2' => 'value-2']);
        $this->assertTrue($result);
        $this->assertSame(['key-1' => 'value-1', 'key-2' => 'value-2'], $build->getExtra());
        $this->assertSame('value-1', $build->getExtra('key-1'));
        $this->assertNull($build->getExtra('key-3'));

        $result = $build->setExtra(['key-1' => 'value-1', 'key-2' => 'value-2']);
        $this->assertFalse($result);
    }

    public function testAddExtraValue(): void
    {
        $build = new Build($this->storeRegistry, ['extra' => null]);

        $result = $build->addExtraValue('key-1', 'value-1');
        $this->assertTrue($result);
        $this->assertSame(['key-1' => 'value-1'], $build->getExtra());

        $result = $build->addExtraValue('key-2', 'value-2');
        $this->assertTrue($result);
        $this->assertSame(['key-1' => 'value-1', 'key-2' => 'value-2'], $build->getExtra());

        $result = $build->addExtraValue('key-1', 'value-1');
        $this->assertFalse($result);
    }

    public function testRemoveExtraValue(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->removeExtraValue('key-1');
        $this->assertFalse($result);

        $build = new Build($this->storeRegistry, [
            'extra' => [
                'key-1' => 'value-1',
                'key-2' => 'value-2',
            ],
        ]);

        $result = $build->removeExtraValue('key-1');
        $this->assertTrue($result);
        $this->assertSame(['key-2' => 'value-2'], $build->getExtra());

        $result = $build->removeExtraValue('key-1');
        $this->assertFalse($result);
    }

    public function testEnvironment(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setEnvironmentId(22);
        $this->assertTrue($result);
        $this->assertSame(22, $build->getEnvironmentId());

        $result = $build->setEnvironmentId(22);
        $this->assertFalse($result);
    }

    public function testSource(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setSource(Build::SOURCE_WEBHOOK_PULL_REQUEST_CREATED);
        $this->assertTrue($result);
        $this->assertSame(Build::SOURCE_WEBHOOK_PULL_REQUEST_CREATED, $build->getSource());

        $result = $build->setSource(Build::SOURCE_WEBHOOK_PULL_REQUEST_CREATED);
        $this->assertFalse($result);

        self::expectException(InvalidArgumentException::class);
        $build->setSource(20);
    }

    public function testUserId(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setUserId(300);
        $this->assertTrue($result);
        $this->assertSame(300, $build->getUserId());

        $result = $build->setUserId(300);
        $this->assertFalse($result);
    }

    public function testErrorsTotal(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setErrorsTotal(5);
        $this->assertTrue($result);
        $this->assertSame(5, $build->getErrorsTotal());

        $result = $build->setErrorsTotal(5);
        $this->assertFalse($result);
    }

    public function testErrorsTotalPrevious(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setErrorsTotalPrevious(5);
        $this->assertTrue($result);
        $this->assertSame(5, $build->getErrorsTotalPrevious());

        $result = $build->setErrorsTotalPrevious(5);
        $this->assertFalse($result);
    }

    public function testErrorsNew(): void
    {
        $build = new Build($this->storeRegistry);

        $result = $build->setErrorsNew(5);
        $this->assertTrue($result);
        $this->assertSame(5, $build->getErrorsNew());

        $result = $build->setErrorsNew(5);
        $this->assertFalse($result);
    }

    public function testIsDebug(): void
    {
        $build = new Build($this->storeRegistry);
        $this->assertFalse($build->isDebug());

        $build->addExtraValue('debug', true);
        $this->assertTrue($build->isDebug());

        $build->addExtraValue('debug', false);
        $this->assertFalse($build->isDebug());

        $build = new Build($this->storeRegistry);

        define('DEBUG_MODE', true);
        $this->assertTrue($build->isDebug());
    }
}
