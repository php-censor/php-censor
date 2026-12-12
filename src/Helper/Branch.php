<?php

declare(strict_types=1);

namespace PHPCensor\Helper;

use PHPCensor\Model\Base\Project;

/**
 * @package    PHP Censor
 * @subpackage Application
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Branch
{
    public static function getDefaultBranchName(string $projectType): string
    {
        return match ($projectType) {
            Project::TYPE_HG, Project::TYPE_BITBUCKET_HG => 'default',
            Project::TYPE_SVN => 'trunk',
            default => 'master',
        };
    }
}
