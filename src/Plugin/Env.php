<?php

namespace PHPCensor\Plugin;

use PHPCensor\Plugin;

/**
 * Env variable plugin
 *
 * @package    PHP Censor
 * @subpackage Application
 *
 * @author Steve Kamerman <stevekamerman@gmail.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Env extends Plugin
{
    /**
     * @return string
     */
    public static function pluginName()
    {
        return 'env';
    }

    /**
    * Adds the specified env variables to the builder env
    */
    public function execute()
    {
        $success = true;
        foreach ($this->options as $key => $value) {
            if (\is_numeric($key)) {
                // This allows the developer to specify env vars like " - FOO=bar" or " - FOO: bar"
                $envVar = \is_array($value)
                    ? (\key($value) . '=' . \current($value))
                    : $value;
            } else {
                // This allows the standard syntax: "FOO: bar"
                $envVar = "$key=$value";
            }

            if (!\putenv($this->builder->interpolate($envVar, true))) {
                $success = false;
                $this->builder->logFailure('Unable to set env variable');
            }
        }

        return $success;
    }
}
