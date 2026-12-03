<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use PHPCensor\Builder;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\BuildInterpolator;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Plugin;
use PHPCensor\Plugin\EmailNotify as EmailPlugin;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use PHPCensor\Common\Application\ConfigurationInterface;

/**
 * Unit test for the PHPUnit plugin.
 *
 * @author meadsteve
 */
class EmailTest extends TestCase
{
    private EmailPlugin $testedEmailPlugin;
    private Builder $builder;
    private Build $build;
    private Project $project;
    private int $buildStatus;
    private array $message;
    private bool $mailDelivered;
    private StoreRegistry $storeRegistry;

    protected function setUp(): void
    {
        $this->message       = [];
        $this->mailDelivered = true;
        $self                = $this;

        $configuration   = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub();
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub();

        $this->project = $this
            ->getStubBuilder(Project::class)
            ->onlyMethods(['getTitle'])
            ->disableOriginalConstructor()
            ->getStub();

        $this->project
            ->method('getTitle')
            ->willReturn("Test-Project");

        $this->build = $this
            ->getStubBuilder(Build::class)
            ->onlyMethods(['getLog', 'getStatus', 'getProject', 'getCommitterEmail'])
            ->disableOriginalConstructor()
            ->getStub();

        $this->build
            ->method('getLog')
            ->willReturn("Build Log");

        $this->build
            ->method('getStatus')
            ->willReturnCallback(function () use ($self) {
                return $self->buildStatus;
            });

        $this->build
            ->method('getProject')
            ->willReturn($this->project);

        $this->build
            ->method('getCommitterEmail')
            ->willReturn('committer-email@example.com');

        $this->builder = $this
            ->getStubBuilder(Builder::class)
            ->onlyMethods(['log', 'logDebug', 'interpolate'])
            ->disableOriginalConstructor()
            ->getStub();

        $this->builder->buildPath = "/";

        $secretStore = $this
            ->getStubBuilder(SecretStore::class)
            ->setConstructorArgs([$databaseManager, $this->storeRegistry])
            ->getStub();

        $environmentStore = $this
            ->getStubBuilder(EnvironmentStore::class)
            ->setConstructorArgs([$databaseManager, $this->storeRegistry])
            ->getStub();

        $interpolator = new BuildInterpolator($environmentStore, $secretStore);

        $this->builder
            ->method('interpolate')
            ->willReturnCallback(function () use ($self, $interpolator) {
                return $interpolator->interpolate("test");
            });

        $configuration
            ->method('get')
            ->willReturnCallback(static function (string $key, mixed $default = null) {
                if ('php-censor' === $key) {
                    return ['email_settings' => ['from_address' => 'test-from-address@example.com']];
                }

                return $default;
            });
    }

    protected function loadEmailPluginWithOptions(array $arrOptions = [], ?int $buildStatus = null, ?bool $mailDelivered = true): void
    {
        $this->mailDelivered = $mailDelivered;

        if (\is_null($buildStatus)) {
            $this->buildStatus = Build::STATUS_SUCCESS;
        } else {
            $this->buildStatus = $buildStatus;
        }

        // Reset current message.
        $this->message = [];

        $self = $this;

        $this->testedEmailPlugin = $this
            ->getStubBuilder(EmailPlugin::class)
            ->onlyMethods(['sendEmail'])
            ->setConstructorArgs([$this->builder, $this->build, $arrOptions])
            ->getStub();

        $this->testedEmailPlugin
            ->method('sendEmail')
            ->willReturnCallback(function ($to, $cc, $subject, $body) use ($self) {
                $self->message['to'][]    = $to;
                $self->message['cc']      = $cc;
                $self->message['subject'] = $subject;
                $self->message['body']    = $body;

                return $self->mailDelivered;
            });
    }

    public function testReturnsFalseWithoutArgs(): void
    {
        $this->loadEmailPluginWithOptions();

        $returnValue = $this->testedEmailPlugin->execute();

        // As no addresses will have been mailed as non are configured.
        $expectedReturn = false;

        self::assertEquals($expectedReturn, $returnValue);
    }

    public function testBuildsBasicEmails(): void
    {
        $this->loadEmailPluginWithOptions([
            'addresses' => ['test-receiver@example.com'],
        ], Build::STATUS_SUCCESS);

        $this->testedEmailPlugin->execute();

        self::assertContains('test-receiver@example.com', $this->message['to']);
    }

