<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use Monolog\Logger;
use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Logging\BuildLogger;
use PHPCensor\Model\Build;
use PHPCensor\Plugin\PhpUnit;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\MockObject\MockBuilder;
use PHPUnit\Framework\TestCase;

use function array_shift;
use function array_slice;

/**
 * Unit test for the PHPUnit plugin.
 *
 * @author Pablo Tejada <pablo@ptejada.com>
 *
 * @internal
 */
#[CoversNothing]
class PhpUnitTest extends TestCase
{
    public function testSingleConfigFile(): void
    {
        $options = [
            'config' => ROOT_DIR . 'phpunit.xml.dist',
        ];

        $plugin = $this
            ->getPluginBuilder($options)
            ->onlyMethods(['runConfig'])
            ->getMock()
        ;

        $plugin->expects($this->once())->method('runConfig')->with(null, ROOT_DIR . 'phpunit.xml.dist');

        $plugin->execute();
    }

    public function testMultiConfigFile(): void
    {
        $options = [
            'config' => [
                ROOT_DIR . 'phpunit1.xml',
                ROOT_DIR . 'phpunit2.xml',
            ],
        ];

        $plugin = $this->getPluginBuilder($options)->onlyMethods(['runConfig'])->getMock();
        $expectedCalls = [
            [null, ROOT_DIR . 'phpunit1.xml'],
            [null, ROOT_DIR . 'phpunit2.xml'],
        ];
        $plugin->expects($this->exactly(2))->method('runConfig')->willReturnCallback(
            static function (...$arguments) use (&$expectedCalls): bool {
                self::assertSame(array_shift($expectedCalls), array_slice($arguments, 0, 2));

                return true;
            }
        );

        $plugin->execute();
    }

    protected function getPluginBuilder(array $options = []): MockBuilder
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub()
        ;

        $storeRegistry = new StoreRegistry($databaseManager);

        $build = $this
            ->getStubBuilder(Build::class)
            ->setConstructorArgs([$storeRegistry])
            ->getStub()
        ;

        $build
            ->method('getId')
            ->willReturn(1)
        ;

        $build
            ->method('getProjectId')
            ->willReturn(1)
        ;

        $logger = $this->getStubBuilder(Logger::class)
            ->setConstructorArgs(['Test'])
            ->onlyMethods(['addRecord'])
            ->getStub()
        ;
        $buildLogger = $this->getStubBuilder(BuildLogger::class)
            ->setConstructorArgs([$logger, $build])
            ->getStub()
        ;

        $builder = $this->getStubBuilder(Builder::class)
            ->setConstructorArgs([$configuration, $databaseManager, $storeRegistry, $build, $buildLogger])
            ->onlyMethods(['executeCommand'])
            ->getStub()
        ;

        return $this->getMockBuilder(PhpUnit::class)->setConstructorArgs(
            [$builder, $build, $options]
        );
    }

    public function testSingleDir(): void
    {
        $options = [
            'directories' => '/test/directory/one',
        ];

        $plugin = $this->getPluginBuilder($options)->onlyMethods(['runConfig'])->getMock();
        $plugin->expects($this->once())->method('runConfig')->with('/test/directory/one', null);

        $plugin->execute();
    }

    public function testMultiDir(): void
    {
        $options = [
            'directories' => [
                '/test/directory/one',
                '/test/directory/two',
            ],
        ];

        $plugin = $this->getPluginBuilder($options)->onlyMethods(['runConfig'])->getMock();
        $expectedCalls = [
            ['/test/directory/one'],
            ['/test/directory/two'],
        ];
        $plugin->expects($this->exactly(2))->method('runConfig')->willReturnCallback(
            static function (...$arguments) use (&$expectedCalls): bool {
                self::assertSame(array_shift($expectedCalls), array_slice($arguments, 0, 1));

                return true;
            }
        );

        $plugin->execute();
    }

    public function testProcessResultsFromConfig(): void
    {
        $options = [
            'config' => ROOT_DIR . 'phpunit.xml.dist',
        ];

        $plugin = $this->getPluginBuilder($options)->onlyMethods(['processResults'])->getMock();
        $plugin->expects($this->once())->method('processResults')->with($this->isString());

        $plugin->execute();
    }

    public function testProcessResultsFromDir(): void
    {
        $options = [
            'directories' => ROOT_DIR . 'Tests',
        ];

        $plugin = $this->getPluginBuilder($options)->onlyMethods(['processResults'])->getMock();
        $plugin->expects($this->once())->method('processResults')->with($this->isString());

        $plugin->execute();
    }

    public function testRequiredCoverageWithPassingPercentage(): void
    {
        $options = [
            'config' => ROOT_DIR . 'phpunit.xml.dist',
            'coverage' => true,
            'required_lines_coverage' => 60,
        ];

        $plugin = $this->getPluginBuilder($options)->onlyMethods(['extractCoverage', 'executePhpUnitCommand', 'processResults'])->getMock();
        $plugin->expects($this->once())->method('executePhpUnitCommand')->willReturn(true);
        $plugin->expects($this->once())->method('extractCoverage')->willReturn([
            'classes' => '100.00',
            'methods' => '100.00',
            'lines' => '100.00',
        ]);
        $this->assertTrue($plugin->execute());
    }

    public function testRequiredCoverageWithPassingPercentage2(): void
    {
        $options = [
            'config' => ROOT_DIR . 'phpunit.xml.dist',
            'coverage' => true,
            'required_lines_coverage' => 60,
        ];

        $plugin = $this->getPluginBuilder($options)->onlyMethods(['extractCoverage', 'executePhpUnitCommand', 'processResults'])->getMock();
        $plugin->expects($this->once())->method('executePhpUnitCommand')->willReturn(false);
        $plugin->expects($this->once())->method('extractCoverage')->willReturn([
            'classes' => '100.00',
            'methods' => '100.00',
            'lines' => '100.00',
        ]);
        $this->assertFalse($plugin->execute());
    }

    public function testRequiredCoverageWithFailingPercentage(): void
    {
        $options = [
            'config' => ROOT_DIR . 'phpunit.xml.dist',
            'coverage' => true,
            'required_lines_coverage' => 60,
        ];

        $plugin = $this->getPluginBuilder($options)
            ->onlyMethods(['extractCoverage', 'processResults'])
            ->getMock()
        ;
        $plugin->expects($this->once())->method('extractCoverage')->willReturn([
            'classes' => '30.00',
            'methods' => '30.00',
            'lines' => '30.00',
        ]);
        $this->assertFalse($plugin->execute());
    }
}
