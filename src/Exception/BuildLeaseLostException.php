<?php

declare(strict_types=1);

namespace PHPCensor\Exception;

use PHPCensor\Common\Exception\RuntimeException;

/**
 * Thrown when a worker has lost the lease (ownership) of a build.
 */
class BuildLeaseLostException extends RuntimeException
{
}
