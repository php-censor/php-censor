<?php

declare(strict_types=1);

namespace PHPCensor\Exception;

use PHPCensor\Common\Exception\RuntimeException;

/**
 * Thrown when a build has been cancelled (and/or marked for deletion) while it is running.
 */
class BuildCancelledException extends RuntimeException
{
}
