<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Model\Build;

use PHPCensor\Builder;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Model\Build;
use PHPCensor\Model\Build\GitBuild;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function array_filter;
use function array_values;
use function str_contains;
use function vsprintf;

/**
 * After the clone, the build must check out its exact commit, except for a fresh environment build,
 * whose commit may belong to one of the environment's merged branches. A rebuild must always check
 * out the commit of the build it copies, and the build must stay on its branch.
 *
 * @internal
 */
class GitBuildCheckoutTest extends TestCase
{
    private const string COMMIT_ID = 'abc123def456';

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $expectedCheckouts
     */
    #[DataProvider('provideCommitCheckoutCases')]
    public function testCommitCheckout(array $data, array $expectedCheckouts): void
    {
        $build = new GitBuild(
            $this->createStub(ConfigurationInterface::class),
            $this->createStub(StoreRegistry::class),
            ['branch' => 'develop', 'commit_id' => self::COMMIT_ID] + $data,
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

        $checkouts = array_values(array_filter(
            $commands,
            static fn (string $command): bool => str_contains($command, 'git checkout'),
        ));

        $this->assertSame($expectedCheckouts, $checkouts);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function provideCommitCheckoutCases(): iterable
    {
        // The branch stays checked out on the commit: deploy tools such as Magallanes read and restore it.
        $onBranch = ["cd '/tmp/build' && git checkout --quiet -B 'develop' '" . self::COMMIT_ID . "'"];

        yield 'build without environment' => [[], $onBranch];

        yield 'rebuild without environment' => [['parent_id' => 10], $onBranch];

        yield 'environment build' => [['environment_id' => 2], []];

        yield 'environment rebuild' => [['environment_id' => 2, 'parent_id' => 10], $onBranch];

        // A pull request build is on its own local branch, which must not be replaced by the base branch.
        yield 'pull request build' => [
            ['source' => Build::SOURCE_WEBHOOK_PULL_REQUEST_CREATED],
            ["cd '/tmp/build' && git checkout --quiet '" . self::COMMIT_ID . "'"],
        ];
    }
}
