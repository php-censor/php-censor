<?php

declare(strict_types=1);

namespace PHPCensor\Model\Build;

use GuzzleHttp\Client;
use Override;
use PHPCensor\Builder;
use PHPCensor\Helper\Bitbucket;
use PHPCensor\Helper\Diff;
use PHPCensor\Model\Build;
use PHPCensor\Model\BuildError;
use PHPCensor\Traits\Model\Build\GitGetDiffLineNumberTrait;
use Throwable;

use function chmod;
use function dirname;
use function escapeshellarg;
use function file_put_contents;
use function in_array;
use function sprintf;
use function trim;
use function unlink;

/**
 * BitBucket Build Model.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BitbucketBuild extends GitBuild
{
    use GitGetDiffLineNumberTrait;

    public static array $pullrequestTriggersToSources = [
        'pullrequest:created' => Build::SOURCE_WEBHOOK_PULL_REQUEST_CREATED,
        'pullrequest:updated' => Build::SOURCE_WEBHOOK_PULL_REQUEST_UPDATED,
        'pullrequest:approved' => Build::SOURCE_WEBHOOK_PULL_REQUEST_APPROVED,
        'pullrequest:fulfilled' => Build::SOURCE_WEBHOOK_PULL_REQUEST_MERGED,
    ];

    /**
     * Get link to commit from another source (i.e. BitBucket).
     *
     * @return string
     */
    #[Override]
    public function getCommitLink()
    {
        return 'https://bitbucket.org/' . $this->getProject()->getReference() . '/commits/' . $this->getCommitId();
    }

    /**
     * Get link to branch from another source (i.e. BitBucket).
     *
     * @return string
     */
    #[Override]
    public function getBranchLink()
    {
        return 'https://bitbucket.org/' . $this->getProject()->getReference() . '/src/?at=' . $this->getBranch();
    }

    /**
     * Get link to remote branch (from pull request) from another source (i.e. BitBucket).
     *
     * @return string
     */
    #[Override]
    public function getRemoteBranchLink()
    {
        $remoteBranch = $this->getExtra('remote_branch');
        $remoteReference = $this->getExtra('remote_reference');

        return 'https://bitbucket.org/' . $remoteReference . '/src/?at=' . $remoteBranch;
    }

    /**
     * Get link to tag from another source (i.e. BitBucket).
     *
     * @return string
     */
    #[Override]
    public function getTagLink()
    {
        return 'https://bitbucket.org/' . $this->getProject()->getReference() . '/src/?at=' . $this->getTag();
    }

    /**
     * Send status updates to any relevant third parties (i.e. Bitbucket).
     *
     * @return bool
     */
    #[Override]
    public function sendStatusPostback()
    {
        if (!in_array($this->getSource(), Build::$webhookSources, true)) {
            return false;
        }

        $project = $this->getProject();
        if (empty($project)) {
            return false;
        }

        $username = $this->configuration->get('php-censor.bitbucket.username');
        $appPassword = $this->configuration->get('php-censor.bitbucket.app_password');

        if (empty($username) || empty($appPassword) || empty($this->getId())) {
            return false;
        }

        $allowStatusCommit = (bool) $this->configuration->get(
            'php-censor.bitbucket.status.commit',
            false
        );

        if (!$allowStatusCommit) {
            return false;
        }

        switch ($this->getStatus()) {
            case 0:
            case 1:
                $status = 'INPROGRESS';
                $description = 'PHP Censor build running.';

                break;
            case 2:
                $status = 'SUCCESSFUL';
                $description = 'PHP Censor build passed.';

                break;
            case 3:
                $status = 'FAILED';
                $description = 'PHP Censor build failed.';

                break;
            default:
                $status = 'STOPPED';
                $description = 'PHP Censor build failed to complete.';

                break;
        }

        $phpCensorUrl = $this->configuration->get('php-censor.url');

        $url = sprintf(
            '/2.0/repositories/%s/commit/%s/statuses/build',
            in_array($this->getSource(), Build::$pullRequestSources, true)
                ? $this->getExtra('remote_reference')
                : $project->getReference(),
            $this->getCommitId()
        );

        $client = new Client([
            'base_uri' => 'https://api.bitbucket.org',
            'http_errors' => false,
        ]);
        $response = $client->post($url, [
            'auth' => [$username, $appPassword],
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'state' => $status,
                'key' => 'PHP-CENSOR',
                'url' => $phpCensorUrl . '/build/view/' . $this->getId(),
                'name' => 'PHP Censor Build #' . $this->getId(),
                'description' => $description,
            ],
        ]);

        $status = $response->getStatusCode();

        return $status >= 200 && $status < 300;
    }

    /**
     * Get the URL to be used to clone this remote repository.
     *
     * @return string
     */
    #[Override]
    protected function getCloneUrl()
    {
        $key = trim($this->getProject()->getSshPrivateKey());

        if (!empty($key)) {
            return 'git@bitbucket.org:' . $this->getProject()->getReference() . '.git';
        }

        return 'https://bitbucket.org/' . $this->getProject()->getReference() . '.git';
    }

    /**
     * Get a template to use for generating links to files.
     *
     * @return string
     */
    #[Override]
    public function getFileLinkTemplate()
    {
        $bitbucket = new Bitbucket($this->configuration);

        return $bitbucket->getFileLinkTemplate($this);
    }

    #[Override]
    protected function postCloneSetup(Builder $builder, $cloneTo, ?array $extra = null)
    {
        $success = true;
        $skipGitFinalization = false;

        try {
            if (in_array($this->getSource(), Build::$pullRequestSources, true)) {
                $helper = new Bitbucket($this->configuration);
                $diff = $helper->getPullRequestDiff(
                    $this->getProject()->getReference(),
                    $this->getExtra('pull_request_number')
                );

                $diffFile = $this->writeDiff($builder->buildPath, $diff);

                $cmd = 'cd %s && git checkout -b php-censor/' . $this->getId() . ' && git apply %s';

                $success = $builder->executeCommand(
                    $cmd,
                    escapeshellarg($cloneTo),
                    escapeshellarg($diffFile),
                );

                unlink($diffFile);
                $skipGitFinalization = true;
            }
        } catch (Throwable) {
            $success = false;
        }

        if ($success && !$skipGitFinalization) {
            $success = parent::postCloneSetup($builder, $cloneTo, $extra);
        }

        return $success;
    }

    /**
     * Create an diff file on disk for this build.
     *
     * @param string $cloneTo
     * @param string $diff
     *
     * @return string
     */
    protected function writeDiff($cloneTo, $diff)
    {
        $filePath = dirname($cloneTo . '/temp');
        $diffFile = $filePath . '.patch';

        file_put_contents($diffFile, $diff);
        chmod($diffFile, 0o600);

        return $diffFile;
    }

    #[Override]
    public function reportError(
        Builder $builder,
        $plugin,
        $message,
        $severity = BuildError::SEVERITY_NORMAL,
        $file = null,
        $lineStart = null,
        $lineEnd = null,
    ): void {
        parent::reportError($builder, $plugin, $message, $severity, $file, $lineStart, $lineEnd);

        try {
            $allowCommentCommit = (bool) $this->configuration->get(
                'php-censor.bitbucket.comments.commit',
                false
            );

            $allowCommentPullRequest = (bool) $this->configuration->get(
                'php-censor.bitbucket.comments.pull_request',
                false
            );

            if ($allowCommentCommit || $allowCommentPullRequest) {
                if ($file) {
                    $diffLineNumber = $this->getDiffLineNumber($builder, $file, $lineStart);

                    if (null !== $diffLineNumber) {
                        $helper = new Bitbucket($this->configuration);

                        $repo = $this->getProject()->getReference();
                        $prNumber = $this->getExtra('pull_request_number');
                        $commit = $this->getCommitId();

                        if (!empty($prNumber)) {
                            if ($allowCommentPullRequest) {
                                $helper->createPullRequestComment($repo, $prNumber, $commit, $file, $lineStart, $message);
                            }
                        } else {
                            if ($allowCommentCommit) {
                                $helper->createCommitComment($repo, $commit, $file, $lineStart, $message);
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $builder->getBuildLogger()->logFailure('Exception: ' . $e->getMessage(), $e);
        }
    }
}
