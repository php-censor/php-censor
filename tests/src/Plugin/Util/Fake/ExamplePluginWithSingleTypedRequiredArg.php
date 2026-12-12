<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Util\Fake;

use Override;
use PHPCensor\Plugin;
use stdClass;

class ExamplePluginWithSingleTypedRequiredArg extends Plugin
{
    #[Override]
    public static function pluginName(): string
    {
        return 'example_plugin_with_single_typed_required_arg';
    }

    public $RequiredArgument;

    public function __construct(stdClass $requiredArgument)
    {
        $this->RequiredArgument = $requiredArgument;
    }

    #[Override]
    public function execute(): void
    {
    }
}
