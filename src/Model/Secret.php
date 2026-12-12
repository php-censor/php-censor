<?php

declare(strict_types=1);

namespace PHPCensor\Model;

use PHPCensor\Model\Base\Secret as BaseSecret;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Secret extends BaseSecret
{
    final public const string SECRET_NAME_PATTERN = '^[-_\w\d]+$';
}
