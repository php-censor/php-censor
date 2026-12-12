<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication\Openid;

use Psr\Clock\ClockInterface;

/**
 * @package    PHP Censor
 * @subpackage Application
 */
final class SystemClock implements ClockInterface
{
    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
