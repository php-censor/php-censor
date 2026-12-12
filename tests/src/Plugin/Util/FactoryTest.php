<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Util;

use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin\PhpUnit;
use PHPCensor\Plugin\Util\Factory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class FactoryTest extends TestCase
{
    public function testConstructor(): void
    {
        $builder = $this->createStub(Builder::class);

        $build = $this->createStub(Build::class);

        $factory = new Factory($builder, $build);

        $this->assertInstanceOf(Factory::class, $factory);
    }

    public function testGetBuild(): void
    {
        $builder = $this->createStub(Builder::class);

        $build = $this->createStub(Build::class);

        $factory = new Factory($builder, $build);

        $this->assertInstanceOf(Build::class, $factory->getBuild());
    }

    public function testBuildPlugin(): void
    {
        $builder = $this->createStub(Builder::class);

        $build = $this->createStub(Build::class);

        $factory = new Factory($builder, $build);

        $this->assertInstanceOf(PhpUnit::class, $factory->buildPlugin(PhpUnit::class, []));
    }
}
