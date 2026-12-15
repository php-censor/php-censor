<?php

declare(strict_types=1);

namespace PHPCensor\Security;

use Attribute;

/**
 * Marks a controller action as accepting only HTTP POST requests.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class RequirePost
{
}
