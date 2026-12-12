<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\BuildInterpolator;
use PHPCensor\Model\Build;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * @internal
 */
#[CoversNothing]
class BuildInterpolatorTest extends TestCase
{
    use ProphecyTrait;

    private BuildInterpolator $testedInterpolator;

    private StoreRegistry $storeRegistry;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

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

        $this->testedInterpolator = new BuildInterpolator($environmentStore, $secretStore);
    }

    public function testInterpolateLeavesStringsUnchangedByDefault(): void
    {
        $string = 'Hello World';
        $expectedOutput = 'Hello World';

        $actualOutput = $this->testedInterpolator->interpolate($string);

        $this->assertSame($expectedOutput, $actualOutput);
    }

    public function testInterpolateLeavesStringsUnchangedWhenBuildIsSet(): void
    {
        /** @var Build $build */
        $build = $this->prophesize(Build::class)->reveal();

        $string = 'Hello World';
        $expectedOutput = 'Hello World';

        $this->testedInterpolator->setupInterpolationVars(
            $build,
            'php-censor.local',
            '1.0.0'
        );

        $actualOutput = $this->testedInterpolator->interpolate($string);

        $this->assertSame($expectedOutput, $actualOutput);
    }
}
