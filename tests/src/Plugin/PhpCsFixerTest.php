<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Plugin;

use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Model\BuildError;
use PHPCensor\Plugin\PhpCsFixer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function json_encode;

/**
 * Unit test for the PHP CS Fixer plugin report parsing (sebastian/diff).
 *
 * @internal
 */
#[CoversNothing]
class PhpCsFixerTest extends TestCase
{
    public function testProcessReportParsesDiff(): void
    {
        $diff = <<<'DIFF'
            --- Original
            +++ New
            @@ -10,5 +10,5 @@
             class Foo
             {
            -    public function bar() {
            +    public function bar()
            +    {
                     return 1;
            DIFF;

        $report = (string) json_encode([
            'files' => [
                [
                    'name' => 'src/Foo.php',
                    'appliedFixers' => ['braces_position'],
                    'diff' => $diff,
                ],
            ],
        ]);

        $builder = $this->createStub(Builder::class);
        $build = $this->createMock(Build::class);

        $reportedErrors = [];
        $build
            ->expects($this->exactly(2))
            ->method('reportError')
            ->willReturnCallback(static function (...$arguments) use (&$reportedErrors): void {
                $reportedErrors[] = $arguments;
            })
        ;

        $reflection = new ReflectionClass(PhpCsFixer::class);
        $plugin = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('builder')->setValue($plugin, $builder);
        $reflection->getProperty('build')->setValue($plugin, $build);
        $reflection->getProperty('reportErrors')->setValue($plugin, true);

        $warnings = $reflection->getMethod('processReport')->invoke($plugin, $report);

        $this->assertSame(1, $warnings);

        [, $plugin, $message, $severity, $file, $line] = $reportedErrors[0];
        $this->assertSame('php_cs_fixer', $plugin);
        $this->assertSame(BuildError::SEVERITY_LOW, $severity);
        $this->assertSame('src/Foo.php', $file);
        $this->assertSame(12, $line);
        $this->assertStringContainsString("-    public function bar() {\r\n+    public function bar()\r\n+    {", $message);

        $this->assertSame('PHP CS Fixer failed fixers: braces_position', $reportedErrors[1][2]);
    }
}
