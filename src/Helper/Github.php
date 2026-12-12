<?php

declare(strict_types=1);

namespace PHPCensor\Helper;

use GuzzleHttp\Client;
use PHPCensor\Common\Application\ConfigurationInterface;

use function base64_encode;
use function strtolower;

/**
 * The Github Helper class provides some Github API call functionality.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Github
{
    public function __construct(private readonly ConfigurationInterface $configuration)
    {
    }

    /**
     * Create a comment on a specific file (and commit) in a Github Pull Request.
     */
    public function createPullRequestComment($repo, $pullId, $commitId, $file, $line, $comment)
    {
        $token = $this->configuration->get('php-censor.github.token');

        if (!$token) {
            return null;
        }

        $url = '/repos/' . strtolower((string) $repo) . '/pulls/' . $pullId . '/comments';

        $params = [
            'body' => $comment,
            'commit_id' => $commitId,
            'path' => $file,
            'position' => $line,
        ];

        $client = new Client();
        $client->post('https://api.github.com' . $url, [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($token . ':x-oauth-basic'),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'json' => $params,
        ]);
    }

    /**
     * Create a comment on a Github commit.
     */
    public function createCommitComment($repo, $commitId, $file, $line, $comment)
    {
        $token = $this->configuration->get('php-censor.github.token');

        if (!$token) {
            return null;
        }

        $url = '/repos/' . strtolower((string) $repo) . '/commits/' . $commitId . '/comments';

        $params = [
            'body' => $comment,
            'path' => $file,
            'position' => $line,
        ];

        $client = new Client();
        $client->post('https://api.github.com' . $url, [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($token . ':x-oauth-basic'),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'json' => $params,
        ]);
    }
}
