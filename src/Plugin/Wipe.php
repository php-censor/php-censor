<?php

namespace PHPCensor\Plugin;

use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;

/**
 * Wipe Plugin - Wipes a folder
 *
 * @package    PHP Censor
 * @subpackage Application
 *
 * @author Claus Due <claus@namelesscoder.net>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Wipe extends Plugin
{
    /**
     * @return string
     */
    #[\Override]
    public static function pluginName()
    {
        return 'wipe';
    }

    /**
    * Wipes a directory's contents
    */
    #[\Override]
    public function execute()
    {
        $build = $this->builder->buildPath;

        if ($this->directory === $build) {
            return true;
        }

        if (\is_dir($this->directory)) {
            $cmd = 'rm -Rf "%s"';

            return $this->builder->executeCommand($cmd, $this->directory);
        }

        return true;
    }
}
