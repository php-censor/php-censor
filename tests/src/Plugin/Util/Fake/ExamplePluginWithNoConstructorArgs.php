<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Util\Fake;

use Override;
use PHPCensor\Plugin;

class ExamplePluginWithNoConstructorArgs extends Plugin
{
    #[Override]
    public static function pluginName(): string
    {
        return 'example_plugin_with_no_constructor_args';
    }

    #[Override]
    public function execute(): void
    {
    }
}