    public function testBuildsDefaultEmails(): void
    {
        $this->loadEmailPluginWithOptions([
            'default_mailto_address' => 'default-mailto-address@example.com',
        ], Build::STATUS_SUCCESS);

        $this->testedEmailPlugin->execute();

        self::assertContains('default-mailto-address@example.com', $this->message['to']);
    }

    public function testExecute_UniqueRecipientsFromWithCommitter(): void
    {
        $this->loadEmailPluginWithOptions([
            'addresses' => ['test-receiver@example.com', 'test-receiver2@example.com'],
        ]);

        $returnValue = $this->testedEmailPlugin->execute();
        self::assertTrue($returnValue);

        self::assertCount(2, $this->message['to']);

        self::assertContains('test-receiver@example.com', $this->message['to']);
        self::assertContains('test-receiver2@example.com', $this->message['to']);
    }

    public function testExecute_UniqueRecipientsWithCommitter(): void
    {
        $this->loadEmailPluginWithOptions([
            'committer' => true,
            'addresses' => ['test-receiver@example.com', 'committer@test.com'],
        ]);

        $returnValue = $this->testedEmailPlugin->execute();
        self::assertTrue($returnValue);

        self::assertContains('test-receiver@example.com', $this->message['to']);
        self::assertContains('committer@test.com', $this->message['to']);
    }

    public function testCcDefaultEmails(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'default_mailto_address' => 'default-mailto-address@example.com',
                'cc'                     => [
                    'cc-email-1@example.com',
                    'cc-email-2@example.com',
                    'cc-email-3@example.com',
                ],
            ],
            Build::STATUS_SUCCESS
        );

        $this->testedEmailPlugin->execute();

        self::assertEquals(
            [
                'cc-email-1@example.com',
                'cc-email-2@example.com',
                'cc-email-3@example.com',
            ],
            $this->message['cc']
        );
    }

    public function testBuildsCommitterEmails(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'committer' => true,
            ],
            Build::STATUS_SUCCESS
        );

        $this->testedEmailPlugin->execute();

        self::assertContains('committer-email@example.com', $this->message['to']);
    }

    public function testMailSuccessfulBuildHaveProjectName(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses' => ['test-receiver@example.com'],
            ],
            Build::STATUS_SUCCESS
        );

        $this->testedEmailPlugin->execute();

        self::assertStringContainsString('Test-Project', $this->message['subject']);
        self::assertStringContainsString('Test-Project', $this->message['body']);
    }

    public function testMailFailingBuildHaveProjectName(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses' => ['test-receiver@example.com'],
            ],
            Build::STATUS_FAILED
        );

        $this->testedEmailPlugin->execute();

        self::assertStringContainsString('Test-Project', $this->message['subject']);
        self::assertStringContainsString('Test-Project', $this->message['body']);
    }

    public function testMailSuccessfulBuildHaveStatus(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses' => ['test-receiver@example.com'],
            ],
            Build::STATUS_SUCCESS
        );

        self::assertEquals('local', $this->testedEmailPlugin->getPriorityPath());

        $this->testedEmailPlugin->execute();

        self::assertStringContainsString('Passing', $this->message['subject']);
        self::assertStringContainsString('success', $this->message['body']);
    }

    public function testMailFailingBuildHaveStatus(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses'     => ['test-receiver@example.com'],
                'priority_path' => 'global',
            ],
            Build::STATUS_FAILED
        );

        self::assertEquals('global', $this->testedEmailPlugin->getPriorityPath());

        $this->testedEmailPlugin->execute();

        self::assertStringContainsString('Failing', $this->message['subject']);
        self::assertStringContainsString('failed', $this->message['body']);
    }

    public function testMailDeliverySuccess(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses'     => ['test-receiver@example.com'],
                'priority_path' => 'system',
            ],
            Build::STATUS_FAILED,
            true
        );

        self::assertEquals('system', $this->testedEmailPlugin->getPriorityPath());

        $returnValue = $this->testedEmailPlugin->execute();

        self::assertEquals(true, $returnValue);
    }

    public function testMailDeliveryFail(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses'     => ['test-receiver@example.com'],
                'priority_path' => 'Global',
            ],
            Build::STATUS_FAILED,
            false
        );

        self::assertEquals('local', $this->testedEmailPlugin->getPriorityPath());

        $returnValue = $this->testedEmailPlugin->execute();

        self::assertEquals(false, $returnValue);

        self::assertEquals('', Plugin::pluginName());
    }
}
