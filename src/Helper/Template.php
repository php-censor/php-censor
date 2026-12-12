<?php

declare(strict_types=1);

namespace PHPCensor\Helper;

use voku\helper\AntiXSS;

use function is_bool;
use function is_float;
use function is_int;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Template
{
    protected static ?AntiXSS $antiXss = null;

    public static function clean($param)
    {
        if (null === $param) {
            return null;
        }

        if (is_bool($param) || is_int($param) || is_float($param)) {
            return $param;
        }

        self::$antiXss ??= new AntiXSS();

        $antiXss = self::$antiXss;

        return $antiXss->xss_clean((string) $param);
    }
}
