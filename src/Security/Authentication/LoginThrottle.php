<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication;

use Closure;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

use function hash;
use function is_array;
use function is_int;
use function mb_strtolower;
use function time;

final readonly class LoginThrottle
{
    public const int DEFAULT_MAX_ATTEMPTS = 5;
    public const int DEFAULT_WINDOW = 900;

    private Closure $clock;

    public function __construct(
        private CacheItemPoolInterface $pool,
        private int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        private int $window = self::DEFAULT_WINDOW,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function isBlocked(string $login, ?string $clientIp): bool
    {
        return $this->failures($this->item($login, $clientIp))['count'] >= $this->maxAttempts;
    }

    public function recordFailure(string $login, ?string $clientIp): void
    {
        $item = $this->item($login, $clientIp);
        $failures = $this->failures($item);

        if (0 === $failures['count']) {
            $failures['since'] = ($this->clock)();
        }

        ++$failures['count'];

        $item->set($failures);
        $item->expiresAfter($this->window);
        $this->pool->save($item);
    }

    public function reset(string $login, ?string $clientIp): void
    {
        $this->pool->deleteItem($this->key($login, $clientIp));
    }

    /**
     * @return array{count: int, since: int}
     */
    private function failures(CacheItemInterface $item): array
    {
        $value = $item->get();

        if (
            !is_array($value)
            || !is_int($value['count'] ?? null)
            || !is_int($value['since'] ?? null)
            || ($this->clock)() - $value['since'] >= $this->window
        ) {
            return ['count' => 0, 'since' => 0];
        }

        return ['count' => $value['count'], 'since' => $value['since']];
    }

    private function item(string $login, ?string $clientIp): CacheItemInterface
    {
        return $this->pool->getItem($this->key($login, $clientIp));
    }

    private function key(string $login, ?string $clientIp): string
    {
        return hash('sha256', mb_strtolower($login) . '|' . (string) $clientIp);
    }
}
