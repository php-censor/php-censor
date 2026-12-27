<?php

declare(strict_types=1);

namespace PHPCensor\Command;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\DatabaseManager;
use PHPCensor\Service\BuildService;
use PHPCensor\StoreRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates periodical builds from the "app/periodical.yml" config and adds them to the queue.
 *
 * An alternative to the worker's "--periodical-work" option: run this command from a cronjob
 * instead of letting a worker create the builds.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class PeriodicalBuildsCommand extends Command
{
    public function __construct(
        ConfigurationInterface $configuration,
        DatabaseManager $databaseManager,
        StoreRegistry $storeRegistry,
        LoggerInterface $logger,
        protected BuildService $buildService,
        ?string $name = null,
    ) {
        parent::__construct($configuration, $databaseManager, $storeRegistry, $logger, $name);
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->setName('php-censor:periodical-builds')
            ->setDescription('Creates periodical builds (config: "app/periodical.yml") and adds them to the queue.')
        ;
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        parent::execute($input, $output);

        $this->buildService->createPeriodicalBuilds($this->logger);

        return 0;
    }
}
