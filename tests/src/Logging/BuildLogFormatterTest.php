<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Logging;

use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPCensor\Logging\BuildLogFormatter;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class BuildLogFormatterTest extends TestCase
{
    public function testFormatsSingleLineWithTimestamp(): void
    {
        $formatter = new BuildLogFormatter();

        $record = $this->createRecord('Hello world');

        $this->assertSame('[2026-12-19 12:34:56] Hello world', $formatter->format($record));
    }

    public function testFormatsMultiLineMessageAndPreservesEmptyLines(): void
    {
        $formatter = new BuildLogFormatter();

        $record = $this->createRecord("First\n\nThird\r\nFourth");

        $this->assertSame(
            "[2026-12-19 12:34:56] First\n\n[2026-12-19 12:34:56] Third\n[2026-12-19 12:34:56] Fourth",
            $formatter->format($record)
        );
    }

    public function testEmptyMessageReturnsEmptyString(): void
    {
        $formatter = new BuildLogFormatter();

        $this->assertSame('', $formatter->format($this->createRecord('')));
    }

    public function testPreservesAnsiCodes(): void
    {
        $formatter = new BuildLogFormatter();

        $message = "\033[0;32mSuccess\033[0m";

        $this->assertSame(
            "[2026-12-19 12:34:56] \033[0;32mSuccess\033[0m",
            $formatter->format($this->createRecord($message))
        );
    }

    private function createRecord(string $message): LogRecord
    {
        return new LogRecord(
            datetime: new DateTimeImmutable('2026-12-19 12:34:56'),
            channel: 'php-censor',
            level: Level::Info,
            message: $message,
        );
    }
}
