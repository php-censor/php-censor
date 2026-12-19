<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Helper\BuildInterpolator;
use PHPCensor\Model\Build;
use PHPCensor\Model\Secret;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * @internal
 */
class BuildInterpolatorTest extends TestCase
{
    use ProphecyTrait;

    private BuildInterpolator $testedInterpolator;

    private StoreRegistry $storeRegistry;

    private DatabaseManager $databaseManager;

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
        $this->databaseManager = $databaseManager;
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

    private function interpolatorWithSecrets(array $values): BuildInterpolator
    {
        $secrets = [];

        foreach ($values as $name => $value) {
            $secret = new Secret($this->storeRegistry);
            $secret->setName($name);
            $secret->setValue($value);
            $secrets[$name] = $secret;
        }

        $secretStore = $this
            ->getStubBuilder(SecretStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;
        $secretStore->method('getByNames')->willReturn($secrets);

        $environmentStore = $this
            ->getStubBuilder(EnvironmentStore::class)
            ->setConstructorArgs([$this->databaseManager, $this->storeRegistry])
            ->getStub()
        ;

        return new BuildInterpolator($environmentStore, $secretStore);
    }

    public function testInterpolateRecordsTheSubstitutedSecretValues(): void
    {
        $interpolator = $this->interpolatorWithSecrets(['token' => 's3cr3t', 'empty' => '']);

        $output = $interpolator->interpolate('%SECRET:token% %SECRET:token% %SECRET:empty% %SECRET:missing%', true);

        $this->assertSame('s3cr3t s3cr3t  %SECRET:missing%', $output);
        $this->assertSame(['s3cr3t'], $interpolator->getSecretValues());
    }

    public function testInterpolateRecordsNoSecretValuesWithoutSecrets(): void
    {
        $interpolator = $this->interpolatorWithSecrets(['token' => 's3cr3t']);

        $output = $interpolator->interpolate('%SECRET:token%');

        $this->assertSame('%SECRET:token%', $output);
        $this->assertSame([], $interpolator->getSecretValues());
    }
}
