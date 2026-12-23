<?php

declare(strict_types=1);

namespace PHPCensor\Command;

use Monolog\Handler\AbstractHandler;
use Monolog\Logger;
use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Logging\OutputLogHandler;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Command\Command as BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function define;
use function sprintf;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
abstract class Command extends BaseCommand
{
    public function __construct(
        protected ConfigurationInterface $configuration,
        protected DatabaseManager $databaseManager,
        protected StoreRegistry $storeRegistry,
        protected LoggerInterface $logger,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    protected function configureLogging(OutputInterface $output): void
    {
        $level = LogLevel::ERROR;
        if ($output->isDebug()) {
            $level = LogLevel::DEBUG;
        } elseif ($output->isVeryVerbose()) {
            $level = LogLevel::INFO;
        } elseif ($output->isVerbose()) {
            $level = LogLevel::NOTICE;
        }

        if ($this->logger instanceof Logger) {
            $handlers = $this->logger->getHandlers();
            foreach ($handlers as $handler) {
                if ($handler instanceof AbstractHandler) {
                    $handler->setLevel($level);
                }
            }

            if (!$output->isQuiet()) {
                // Without database settings there is no secret to mask (e.g. "php-censor:install"),
                // and reading the secret store would fail from within the log handler.
                /** @var SecretStore|null $secretStore */
                $secretStore = $this->configuration->get('php-censor.database', [])
                    ? $this->storeRegistry->get('Secret')
                    : null;

                $this->logger->pushHandler(
                    new OutputLogHandler($output, $secretStore, $level)
                );
            }
        }

        if ($output->isDebug()) {
            $this->logger->notice(
                sprintf('Command "%s" started in debug mode (-vvv).', $this->getName())
            );

            define('DEBUG_MODE', true);
        }
    }

    #[Override]
    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $this->configureLogging($output);

        return 0;
    }
}
