<?php

declare(strict_types=1);

namespace PHPCensor;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\ParameterBag;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class ArrayConfiguration extends ParameterBag implements ConfigurationInterface
{
    #[Override]
    public function load(): void
    {
    }
}
