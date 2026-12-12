<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use DateTime;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\ProjectGroup;
use PHPCensor\Model\Base\WebhookRequest;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class WebhookRequestTest extends TestCase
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
        $webhookRequest = new WebhookRequest($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $webhookRequest);
        $this->assertInstanceOf(WebhookRequest::class, $webhookRequest);

        $this->assertSame([
            'id' => null,
            'project_id' => null,
            'webhook_type' => null,
            'payload' => null,
            'create_date' => null,
        ], $webhookRequest->getDataArray());
    }

    public function testId(): void
    {
        $webhookRequest = new WebhookRequest($this->storeRegistry);

        $result = $webhookRequest->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $webhookRequest->getId());

        $result = $webhookRequest->setId(100);
        $this->assertFalse($result);
    }

    public function testProjectId(): void
    {
        $webhookRequest = new WebhookRequest($this->storeRegistry);

        $result = $webhookRequest->setProjectId(200);
        $this->assertTrue($result);
        $this->assertSame(200, $webhookRequest->getProjectId());

        $result = $webhookRequest->setProjectId(200);
        $this->assertFalse($result);
    }

    public function testWebhookType(): void
    {
        $webhookRequest = new WebhookRequest($this->storeRegistry);

        $result = $webhookRequest->setWebhookType('git');
        $this->assertTrue($result);
        $this->assertSame('git', $webhookRequest->getWebhookType());

        $result = $webhookRequest->setWebhookType('git');
        $this->assertFalse($result);
    }

    public function testPayload(): void
    {
        $webhookRequest = new WebhookRequest($this->storeRegistry);

        $result = $webhookRequest->setPayload('payload');
        $this->assertTrue($result);
        $this->assertSame('payload', $webhookRequest->getPayload());

        $result = $webhookRequest->setPayload('payload');
        $this->assertFalse($result);
    }

    public function testCreateDate(): void
    {
        $projectGroup = new ProjectGroup($this->storeRegistry);
        $this->assertNull($projectGroup->getCreateDate());

        $projectGroup = new ProjectGroup($this->storeRegistry);
        $createDate = new DateTime();

        $result = $projectGroup->setCreateDate($createDate);
        $this->assertTrue($result);
        $this->assertSame($createDate->getTimestamp(), $projectGroup->getCreateDate()->getTimestamp());

        $result = $projectGroup->setCreateDate($createDate);
        $this->assertFalse($result);

        $projectGroup = new ProjectGroup($this->storeRegistry, ['create_date' => $createDate->format('Y-m-d H:i:s')]);
        $this->assertSame($createDate->getTimestamp(), $projectGroup->getCreateDate()->getTimestamp());

        $projectGroup = new ProjectGroup($this->storeRegistry, ['create_date' => 'Invalid Data']);
        $this->assertNull($projectGroup->getCreateDate());
    }
}
