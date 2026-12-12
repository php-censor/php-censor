<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Project;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Project model class.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 *
 * @internal
 */
#[CoversNothing]
class ProjectTest extends TestCase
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

    public function testExecuteTestProjectAccessInformation(): void
    {
        $info = [
            'item1' => 'Item One',
            'item2' => 2,
        ];

        $project = new Project($this->storeRegistry);
        $project->setAccessInformation($info);

        $this->assertSame('Item One', $project->getAccessInformation('item1'));
        $this->assertSame(2, $project->getAccessInformation('item2'));
        $this->assertNull($project->getAccessInformation('item3'));
        $this->assertSame($info, $project->getAccessInformation());
    }

    public function testHasSshPrivateKey(): void
    {
        $project = new Project($this->storeRegistry);
        $this->assertFalse($project->hasSshPrivateKey());

        $project->setSshPublicKey('ssh-ed25519 AAAA');
        $project->setSshPrivateKey(" \n");
        $this->assertFalse($project->hasSshPrivateKey(), 'A public key alone is not used by builds.');

        $project->setSshPrivateKey("-----BEGIN OPENSSH PRIVATE KEY-----\n");
        $this->assertTrue($project->hasSshPrivateKey());
    }
}
