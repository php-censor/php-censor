<?php

declare(strict_types=1);

namespace PHPCensor\Model\Build;

use Override;

use function sprintf;
use function trim;

/**
 * Gitlab Build Model.
 *
 * @author André Cianfarani <a.cianfarani@c2is.fr>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class GitlabBuild extends GitBuild
{
    /**
     * Get link to commit from another source (i.e. Github).
     *
     * @return string
     */
    #[Override]
    public function getCommitLink()
    {
        $domain = $this->getProject()->getAccessInformation('domain');

        return '//' . $domain . '/' . $this->getProject()->getReference() . '/commit/' . $this->getCommitId();
    }

    /**
     * Get link to branch from another source (i.e. Github).
     *
     * @return string
     */
    #[Override]
    public function getBranchLink()
    {
        $domain = $this->getProject()->getAccessInformation('domain');

        return '//' . $domain . '/' . $this->getProject()->getReference() . '/tree/' . $this->getBranch();
    }

    /**
     * Get link to specific file (and line) in a the repo's branch.
     *
     * @return string|null
     */
    #[Override]
    public function getFileLinkTemplate()
    {
        return sprintf(
            '//%s/%s/blob/%s/{FILE}#L{LINE}',
            $this->getProject()->getAccessInformation('domain'),
            $this->getProject()->getReference(),
            $this->getCommitId()
        );
    }

    /**
     * Get the URL to be used to clone this remote repository.
     */
    #[Override]
    protected function getCloneUrl()
    {
        $key = trim($this->getProject()->getSshPrivateKey());

        $user = $this->getProject()->getAccessInformation('user');
        $domain = $this->getProject()->getAccessInformation('domain');
        $port = $this->getProject()->getAccessInformation('port');

        if (!empty($key)) {
            $url = 'ssh://' . $user . '@' . $domain;
        } else {
            $url = 'https://' . $domain;
        }

        if (!empty($port)) {
            $url .= ':' . $port;
        }

        return $url . '/' . $this->getProject()->getReference() . '.git';
    }
}
