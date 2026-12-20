<?php

declare(strict_types=1);

namespace PHPCensor\Command;

use Override;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Exception\HttpException;
use PHPCensor\Service\BuildRecoveryService;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\ProjectStore;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

/**
 * Recovers builds abandoned by dead workers and finishes deletion of cancelled builds.
 */
class RecoverBuildsCommand extends Command
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->setName('php-censor:recover-builds')
            ->setDescription('Recovers builds with expired leases and deletes cancelled builds.')
        ;
    }

    /**
     * @throws RuntimeException
     * @throws HttpException
     */
    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        parent::execute($input, $output);

        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');

        /** @var ProjectStore $projectStore */
        $projectStore = $this->storeRegistry->get('Project');

        $buildFactory = new BuildFactory(
            $this->configuration,
            $this->storeRegistry
        );

        $buildService = new BuildService(
            $this->configuration,
            $this->storeRegistry,
            $buildFactory,
            $buildStore,
            $projectStore
        );

        $recoveryService = new BuildRecoveryService(
            $this->configuration,
            $this->storeRegistry,
            $buildFactory,
            $buildService,
            $this->logger
        );

        $recovered = $recoveryService->recover();

        $output->writeln(sprintf('Recovered %d build(s).', $recovered));

        return 0;
    }
}
