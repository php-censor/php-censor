<?php

declare(strict_types=1);

namespace PHPCensor\Exception\HttpException;

use PHPCensor\Exception\HttpException;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class NotFoundException extends HttpException
{
    protected int $errorCode = 404;

    protected string $statusMessage = 'Not Found';
}
