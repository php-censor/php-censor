<?php

declare(strict_types=1);

namespace PHPCensor\Logging;

use Monolog\Logger;
use PHPCensor\Model\Build;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

use function in_array;
use function is_array;
use function is_string;
use function str_replace;
use function strlen;
use function usort;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BuildLogger
{
    /**
     * @var string[]
     */
    private array $masks = [];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Build $build,
    ) {
    }

    public function log($message, string $level = LogLevel::INFO, array $context = []): void
    {
        if (!is_array($message)) {
            $message = [$message];
        }

        $context['build'] = $this->build->getId();

        foreach ($message as $item) {
            if (is_string($item) && [] !== $this->masks) {
                $item = str_replace($this->masks, '***', $item);
            }

            $this->logger->log($level, $item, $item ? $context : []);
        }
    }

    public function addMask(string $value): void
    {
        if ('' === $value || in_array($value, $this->masks, true)) {
            return;
        }

        $this->masks[] = $value;

        usort($this->masks, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    }

    public function logWarning(string $message): void
    {
        $this->log("\033[0;31m" . $message . "\033[0m");
    }

    public function logSuccess(string $message): void
    {
        $this->log("\033[0;32m" . $message . "\033[0m");
    }

    public function logFailure(string $message, ?Throwable $exception = null): void
    {
        $level = LogLevel::INFO;
        $context = [];

        if ($exception) {
            $level = LogLevel::ERROR;

            $context['exception'] = $exception;
            $context['trace'] = $exception->getTrace();
        }

        $this->log("\033[0;31m" . $message . "\033[0m", $level, $context);
    }

    public function logDebug(string $message): void
    {
        if ($this->build->isDebug()) {
            $this->log("\033[0;36m" . $message . "\033[0m", LogLevel::DEBUG);
        }
    }

    public function flush(): void
    {
        if (!$this->logger instanceof Logger) {
            return;
        }

        foreach ($this->logger->getHandlers() as $handler) {
            if ($handler instanceof BuildDBLogHandler) {
                $handler->flush();
            }
        }
    }
}
