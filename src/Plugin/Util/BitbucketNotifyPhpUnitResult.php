<?php

declare(strict_types=1);

namespace PHPCensor\Plugin\Util;

use Override;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BitbucketNotifyPhpUnitResult extends BitbucketNotifyPluginResult
{
    public function __construct($plugin, $left, $right)
    {
        parent::__construct($plugin, $left, $right);
        $this->outputFormat = "%s | %01.2f\t=> %01.2f\t%s";
    }

    #[Override]
    public function isImproved()
    {
        return $this->right > $this->left;
    }

    #[Override]
    public function isDegraded()
    {
        return $this->right < $this->left;
    }

    #[Override]
    protected function getTaskDescriptionMessage()
    {
        return 'pls fix %s because the coverage has decreased from %d to %d';
    }
}
