<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication\Openid;

use Psr\Clock\ClockInterface;

/**
 * @package    PHP Censor
 * @subpackage Application
 */
final class FrozenClock implements ClockInterface
{
    public function __construct(private \DateTimeImmutable $now)
    {
    }

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function modify(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
