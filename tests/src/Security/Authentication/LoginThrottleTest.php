<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Security\Authentication;

use Override;
use PHPCensor\Security\Authentication\LoginThrottle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @internal
 */
class LoginThrottleTest extends TestCase
{
    private int $now = 1000000;

    private LoginThrottle $throttle;

    #[Override]
    protected function setUp(): void
    {
        $this->throttle = new LoginThrottle(new ArrayAdapter(), 3, 900, fn (): int => $this->now);
    }

    private function failLogins(string $login, string $clientIp, int $times): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $this->throttle->recordFailure($login, $clientIp);
        }
    }

    public function testBlocksAfterMaxAttempts(): void
    {
        $this->failLogins('jane@example.com', '10.0.0.1', 2);

        $this->assertFalse($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));

        $this->failLogins('jane@example.com', '10.0.0.1', 1);

        $this->assertTrue($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));
    }

    public function testLoginIsCaseInsensitive(): void
    {
        $this->failLogins('Jane@Example.com', '10.0.0.1', 3);

        $this->assertTrue($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));
    }

    public function testResetClearsTheCounter(): void
    {
        $this->failLogins('jane@example.com', '10.0.0.1', 3);
        $this->throttle->reset('jane@example.com', '10.0.0.1');

        $this->assertFalse($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));

        $this->failLogins('jane@example.com', '10.0.0.1', 2);

        $this->assertFalse($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));
    }

    public function testOtherAccountIsNotAffected(): void
    {
        $this->failLogins('jane@example.com', '10.0.0.1', 3);

        $this->assertFalse($this->throttle->isBlocked('john@example.com', '10.0.0.1'));
    }

    public function testOtherClientIpIsNotAffected(): void
    {
        $this->failLogins('jane@example.com', '10.0.0.1', 3);

        $this->assertFalse($this->throttle->isBlocked('jane@example.com', '10.0.0.2'));
    }

    public function testBlockEndsWhenTheWindowExpires(): void
    {
        $this->failLogins('jane@example.com', '10.0.0.1', 3);
        $this->now += 899;

        $this->assertTrue($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));

        ++$this->now;

        $this->assertFalse($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));
    }

    public function testFailuresAfterTheWindowStartANewCount(): void
    {
        $this->failLogins('jane@example.com', '10.0.0.1', 2);
        $this->now += 900;
        $this->failLogins('jane@example.com', '10.0.0.1', 2);

        $this->assertFalse($this->throttle->isBlocked('jane@example.com', '10.0.0.1'));
    }

    public function testDefaults(): void
    {
        $throttle = new LoginThrottle(new ArrayAdapter());

        for ($i = 0; $i < 4; ++$i) {
            $throttle->recordFailure('jane@example.com', '10.0.0.1');
        }

        $this->assertFalse($throttle->isBlocked('jane@example.com', '10.0.0.1'));

        $throttle->recordFailure('jane@example.com', '10.0.0.1');

        $this->assertTrue($throttle->isBlocked('jane@example.com', '10.0.0.1'));
    }
}
