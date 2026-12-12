<?php

declare(strict_types=1);

namespace PHPCensor\Command;

use Override;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Exception\HttpException;
use PHPCensor\Model\Project;
use PHPCensor\Service\BuildService;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\ProjectStore;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_shift;
use function count;
use function sprintf;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 * @author Dan Cryer <dan@block8.co.uk>
 */
class RebuildQueueCommand extends Command
{
    #[Override]
    protected function configure(): void
    {
        $this
            ->setName('php-censor:rebuild-queue')
            ->setDescription('Rebuilds the PHP Censor worker queue.')
        ;
    }

    /**
     * @throws RuntimeException
     * @throws HttpException
     */
    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var BuildStore $buildStore */
        $buildStore = $this->storeRegistry->get('Build');

        /** @var ProjectStore $projectStore */
        $projectStore = $this->storeRegistry->get('Project');

        $result = $buildStore->getByStatus(0);

        $this->logger->info(sprintf('Found %d builds', count($result['items'])));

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

        while (count($result['items'])) {
            $build = array_shift($result['items']);
            $build = $buildFactory->getBuild($build);
            $project = $build->getProject();

            $this->logger->info('Added build #' . $build->getId() . ' to queue.');
            $buildService->addBuildToQueue(
                $build,
                (null !== $project) ? $project->getBuildPriority() : Project::DEFAULT_BUILD_PRIORITY
            );
        }

        return 0;
    }
}
