<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Logging;

use PHPCensor\Logging\BuildLogRenderer;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class BuildLogRendererTest extends TestCase
{
    public function testEmptyLogRendersEmptyString(): void
    {
        $renderer = new BuildLogRenderer();

        $this->assertSame('', $renderer->render(''));
    }

    public function testRendersNumberedLinesWithoutTrailingEmptyLine(): void
    {
        $renderer = new BuildLogRenderer();

        $html = $renderer->render("First line\nSecond line\n");

        $this->assertMatchesRegularExpression(
            '/<span class="build-log-line-number">1<\/span><span class="build-log-line-content">.*?First line<\/span><\/span><\/div>/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<span class="build-log-line-number">2<\/span><span class="build-log-line-content">.*?Second line<\/span><\/span><\/div>/',
            $html
        );
        $this->assertStringNotContainsString('>3</span>', $html);
    }

    public function testPreservesIntentionalEmptyLines(): void
    {
        $renderer = new BuildLogRenderer();

        $html = $renderer->render("First\n\nThird\n");

        $this->assertMatchesRegularExpression(
            '/<span class="build-log-line-number">2<\/span><span class="build-log-line-content">(?:<span[^>]*><\/span>)?<\/span><\/div>/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<span class="build-log-line-number">3<\/span><span class="build-log-line-content">.*?Third<\/span><\/span><\/div>/',
            $html
        );
    }

    public function testConvertsAnsiCodesToHtml(): void
    {
        $renderer = new BuildLogRenderer();

        $html = $renderer->render("\033[0;32mGreen line\033[0m\nPlain line\n");

        $this->assertStringContainsString('ansi_color_fg_green', $html);
        $this->assertStringContainsString('Green line', $html);
        $this->assertStringContainsString('Plain line', $html);
    }

    public function testPreservesOpenTagsAcrossLines(): void
    {
        $renderer = new BuildLogRenderer();

        $html = $renderer->render("\033[0;32mFirst\nSecond\033[0m\n");

        $this->assertMatchesRegularExpression(
            '/<span class="[^"]*ansi_color_fg_green[^"]*">First<\/span>/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<span class="[^"]*ansi_color_fg_green[^"]*">Second<\/span>/',
            $html
        );
    }

    public function testRendersLegacyLogWithoutTimestamps(): void
    {
        $renderer = new BuildLogRenderer();

        $html = $renderer->render("Old log line\n");

        $this->assertMatchesRegularExpression(
            '/<span class="build-log-line-number">1<\/span><span class="build-log-line-content">.*?Old log line<\/span><\/span><\/div>/',
            $html
        );
        $this->assertStringNotContainsString('[20', $html);
    }
}
