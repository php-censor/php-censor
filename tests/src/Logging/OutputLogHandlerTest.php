<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Logging;

use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPCensor\Logging\OutputLogHandler;
use PHPCensor\Model\Secret;
use PHPCensor\Store\SecretStore;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

class TestingOutputLogHandler extends OutputLogHandler
{
    public function publicWrite(LogRecord $record): void
    {
        $this->write($record);
    }
}

/**
 * @internal
 */
class OutputLogHandlerTest extends TestCase
{
    public function testWrite(): void
    {
        $output = $this->createMock(NullOutput::class);
        $output
            ->expects($this->once())
            ->method('write')
            ->with('Formatted message')
        ;

        $handler = new TestingOutputLogHandler($output);

        $handler->publicWrite(new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'log',
            level: Level::Info,
            message: 'Message',
            formatted: 'Formatted message',
        ));
    }

    public function testWriteMasksSecretValues(): void
    {
        $output = $this->createMock(NullOutput::class);
        $output
            ->expects($this->once())
            ->method('write')
            ->with('Shell command: echo TOKEN=%SECRET:mytoken%')
        ;

        $handler = new TestingOutputLogHandler($output, $this->secretStoreWith('mytoken', 's3cr3t'));

        $handler->publicWrite(new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'log',
            level: Level::Info,
            message: 'Shell command: echo TOKEN=s3cr3t',
            formatted: 'Shell command: echo TOKEN=s3cr3t',
        ));
    }

    public function testWriteLeavesTheMessageAloneWhenThereAreNoSecrets(): void
    {
        $output = $this->createMock(NullOutput::class);
        $output
            ->expects($this->once())
            ->method('write')
            ->with('Shell command: echo TOKEN=s3cr3t')
        ;

        $secretStore = $this->createStub(SecretStore::class);
        $secretStore->method('getAll')->willReturn(['items' => [], 'count' => 0]);

        $handler = new TestingOutputLogHandler($output, $secretStore);

        $handler->publicWrite(new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'log',
            level: Level::Info,
            message: 'Shell command: echo TOKEN=s3cr3t',
            formatted: 'Shell command: echo TOKEN=s3cr3t',
        ));
    }

    public function testWriteMaskingIsSkippedWithoutAStore(): void
    {
        $output = $this->createMock(NullOutput::class);
        $output
            ->expects($this->once())
            ->method('write')
            ->with('Shell command: echo TOKEN=s3cr3t')
        ;

        $handler = new TestingOutputLogHandler($output);

        $handler->publicWrite(new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'log',
            level: Level::Info,
            message: 'Shell command: echo TOKEN=s3cr3t',
            formatted: 'Shell command: echo TOKEN=s3cr3t',
        ));
    }

    public function testWriteIgnoresSecretsWithAnEmptyValue(): void
    {
        $output = $this->createMock(NullOutput::class);
        $output
            ->expects($this->once())
            ->method('write')
            ->with('Shell command: echo TOKEN= ')
        ;

        $handler = new TestingOutputLogHandler($output, $this->secretStoreWith('mytoken', '  '));

        $handler->publicWrite(new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'log',
            level: Level::Info,
            message: 'Shell command: echo TOKEN= ',
            formatted: 'Shell command: echo TOKEN= ',
        ));
    }

    private function secretStoreWith(string $name, string $value): SecretStore
    {
        $storeRegistry = $this->createStub(StoreRegistry::class);

        $secret = new Secret($storeRegistry, ['name' => $name, 'value' => $value]);

        $secretStore = $this->createStub(SecretStore::class);
        $secretStore->method('getAll')->willReturn(['items' => [$secret], 'count' => 1]);

        return $secretStore;
    }
}
