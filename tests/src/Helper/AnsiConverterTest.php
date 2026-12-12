<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SensioLabs\AnsiConverter\AnsiToHtmlConverter;

/**
 * @internal
 */
#[CoversNothing]
class AnsiConverterTest extends TestCase
{
    public function testConvertConvertToHtml(): void
    {
        $input = "\e[31mThis is red !\e[0m";
        $expectedOutput = '<span class="ansi_color_bg_black ansi_color_fg_red">This is red !</span>';

        $converter = new AnsiToHtmlConverter(inlineStyles: false);
        $actualOutput = $converter->convert($input);

        $this->assertSame($expectedOutput, $actualOutput);
    }
}
