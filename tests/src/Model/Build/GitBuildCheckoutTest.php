<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Build;

use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build\GitBuild;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function str_contains;
use function vsprintf;

/**
 * After the clone, the build must check out its exact commit, except for a fresh environment build,
 * whose commit may belong to one of the environment's merged branches. A rebuild must always check
 * out the commit of the build it copies.
 *
 * @internal
 */
class GitBuildCheckoutTest extends TestCase
{
    private const string COMMIT_ID = 'abc123def456';

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('provideCommitCheckoutCases')]
    public function testCommitCheckout(array $data, bool $expectCheckout): void
    {
        $build = new GitBuild(
            $this->createStub(ConfigurationInterface::class),
            $this->createStub(StoreRegistry::class),
            ['branch' => 'main', 'commit_id' => self::COMMIT_ID] + $data,
        );

        $commands = [];
        $builder = $this->createStub(Builder::class);
        $builder
            ->method('executeCommand')
            ->willReturnCallback(static function (string $command, string ...$args) use (&$commands): bool {
                $commands[] = vsprintf($command, $args);

                return true;
            })
        ;
        $builder->method('getLastOutput')->willReturn(self::COMMIT_ID);

        $postCloneSetup = new ReflectionMethod(GitBuild::class, 'postCloneSetup');
        $this->assertTrue($postCloneSetup->invoke($build, $builder, '/tmp/build'));

        $checkedOut = false;
        foreach ($commands as $command) {
            if (str_contains($command, "git checkout '" . self::COMMIT_ID . "'")) {
                $checkedOut = true;
            }
        }

        $this->assertSame($expectCheckout, $checkedOut);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideCommitCheckoutCases(): iterable
    {
        yield 'build without environment' => [[], true];

        yield 'rebuild without environment' => [['parent_id' => 10], true];

        yield 'environment build' => [['environment_id' => 2], false];

        yield 'environment rebuild' => [['environment_id' => 2, 'parent_id' => 10], true];
    }
}
