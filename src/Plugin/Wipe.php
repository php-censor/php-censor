<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Override;
use PHPCensor\Plugin;

use function is_dir;

/**
 * Wipe Plugin - Wipes a folder.
 *
 * @author Claus Due <claus@namelesscoder.net>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Wipe extends Plugin
{
    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'wipe';
    }

    /**
     * Wipes a directory's contents.
     */
    #[Override]
    public function execute()
    {
        $build = $this->builder->buildPath;

        if ($this->directory === $build) {
            return true;
        }

        if (is_dir($this->directory)) {
            $cmd = 'rm -Rf "%s"';

            return $this->builder->executeCommand($cmd, $this->directory);
        }

        return true;
    }
}
