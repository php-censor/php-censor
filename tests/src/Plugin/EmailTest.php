<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\BuildInterpolator;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Plugin;
use PHPCensor\Plugin\EmailNotify as EmailPlugin;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for the PHPUnit plugin.
 *
 * @author meadsteve
 *
 * @internal
 */
#[CoversNothing]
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

    #[Override]
    protected function setUp(): void
    {
        $this->message = [];
        $this->mailDelivered = true;
        $self = $this;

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

        $this->project = $this
            ->getStubBuilder(Project::class)
            ->onlyMethods(['getTitle'])
            ->disableOriginalConstructor()
            ->getStub()
        ;

        $this->project
            ->method('getTitle')
            ->willReturn('Test-Project')
        ;

        $this->build = $this
            ->getStubBuilder(Build::class)
            ->onlyMethods(['getLog', 'getStatus', 'getProject', 'getCommitterEmail'])
            ->disableOriginalConstructor()
            ->getStub()
        ;

        $this->build
            ->method('getLog')
            ->willReturn('Build Log')
        ;

        $this->build
            ->method('getStatus')
            ->willReturnCallback(static fn () => $self->buildStatus)
        ;

        $this->build
            ->method('getProject')
            ->willReturn($this->project)
        ;

        $this->build
            ->method('getCommitterEmail')
            ->willReturn('committer-email@example.com')
        ;

        $this->builder = $this
            ->getStubBuilder(Builder::class)
            ->onlyMethods(['log', 'logDebug', 'interpolate'])
            ->disableOriginalConstructor()
            ->getStub()
        ;

        $this->builder->buildPath = '/';

        $secretStore = $this
            ->getStubBuilder(SecretStore::class)
            ->setConstructorArgs([$databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $environmentStore = $this
            ->getStubBuilder(EnvironmentStore::class)
            ->setConstructorArgs([$databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        $interpolator = new BuildInterpolator($environmentStore, $secretStore);

        $this->builder
            ->method('interpolate')
            ->willReturnCallback(static fn () => $interpolator->interpolate('test'))
        ;

        $configuration
            ->method('get')
            ->willReturnCallback(static function (string $key, mixed $default = null) {
                if ('php-censor' === $key) {
                    return ['email_settings' => ['from_address' => 'test-from-address@example.com']];
                }

                return $default;
            })
        ;
    }

    protected function loadEmailPluginWithOptions(array $arrOptions = [], ?int $buildStatus = null, ?bool $mailDelivered = true): void
    {
        $this->mailDelivered = $mailDelivered;

        if (null === $buildStatus) {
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
            ->getStub()
        ;

        $this->testedEmailPlugin
            ->method('sendEmail')
            ->willReturnCallback(static function ($to, $cc, $subject, $body) use ($self) {
                $self->message['to'][] = $to;
                $self->message['cc'] = $cc;
                $self->message['subject'] = $subject;
                $self->message['body'] = $body;

                return $self->mailDelivered;
            })
        ;
    }

    public function testReturnsFalseWithoutArgs(): void
    {
        $this->loadEmailPluginWithOptions();

        $returnValue = $this->testedEmailPlugin->execute();

        // As no addresses will have been mailed as non are configured.
        $expectedReturn = false;

        $this->assertSame($expectedReturn, $returnValue);
    }

    public function testBuildsBasicEmails(): void
    {
        $this->loadEmailPluginWithOptions([
            'addresses' => ['test-receiver@example.com'],
        ], Build::STATUS_SUCCESS);

        $this->testedEmailPlugin->execute();

        $this->assertContains('test-receiver@example.com', $this->message['to']);
    }

    public function testBuildsDefaultEmails(): void
    {
        $this->loadEmailPluginWithOptions([
            'default_mailto_address' => 'default-mailto-address@example.com',
        ], Build::STATUS_SUCCESS);

        $this->testedEmailPlugin->execute();

        $this->assertContains('default-mailto-address@example.com', $this->message['to']);
    }

    public function testExecuteUniqueRecipientsFromWithCommitter(): void
    {
        $this->loadEmailPluginWithOptions([
            'addresses' => ['test-receiver@example.com', 'test-receiver2@example.com'],
        ]);

        $returnValue = $this->testedEmailPlugin->execute();
        $this->assertTrue($returnValue);

        $this->assertCount(2, $this->message['to']);

        $this->assertContains('test-receiver@example.com', $this->message['to']);
        $this->assertContains('test-receiver2@example.com', $this->message['to']);
    }

    public function testExecuteUniqueRecipientsWithCommitter(): void
    {
        $this->loadEmailPluginWithOptions([
            'committer' => true,
            'addresses' => ['test-receiver@example.com', 'committer@test.com'],
        ]);

        $returnValue = $this->testedEmailPlugin->execute();
        $this->assertTrue($returnValue);

        $this->assertContains('test-receiver@example.com', $this->message['to']);
        $this->assertContains('committer@test.com', $this->message['to']);
    }

    public function testCcDefaultEmails(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'default_mailto_address' => 'default-mailto-address@example.com',
                'cc' => [
                    'cc-email-1@example.com',
                    'cc-email-2@example.com',
                    'cc-email-3@example.com',
                ],
            ],
            Build::STATUS_SUCCESS
        );

        $this->testedEmailPlugin->execute();

        $this->assertSame(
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

        $this->assertContains('committer-email@example.com', $this->message['to']);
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

        $this->assertStringContainsString('Test-Project', $this->message['subject']);
        $this->assertStringContainsString('Test-Project', $this->message['body']);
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

        $this->assertStringContainsString('Test-Project', $this->message['subject']);
        $this->assertStringContainsString('Test-Project', $this->message['body']);
    }

    public function testMailSuccessfulBuildHaveStatus(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses' => ['test-receiver@example.com'],
            ],
            Build::STATUS_SUCCESS
        );

        $this->assertSame('local', $this->testedEmailPlugin->getPriorityPath());

        $this->testedEmailPlugin->execute();

        $this->assertStringContainsString('Passing', $this->message['subject']);
        $this->assertStringContainsString('success', $this->message['body']);
    }

    public function testMailFailingBuildHaveStatus(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses' => ['test-receiver@example.com'],
                'priority_path' => 'global',
            ],
            Build::STATUS_FAILED
        );

        $this->assertSame('global', $this->testedEmailPlugin->getPriorityPath());

        $this->testedEmailPlugin->execute();

        $this->assertStringContainsString('Failing', $this->message['subject']);
        $this->assertStringContainsString('failed', $this->message['body']);
    }

    public function testMailDeliverySuccess(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses' => ['test-receiver@example.com'],
                'priority_path' => 'system',
            ],
            Build::STATUS_FAILED,
            true
        );

        $this->assertSame('system', $this->testedEmailPlugin->getPriorityPath());

        $returnValue = $this->testedEmailPlugin->execute();

        $this->assertTrue($returnValue);
    }

    public function testMailDeliveryFail(): void
    {
        $this->loadEmailPluginWithOptions(
            [
                'addresses' => ['test-receiver@example.com'],
                'priority_path' => 'Global',
            ],
            Build::STATUS_FAILED,
            false
        );

        $this->assertSame('local', $this->testedEmailPlugin->getPriorityPath());

        $returnValue = $this->testedEmailPlugin->execute();

        $this->assertFalse($returnValue);

        $this->assertSame('', Plugin::pluginName());
    }
}
