<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Logging;

use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPCensor\Logging\BuildDBLogHandler;
use PHPCensor\Model\Build;
use PHPCensor\Store\BuildStore;
use PHPCensor\Store\SecretStore;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class BuildDBLogHandlerTest extends TestCase
{
    public function testErrorRecordFlushesImmediately(): void
    {
        $secretStore = $this->createStub(SecretStore::class);
        $secretStore->method('getAll')->willReturn(['items' => [], 'count' => 0]);

        $build = $this->createStub(Build::class);
        $build->method('getLog')->willReturn('');
        $build->method('getBuildPath')->willReturn('/tmp/build/');

        $savedLogs = [];
        $buildStore = $this->createMock(BuildStore::class);
        $buildStore
            ->expects($this->exactly(2))
            ->method('save')
            ->with($build)
            ->willReturn($build)
        ;

        $build->method('setLog')->willReturnCallback(static function (?string $log) use (&$savedLogs): bool {
            $savedLogs[] = $log;

            return true;
        });

        $handler = new BuildDBLogHandler($secretStore, $buildStore, $build, Level::Debug);

        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-19 12:00:00'),
            channel: 'php-censor',
            level: Level::Info,
            message: 'RUNNING PLUGIN: php_loc',
        ));

        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-19 12:00:01'),
            channel: 'php-censor',
            level: Level::Error,
            message: 'Exception: Could not find phploc/phploc.phar',
        ));

        $handler->close();

        $this->assertCount(2, $savedLogs);
        $this->assertSame(
            "[2026-12-19 12:00:00] RUNNING PLUGIN: php_loc\n" .
            "[2026-12-19 12:00:01] Exception: Could not find phploc/phploc.phar\n",
            (string) $savedLogs[1]
        );
    }

    public function testCloseFlushesBufferedRecordsOnce(): void
    {
        $secretStore = $this->createStub(SecretStore::class);
        $secretStore->method('getAll')->willReturn(['items' => [], 'count' => 0]);

        $savedLogs = [];
        $build = $this->createStub(Build::class);
        $build->method('getLog')->willReturn('');
        $build->method('getBuildPath')->willReturn('/tmp/build/');
        $build->method('setLog')->willReturnCallback(static function (?string $log) use (&$savedLogs): bool {
            $savedLogs[] = $log;

            return true;
        });

        $buildStore = $this->createMock(BuildStore::class);
        $buildStore
            ->expects($this->exactly(2))
            ->method('save')
            ->with($build)
            ->willReturn($build)
        ;

        $handler = new BuildDBLogHandler($secretStore, $buildStore, $build, Level::Debug);

        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-19 12:00:00'),
            channel: 'php-censor',
            level: Level::Info,
            message: 'First line',
        ));

        $handler->handle(new LogRecord(
            datetime: new DateTimeImmutable('2026-12-19 12:00:01'),
            channel: 'php-censor',
            level: Level::Info,
            message: 'Second line',
        ));

        $handler->close();
        $handler->close();
        unset($handler);

        $this->assertCount(2, $savedLogs);
        $this->assertSame(
            "[2026-12-19 12:00:00] First line\n[2026-12-19 12:00:01] Second line\n",
            $savedLogs[1]
        );
    }
}
