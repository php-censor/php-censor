<?php

declare(strict_types=1);

namespace PHPCensor\Logging;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Override;
use PHPCensor\Model\Build;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\SecretStore;

use function str_replace;
use function time;

/**
 * Class BuildDBLogHandler writes the build log to the database.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BuildDBLogHandler extends AbstractProcessingHandler
{
    use SanitizeSecretsTrait;

    protected string $logValue;

    /**
     * @var int last flush timestamp
     */
    protected int $flushTimestamp = 0;

    /**
     * @var int flush delay, seconds
     */
    protected int $flushDelay = 1;

    protected bool $dirty = false;

    public function __construct(
        private readonly SecretStore $secretStore,
        protected BuildStore $buildStore,
        protected Build $build,
        int|string|Level $level = Level::Info,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);

        $this->setFormatter(new BuildLogFormatter());

        // We want to add to any existing saved log information.
        $this->logValue = (string) $build->getLog();
    }

    #[Override]
    public function __destruct()
    {
        $this->close();
    }

    #[Override]
    public function close(): void
    {
        $this->flush();
    }

    public function flush(): void
    {
        if (!$this->dirty) {
            return;
        }

        $this->flushData();
    }

    /**
     * Flush buffered data.
     */
    protected function flushData(): void
    {
        $this->build->setLog($this->logValue);
        $this->buildStore->save($this->build);

        $this->flushTimestamp = time();
        $this->dirty = false;
    }

    private function sanitize(string $message): string
    {
        return str_replace([
            '\/',
            '//',
            $this->build->getBuildPath(),
            ROOT_DIR,
        ], [
            '/',
            '//',
            '<BUILD_PATH>/',
            '<PHP_CENSOR_PATH>/',
        ], $message);
    }

    #[Override]
    protected function getSecretStore(): ?SecretStore
    {
        return $this->secretStore;
    }

    /**
     * Write a log entry to the build log.
     */
    #[Override]
    protected function write(LogRecord $record): void
    {
        $this->logValue .= $this->sanitize(
            $this->sanitizeSecrets(
                (string) $record->formatted
            )
        ) . \PHP_EOL;
        $this->dirty = true;

        if (
            $record->level->value >= Level::Error->value
            || $this->flushTimestamp <= (time() - $this->flushDelay)
        ) {
            $this->flushData();
        }
    }
}
