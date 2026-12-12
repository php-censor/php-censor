<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Util\Fake;

use Override;
use PHPCensor\Plugin;

class ExamplePluginWithSingleRequiredArg extends Plugin
{
    #[Override]
    public static function pluginName(): string
    {
        return 'example_plugin_with_single_required_arg';
    }

    public function __construct(public $RequiredArgument)
    {
    }

    #[Override]
    public function execute(): void
    {
    }
}
