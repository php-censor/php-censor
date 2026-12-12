<?php

namespace PHPCensor\Model\Build;

/**
 * GogsBuild Build Model
 *
 * @package    PHP Censor
 * @subpackage Application
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class GogsBuild extends GitBuild
{
    /**
     * Get a cleaned reference to generate link
     *
     * @return string
     */
    protected function getCleanedReferenceForLink()
    {
        return \preg_replace('/\.git$/i', '', $this->getProject()->getReference());
    }

    /**
     * Get link to commit from Gogs repository
     *
     * @return string
     */
    #[\Override]
    public function getCommitLink()
    {
        return $this->getCleanedReferenceForLink() . '/commit/' . $this->getCommitId();
    }

    /**
     * Get link to branch from Gogs repository
     *
     * @return string
     */
    #[\Override]
    public function getBranchLink()
    {
        return $this->getCleanedReferenceForLink() . '/src/' . $this->getBranch();
    }

    /**
     * Get link to specific file (and line) in a the repo's branch
     *
     * @return string|null
     */
    #[\Override]
    public function getFileLinkTemplate()
    {
        return \sprintf(
            '%s/src/%s/{FILE}#L{LINE}',
            $this->getCleanedReferenceForLink(),
            $this->getCommitId()
        );
    }
}
