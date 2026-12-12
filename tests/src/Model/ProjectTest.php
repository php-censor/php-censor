<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model;

use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Project;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use PHPCensor\Common\Application\ConfigurationInterface;

/**
 * Unit tests for the Project model class.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 */
class ProjectTest extends TestCase
{
    private StoreRegistry $storeRegistry;

    #[\Override]
    protected function setUp(): void
    {
        $configuration   = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub();
        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub();
    }

    public function testExecute_TestProjectAccessInformation(): void
    {
        $info = [
            'item1' => 'Item One',
            'item2' => 2,
        ];

        $project = new Project($this->storeRegistry);
        $project->setAccessInformation($info);

        self::assertEquals('Item One', $project->getAccessInformation('item1'));
        self::assertEquals(2, $project->getAccessInformation('item2'));
        self::assertNull($project->getAccessInformation('item3'));
        self::assertEquals($info, $project->getAccessInformation());
    }

    public function testHasSshPrivateKey(): void
    {
        $project = new Project($this->storeRegistry);
        self::assertFalse($project->hasSshPrivateKey());

        $project->setSshPublicKey('ssh-ed25519 AAAA');
        $project->setSshPrivateKey(" \n");
        self::assertFalse($project->hasSshPrivateKey(), 'A public key alone is not used by builds.');

        $project->setSshPrivateKey("-----BEGIN OPENSSH PRIVATE KEY-----\n");
        self::assertTrue($project->hasSshPrivateKey());
    }
}
