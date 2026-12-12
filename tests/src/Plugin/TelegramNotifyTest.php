<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use PHPCensor\Plugin\TelegramNotify;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 */
#[CoversNothing]
class TelegramNotifyTest extends TestCase
{
    #[DataProvider('provideSplitChatIdAndTopicIdCases')]
    public function testSplitChatIdAndTopicId($chatId, $expectedThreadId): void
    {
        $reflection = new ReflectionClass(TelegramNotify::class);
        $method = $reflection->getMethod('splitChatIdAndTopicId');
        $instance = $reflection->newInstanceWithoutConstructor();

        $result = $method->invoke($instance, $chatId);
        $this->assertSame($expectedThreadId, $result);
    }

    public static function provideSplitChatIdAndTopicIdCases(): iterable
    {
        return [
            'without message thread id' => ['-12345', ['-12345', null]],
            'with message thread id' => ['12345/67890', ['12345', '67890']],
            'empty thread id' => ['12345/', ['12345', null]],
            'not group chat' => ['12345', ['12345', null]],
            'empty input' => ['', ['', null]],
            'only slash' => ['/', ['', null]],
            'double slash' => ['//', ['', null]],
            'group id digits only' => [12345, ['12345', null]],
            'group id digits only (negative)' => [-12345, ['-12345', null]],
            'zero topic id' => ['-12345/0', ['-12345', '0']],
            'spaces' => ['   -12345/0   ', ['-12345', '0']],
        ];
    }
}
