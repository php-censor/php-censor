<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use PHPCensor\Configuration;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function dirname;

/**
 * @internal
 */
#[CoversNothing]
class ConfigurationTest extends TestCase
{
    public function testEmptyYamlConfig(): void
    {
        $configuration = new Configuration('');

        $this->assertSame([], $configuration->all());
    }

    public function testYamlConfig(): void
    {
        $configuration = new Configuration(dirname(__DIR__) . '/data/configuration.yml');

        $this->assertSame(['test' => 'test'], $configuration->all());
    }
}
