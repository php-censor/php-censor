<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Override;
use PHPCensor\Plugin;

use function current;
use function is_array;
use function is_numeric;
use function key;
use function putenv;

/**
 * Environment variable plugin.
 *
 * @author Steve Kamerman <stevekamerman@gmail.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Env extends Plugin
{
    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'env';
    }

    /**
     * Adds the specified environment variables to the builder environment.
     */
    #[Override]
    public function execute()
    {
        $success = true;
        foreach ($this->options as $key => $value) {
            if (is_numeric($key)) {
                // This allows the developer to specify env vars like " - FOO=bar" or " - FOO: bar"
                $envVar = is_array($value)
                    ? (key($value) . '=' . current($value))
                    : $value;
            } else {
                // This allows the standard syntax: "FOO: bar"
                $envVar = "{$key}={$value}";
            }

            if (!putenv($this->builder->interpolate($envVar, true))) {
                $success = false;
                $this->builder->logFailure('Unable to set environment variable');
            }
        }

        return $success;
    }
}
