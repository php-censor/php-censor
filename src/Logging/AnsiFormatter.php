<?php

declare(strict_types=1);

namespace PHPCensor\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

/**
 * @package    PHP Censor
 * @subpackage Application
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class AnsiFormatter extends LineFormatter
{
    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function format(LogRecord $record): string
    {
        return \str_replace(
            ["\033[0;31m", "\033[0m", "\033[0;32m", "\033[0;36m"],
            '',
            parent::format($record)
        );
    }
}
