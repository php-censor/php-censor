<?php

declare(strict_types=1);

namespace PHPCensor\Exception\HttpException;

use PHPCensor\Exception\HttpException;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class ForbiddenException extends HttpException
{
    protected int $errorCode = 403;

    protected string $statusMessage = 'Forbidden';
}
