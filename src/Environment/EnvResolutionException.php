<?php

declare(strict_types=1);

namespace PHPCensor\Environment;

use RuntimeException;

/**
 * Thrown when "%env()%" placeholders cannot be resolved (unknown prefix, malformed placeholder,
 * array value embedded into a string, etc.).
 */
final class EnvResolutionException extends RuntimeException
{
}
