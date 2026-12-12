<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Base;

use DateTime;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Model;
use PHPCensor\Model\Base\BuildError;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class BuildErrorTest extends TestCase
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
        $buildError = new BuildError($this->storeRegistry);

        $this->assertInstanceOf(Model::class, $buildError);
        $this->assertInstanceOf(BuildError::class, $buildError);

        $this->assertSame([
            'id' => null,
            'build_id' => null,
            'plugin' => null,
            'file' => null,
            'line_start' => null,
            'line_end' => null,
            'severity' => null,
            'message' => null,
            'create_date' => null,
            'hash' => null,
            'is_new' => null,
        ], $buildError->getDataArray());
    }

    public function testId(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setId(100);
        $this->assertTrue($result);
        $this->assertSame(100, $buildError->getId());

        $result = $buildError->setId(100);
        $this->assertFalse($result);
    }

    public function testBuildId(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setBuildId(200);
        $this->assertTrue($result);
        $this->assertSame(200, $buildError->getBuildId());

        $result = $buildError->setBuildId(200);
        $this->assertFalse($result);
    }

    public function testPlugin(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setPlugin('plugin');
        $this->assertTrue($result);
        $this->assertSame('plugin', $buildError->getPlugin());

        $result = $buildError->setPlugin('plugin');
        $this->assertFalse($result);
    }

    public function testFile(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setFile('file.php');
        $this->assertTrue($result);
        $this->assertSame('file.php', $buildError->getFile());

        $result = $buildError->setFile('file.php');
        $this->assertFalse($result);
    }

    public function testLineStart(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setLineStart(5);
        $this->assertTrue($result);
        $this->assertSame(5, $buildError->getLineStart());

        $result = $buildError->setLineStart(5);
        $this->assertFalse($result);
    }

    public function testLineEnd(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setLineEnd(10);
        $this->assertTrue($result);
        $this->assertSame(10, $buildError->getLineEnd());

        $result = $buildError->setLineEnd(10);
        $this->assertFalse($result);
    }

    public function testSeverity(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setSeverity(BuildError::SEVERITY_CRITICAL);
        $this->assertTrue($result);
        $this->assertSame(BuildError::SEVERITY_CRITICAL, $buildError->getSeverity());

        $result = $buildError->setSeverity(BuildError::SEVERITY_CRITICAL);
        $this->assertFalse($result);
    }

    public function testMessage(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setMessage('message');
        $this->assertTrue($result);
        $this->assertSame('message', $buildError->getMessage());

        $result = $buildError->setMessage('message');
        $this->assertFalse($result);
    }

    public function testCreateDate(): void
    {
        $buildError = new BuildError($this->storeRegistry);
        $this->assertNull($buildError->getCreateDate());

        $buildError = new BuildError($this->storeRegistry);
        $createDate = new DateTime();

        $result = $buildError->setCreateDate($createDate);
        $this->assertTrue($result);
        $this->assertSame($createDate->getTimestamp(), $buildError->getCreateDate()->getTimestamp());

        $result = $buildError->setCreateDate($createDate);
        $this->assertFalse($result);

        $buildError = new BuildError($this->storeRegistry, ['create_date' => $createDate->format('Y-m-d H:i:s')]);
        $this->assertSame($createDate->getTimestamp(), $buildError->getCreateDate()->getTimestamp());

        $buildError = new BuildError($this->storeRegistry, ['create_date' => 'Invalid Data']);
        $this->assertNull($buildError->getCreateDate());
    }

    public function testHash(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setHash('hash');
        $this->assertTrue($result);
        $this->assertSame('hash', $buildError->getHash());

        $result = $buildError->setHash('hash');
        $this->assertFalse($result);
    }

    public function testIsNew(): void
    {
        $buildError = new BuildError($this->storeRegistry);

        $result = $buildError->setIsNew(true);
        $this->assertTrue($result);
        $this->assertTrue($buildError->getIsNew());

        $result = $buildError->setIsNew(true);
        $this->assertFalse($result);
    }
}
