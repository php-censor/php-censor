<?php

declare(strict_types=1);

namespace PHPCensor\Exception;

use PHPCensor\Common\Exception\RuntimeException;

/**
 * ssh-keygen cannot run on this host (not installed, proc_open() disabled, no writable temporary directory...),
 * as opposed to ssh-keygen running and rejecting a key.
 *
 * @package    PHP Censor
 * @subpackage Application
 */
class SshKeygenUnavailableException extends RuntimeException
{
}
