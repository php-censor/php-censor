<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Exception;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Form\Element\Text;
use PHPCensor\Form\Element\TextArea;
use PHPCensor\Model\Build;
use PHPCensor\Model\BuildError;
use PHPCensor\StoreRegistry;
use PHPCensor\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function substr_count;

/**
 * @internal
 */
class ViewTest extends TestCase
{
    public function testSimpleView(): void
    {
        $view = new View('simple', ROOT_DIR . 'tests/data/View/');
        $this->assertTrue('Hello' === $view->render());
    }

    public function testInvalidView(): void
    {
        self::expectException(RuntimeException::class);

        new View('dogs', ROOT_DIR . 'tests/data/View/');
    }

    public function testViewVars(): void
    {
        $view = new View('vars', ROOT_DIR . 'tests/data/View/');
        $view->who = 'World';

        $this->assertTrue(isset($view->who));
        $this->assertSame('World', $view->who);
        $this->assertFalse(isset($view->what));
        $this->assertTrue('Hello World' === $view->render());
    }

    #[DataProvider('provideEscapeHelperCases')]
    public function testEscapeHelper(mixed $input, string $expected): void
    {
        $view = new View('simple', ROOT_DIR . 'tests/data/View/');

        $this->assertSame($expected, $view->e($input));
    }

    public static function provideEscapeHelperCases(): iterable
    {
        return [
            'null' => [null, ''],
            'integer' => [42, '42'],
            'html tags and quotes' => [
                '<img src="x" onerror=\'alert(1)\'>&',
                '&lt;img src=&quot;x&quot; onerror=&#039;alert(1)&#039;&gt;&amp;',
            ],
            'utf8 preserved' => ['Привет & мир', 'Привет &amp; мир'],
            'invalid utf8 substituted' => ["bad\x80byte<", "bad\u{FFFD}byte&lt;"],
        ];
    }

    #[DataProvider('provideJsHelperCases')]
    public function testJsHelper(mixed $input, string $expected): void
    {
        $view = new View('simple', ROOT_DIR . 'tests/data/View/');

        $this->assertSame($expected, $view->js($input));
    }

    public static function provideJsHelperCases(): iterable
    {
        return [
            'script breakout' => [
                '</script><script>alert("x\'&")</script>',
                '"\u003C\/script\u003E\u003Cscript\u003Ealert(\u0022x\u0027\u0026\u0022)\u003C\/script\u003E"',
            ],
            'unicode preserved' => ['Привет', '"Привет"'],
            'array' => [['a' => '<b&c>'], '{"a":"\u003Cb\u0026c\u003E"}'],
            'int and bool' => [[1, true, null], '[1,true,null]'],
            'invalid utf8 substituted' => ["a\x80b", "\"a\u{FFFD}b\""],
        ];
    }

    #[DataProvider('provideBuildErrorsViewEscapesFileAndLinkCases')]
    public function testBuildErrorsViewEscapesFileAndLink(
        ?string $file,
        ?string $linkTemplate,
        string $expectedHref,
        string $expectedFileHtml,
        ?string $unexpectedRawSubstring = null,
    ): void {
        $build = $this->createStub(Build::class);
        $build->method('getFileLinkTemplate')->willReturn($linkTemplate);

        $error = new BuildError($this->createStub(StoreRegistry::class));
        $error->setPlugin('php_code_sniffer');
        $error->setSeverity(BuildError::SEVERITY_HIGH);
        $error->setFile($file);
        $error->setLineStart(10);
        $error->setLineEnd(12);
        $error->setMessage('<script>alert(1)</script>');

        $view = new View('Build/errors');
        $view->build = $build;
        $view->errors = [$error];

        $rendered = $view->render();

        $this->assertStringContainsString(
            '<td><a href="' . $expectedHref . '">' . $expectedFileHtml . '</a></td>',
            $rendered
        );
        $this->assertSame(2, substr_count($rendered, '<a href="' . $expectedHref . '">'));
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $rendered);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $rendered);

        if (null !== $unexpectedRawSubstring) {
            $this->assertStringNotContainsString($unexpectedRawSubstring, $rendered);
        }
    }

    public static function provideBuildErrorsViewEscapesFileAndLinkCases(): iterable
    {
        return [
            'html tag payload in github link' => [
                '<img src=x onerror=alert(document.domain)>.php',
                '//github.com/owner/repo/blob/abc123/{FILE}#L{LINE}-L{LINE_END}',
                '//github.com/owner/repo/blob/abc123/&lt;img src=x onerror=alert(document.domain)&gt;.php#L10-L12',
                '&lt;img src=x onerror=alert(document.domain)&gt;.php',
                '<img src=x',
            ],
            'attribute breakout quotes in bitbucket link with basefile' => [
                'dir/" onclick="alert(1)" data-s=\'x\'.php',
                'https://bitbucket.org/owner/repo/src/abc123/{FILE}#{BASEFILE}-{LINE}',
                'https://bitbucket.org/owner/repo/src/abc123/dir/&quot; onclick=&quot;alert(1)&quot; data-s=&#039;x&#039;.php#&quot; onclick=&quot;alert(1)&quot; data-s=&#039;x&#039;.php-10',
                'dir/&quot; onclick=&quot;alert(1)&quot; data-s=&#039;x&#039;.php',
                '" onclick="alert(1)"',
            ],
            'null file and null link template' => [
                null,
                null,
                '',
                '',
                null,
            ],
        ];
    }

    public function testFormViewsEscapeValues(): void
    {
        $text = new Text('title');
        $text->setLabel('<b>Label</b>');
        $text->setValue('" onfocus="alert(1)');
        $textHtml = $text->render();

        $this->assertStringContainsString('&lt;b&gt;Label&lt;/b&gt;', $textHtml);
        $this->assertStringContainsString('value="&quot; onfocus=&quot;alert(1)"', $textHtml);
        $this->assertStringNotContainsString('" onfocus="alert(1)', $textHtml);

        $textarea = new TextArea('config');
        $textarea->setValue('</textarea><script>alert(1)</script>');
        $textareaHtml = $textarea->render();

        $this->assertStringContainsString('&lt;/textarea&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $textareaHtml);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $textareaHtml);
    }

    public function testExceptionViewEscapesMessage(): void
    {
        $view = new View('exception');
        $view->exception = new Exception('<img src=x onerror=alert(1)>');

        $rendered = $view->render();

        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $rendered);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $rendered);
    }
}
