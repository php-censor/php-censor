<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin\Util;

use PHPCensor\Plugin\Util\BitbucketNotifyPluginResult;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class BitbucketNotifyPluginResultTest extends TestCase
{
    #[DataProvider('provideFormattingCases')]
    public function testFormatting(array $input, array $expected): void
    {
        $pluginResult = new BitbucketNotifyPluginResult($input[0], $input[1], $input[2]);
        $this->assertSame($expected['degraded'], $pluginResult->isDegraded());
        $this->assertSame($expected['taskDescription'], $pluginResult->generateTaskDescription());
        $this->assertSame($expected['formattedOutput'], $pluginResult->generateFormattedOutput(10));
        $this->assertSame($expected['degraded'], $pluginResult->isDegraded());
        $this->assertSame($expected['improved'], $pluginResult->isImproved());
        $this->assertSame($expected['unchanged'], $pluginResult->isUnchanged());
    }

    public static function provideFormattingCases(): iterable
    {
        return [
            'unchanged' => [
                [
                    'test', 0, 0,
                ],
                [
                    'unchanged' => true,
                    'improved' => false,
                    'degraded' => false,
                    'string' => 'test',
                    'formattedOutput' => "test       | 0\t=> 0",
                    'taskDescription' => '',
                ],
            ],
            'unchangedWithFail' => [
                [
                    'test', 1, 1,
                ],
                [
                    'unchanged' => true,
                    'improved' => false,
                    'degraded' => false,
                    'string' => 'test',
                    'formattedOutput' => "test       | 1\t=> 1\tpls improve me :-(",
                    'taskDescription' => '',
                ],
            ],
            'improved' => [
                [
                    'test', 1, 0,
                ],
                [
                    'unchanged' => false,
                    'improved' => true,
                    'degraded' => false,
                    'string' => 'test',
                    'formattedOutput' => "test       | 1\t=> 0\tgreat success!",
                    'taskDescription' => '',
                ],
            ],
            'degraded' => [
                [
                    'test', 0, 1,
                ],
                [
                    'unchanged' => false,
                    'improved' => false,
                    'degraded' => true,
                    'string' => 'test',
                    'formattedOutput' => "test       | 0\t=> 1\t!!!!! o_O",
                    'taskDescription' => 'pls fix test because it has increased from 0 to 1 errors',
                ],
            ],
        ];
    }

    public function testSetterGetter(): void
    {
        $pluginResult = new BitbucketNotifyPluginResult('noname', 9, 9);
        $this->assertFalse($pluginResult->isDegraded());
        $this->assertFalse($pluginResult->isImproved());
        $this->assertTrue($pluginResult->isUnchanged());

        $pluginResult->setLeft(99);
        $pluginResult->setRight(199);
        $pluginResult->setPlugin('BestPluginEver4Cod1ng');

        $this->assertSame('99', $pluginResult->getLeft());
        $this->assertSame(199, $pluginResult->getRight());
        $this->assertSame('BestPluginEver4Cod1ng', $pluginResult->getPlugin());
        $this->assertTrue($pluginResult->isDegraded());
        $this->assertFalse($pluginResult->isImproved());
        $this->assertFalse($pluginResult->isUnchanged());
    }
}
