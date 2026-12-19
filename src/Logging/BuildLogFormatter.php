<?php

declare(strict_types=1);

namespace PHPCensor\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;
use Override;

use function implode;
use function preg_split;

/**
 * Formats build log records as plain text lines prefixed with the record timestamp.
 *
 * Multi-line messages, empty lines and ANSI escape sequences are preserved as is.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BuildLogFormatter implements FormatterInterface
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s';

    #[Override]
    public function formatBatch(array $records): string
    {
        $formatted = [];
        foreach ($records as $record) {
            $formatted[] = $this->format($record);
        }

        return implode("\n", $formatted);
    }

    #[Override]
    public function format(LogRecord $record): string
    {
        $message = (string) $record->message;
        if ('' === $message) {
            return '';
        }

        $prefix = '[' . $record->datetime->format(self::DATE_FORMAT) . '] ';

        $lines = preg_split('/\r\n|\r|\n/', $message);
        if (false === $lines) {
            return $prefix . $message;
        }

        foreach ($lines as $index => $line) {
            if ('' !== $line) {
                $lines[$index] = $prefix . $line;
            }
        }

        return implode("\n", $lines);
    }
}
