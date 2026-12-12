<?php

declare(strict_types=1);

namespace PHPCensor\Exception\HttpException;

use PHPCensor\Exception\HttpException;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class NotAuthorizedException extends HttpException
{
    protected int $errorCode = 401;

    protected string $statusMessage = 'Not Authorized';
}
