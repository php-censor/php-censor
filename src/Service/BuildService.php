<?php

declare(strict_types=1);

namespace PHPCensor\Service;

use DateInterval;
use DateTime;
use Exception;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\SocketFactoryInterface;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPCensor\BuildFactory;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\Environment\EnvResolutionException;
use PHPCensor\Environment\EnvVarResolver;
use PHPCensor\Exception\HttpException;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\ProjectStore;
use PHPCensor\StoreRegistry;
use PHPCensor\Worker\BuildWorker;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

use function count;
use function exec;
use function file_exists;
use function file_get_contents;
use function filter_var;
use function in_array;
use function is_array;
use function is_link;
use function json_encode;
use function sprintf;
use function str_starts_with;

/**
 * The build service handles the creation, duplication and deletion of builds.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BuildService
{
    public bool $queueError = false;

    public function __construct(
        private readonly ConfigurationInterface $configuration,
        private readonly StoreRegistry $storeRegistry,
        private readonly BuildFactory $buildFactory,
        private readonly BuildStore $buildStore,
        private readonly ProjectStore $projectStore,
    ) {
    }

    public function createBuild(
        Project $project,
        ?int $environmentId = null,
        string $commitId = '',
        ?string $branch = null,
        ?string $tag = null,
        ?string $committerEmail = null,
        ?string $commitMessage = null,
        int $source = Build::SOURCE_UNKNOWN,
        ?int $userId = null,
        ?array $extra = null,
    ): Build {
        // The commit ID, the branch and the tag end up in the version control commands run by the
        // worker (hg clone, hg checkout, git archive, ...). A value that starts with "-" would be
        // read as an option there (Mercurial scans every argument for --config, git archive accepts
        // --output=<path>), so such values are rejected upfront:
        if (str_starts_with($commitId, '-')) {
            throw new InvalidArgumentException('The commit ID must not start with "-".');
        }

        if (null !== $branch && str_starts_with($branch, '-')) {
            throw new InvalidArgumentException('The branch must not start with "-".');
        }

        if (null !== $tag && str_starts_with($tag, '-')) {
            throw new InvalidArgumentException('The tag must not start with "-".');
        }

        $build = new Build($this->storeRegistry);
        $build->setCreateDate(new DateTime());
        $build->setProjectId($project->getId());
        $build->setStatusPending();
        $build->setEnvironmentid($environmentId);

        if (is_array($extra)) {
            $build->setExtra($extra);
        }

        $branches = $project->getBranchesByEnvironment($environmentId);
        $build->addExtraValue('branches', $branches);

        $build->setSource($source);

        if (!$userId) {
            $userId = null;
        }
        $build->setUserId($userId);
        $build->setCommitId($commitId);

        if (!empty($branch)) {
            $build->setBranch($branch);
        } else {
            $build->setBranch($project->getDefaultBranch());
        }

        if (!empty($tag)) {
            $build->setTag($tag);
        }

        if (
            !empty($committerEmail)
            && false !== filter_var($committerEmail, \FILTER_VALIDATE_EMAIL)
        ) {
            $build->setCommitterEmail($committerEmail);
        }

        if (!empty($commitMessage)) {
            $build->setCommitMessage($commitMessage);
        }

        /** @var Build $build */
        $build = $this->buildStore->save($build);
        $buildId = $build->getId();

        if (!empty($buildId)) {
            $project = $build->getProject();
            $build = $this->buildFactory->getBuild($build);
            $build->sendStatusPostback();
            $this->addBuildToQueue(
                $build,
                (null !== $project) ? $project->getBuildPriority() : Project::DEFAULT_BUILD_PRIORITY
            );
        }

        return $build;
    }

    /**
     * @throws HttpException
     */
    public function createPeriodicalBuilds(LoggerInterface $logger): void
    {
        $periodicalConfig = null;
        if (file_exists(APP_DIR . 'periodical.yml')) {
            try {
                $periodicalConfig = new Yaml()->parse(
                    file_get_contents(APP_DIR . 'periodical.yml')
                );

                if (is_array($periodicalConfig)) {
                    $periodicalConfig = new EnvVarResolver()->resolve($periodicalConfig);
                }
            } catch (ParseException|EnvResolutionException|EnvNotFoundException $e) {
                $logger->error(
                    sprintf(
                        'Invalid periodical builds config ("app/periodical.yml")! Exception: %s',
                        $e->getMessage()
                    ),
                    ['exception' => $e]
                );

                return;
            }
        }

        if (empty($periodicalConfig)
            || empty($periodicalConfig['projects'])
            || !is_array($periodicalConfig['projects'])) {
            $logger->warning('Empty periodical builds config ("app/periodical.yml")!');

            return;
        }

        $buildsCount = 0;
        foreach ($periodicalConfig['projects'] as $projectId => $projectConfig) {
            /** @var Project $project */
            $project = $this->projectStore->getById((int) $projectId);

            if (!$project
                || empty($projectConfig['interval'])
                || empty($projectConfig['branches'])
                || !is_array($projectConfig['branches'])) {
                $logger->warning(
                    sprintf(
                        'Invalid/empty section for project #%s ("app/periodical.yml")!',
                        $projectId
                    )
                );

                continue;
            }

            $date = new DateTime('now');

            try {
                $interval = new DateInterval($projectConfig['interval']);
            } catch (Throwable $e) {
                $logger->error(
                    sprintf(
                        'Invalid datetime interval for project #%s! Exception: %s',
                        $projectId,
                        $e->getMessage()
                    ),
                    [$e]
                );

                return;
            }

            $date->sub($interval);

            foreach ($projectConfig['branches'] as $branch) {
                $latestBuild = $this->buildStore->getLatestBuildByProjectAndBranch($projectId, $branch);

                if ($latestBuild) {
                    $status = (int) $latestBuild->getStatus();
                    if (Build::STATUS_RUNNING === $status || Build::STATUS_PENDING === $status) {
                        continue;
                    }

                    if ($date <= $latestBuild->getFinishDate()) {
                        continue;
                    }
                }

                ++$buildsCount;

                $this->createBuild(
                    $project,
                    null,
                    '',
                    $branch,
                    null,
                    null,
                    null,
                    Build::SOURCE_PERIODICAL
                );
            }
        }

        $logger->notice(
            sprintf(
                'Created %d periodical builds for %d projects.',
                $buildsCount,
                count($periodicalConfig['projects'])
            )
        );
    }

    /**
     * @throws Exception
     */
    public function createDuplicateBuild(Build $originalBuild, int $source): Build
    {
        $build = new Build($this->storeRegistry);
        $build->setParentId($originalBuild->getId());
        $build->setProjectId($originalBuild->getProjectId());
        $build->setCommitId($originalBuild->getCommitId());
        $build->setBranch($originalBuild->getBranch());
        $build->setTag($originalBuild->getTag());
        $build->setCommitterEmail($originalBuild->getCommitterEmail());
        $build->setCommitMessage($originalBuild->getCommitMessage());
        $build->setExtra($originalBuild->getExtra());
        $build->setEnvironmentId($originalBuild->getEnvironmentId());
        $build->setSource($source);
        $build->setUserId($originalBuild->getUserId());
        $build->setCreateDate(new DateTime());
        $build->setStatusPending();

        /** @var Build $build */
        $build = $this->buildStore->save($build);
        $buildId = $build->getId();

        if (!empty($buildId)) {
            $build = $this->buildFactory->getBuild($build);
            $project = $build->getProject();
            $build->sendStatusPostback();
            $this->addBuildToQueue(
                $build,
                (null !== $project) ? $project->getBuildPriority() : Project::DEFAULT_BUILD_PRIORITY
            );
        }

        return $build;
    }

    /**
     * @throws HttpException
     */
    public function deleteOldByProject(int $projectId): void
    {
        $keepBuilds = (int) $this->configuration->get('php-censor.build.keep_builds', 100);
        $builds = $this->buildStore->getOldByProject($projectId, $keepBuilds);

        /** @var Build $build */
        foreach ($builds['items'] as $build) {
            $build->removeBuildDirectory(true);
            $this->buildStore->delete($build);
        }
    }

    public function deleteAllByProject(int $projectId): void
    {
        $this->buildStore->deleteAllByProject($projectId);

        try {
            $projectPaths = [
                RUNTIME_DIR . 'builds/' . $projectId . '/',
                PUBLIC_DIR . 'artifacts/pdepend/' . $projectId . '/',
                PUBLIC_DIR . 'artifacts/phpunit/' . $projectId . '/',
            ];

            $fileSystem = new Filesystem();

            foreach ($projectPaths as $projectPath) {
                if (is_link($projectPath)) {
                    // Remove the symlink without using recursive.
                    exec(sprintf('rm "%s"', $projectPath));
                } else {
                    $fileSystem->remove($projectPath);
                }
            }
        } catch (Throwable) {
        }
    }

    /**
     * Delete a given build.
     *
     * Pending and running builds are cancelled and marked as deleted; the physical deletion is performed
     * by the worker (or by the recovery) after the build process has been stopped.
     */
    public function deleteBuild(Build $build): bool
    {
        if (!$build->getId()) {
            return false;
        }

        if ($build->isDeleted()) {
            return true;
        }

        if (in_array($build->getStatus(), [Build::STATUS_PENDING, Build::STATUS_RUNNING], true)) {
            if ($this->buildStore->requestCancelAndDelete($build->getId())) {
                return true;
            }

            // The build may have just finished: re-read it and delete it if it is no longer active.
            $freshBuild = $this->buildFactory->getBuildById($build->getId());
            if (!$freshBuild) {
                return false;
            }
            if (in_array($freshBuild->getStatus(), [Build::STATUS_PENDING, Build::STATUS_RUNNING], true)) {
                return false;
            }

            $freshBuild->removeBuildDirectory(true);

            return $this->buildStore->delete($freshBuild);
        }

        $build->removeBuildDirectory(true);

        return $this->buildStore->delete($build);
    }

    /**
     * Takes a build and puts it into the queue to be run (if using a queue).
     *
     * @param int $buildPriority priority in queue relative to default
     */
    public function addBuildToQueue(Build $build, int $buildPriority = Project::DEFAULT_BUILD_PRIORITY): void
    {
        $buildId = $build->getId();

        if (empty($buildId)) {
            return;
        }

        $jobData = [
            'build_id' => $buildId,
        ];

        $this->addJobToQueue(BuildWorker::JOB_TYPE_BUILD, $jobData, $buildPriority + Project::OFFSET_BETWEEN_BUILD_AND_QUEUE);
    }

    public function addJobToQueue(string $jobType, array $jobData, int $queuePriority = PheanstalkPublisherInterface::DEFAULT_PRIORITY): void
    {
        $settings = $this->configuration->get('php-censor.queue', []);
        if (!empty($settings['host']) && !empty($settings['name'])) {
            $jobData['type'] = $jobType;
            try {
                $pheanstalk = Pheanstalk::create(
                    $settings['host'],
                    (int) $this->configuration->get('php-censor.queue.port', SocketFactoryInterface::DEFAULT_PORT)
                );

                $pheanstalk->useTube(new TubeName($settings['name']));
                $pheanstalk->put(
                    (string) json_encode($jobData),
                    $queuePriority,
                    PheanstalkPublisherInterface::DEFAULT_DELAY,
                    (int) $this->configuration->get('php-censor.queue.lifetime', 600)
                );

                if (BuildWorker::JOB_TYPE_BUILD === $jobType && !empty($jobData['build_id'])) {
                    $this->buildStore->markQueued((int) $jobData['build_id']);
                }
            } catch (Throwable) {
                $this->queueError = true;
            }
        }
    }
}
