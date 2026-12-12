<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Util\Fake;

use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;

class ExamplePluginFull extends Plugin
{
    #[Override]
    public static function pluginName(): string
    {
        return 'example_plugin_full';
    }

    public function __construct(Builder $builder, Build $build, public array $options = [])
    {
    }

    #[Override]
    public function execute(): void
    {
    }
}
