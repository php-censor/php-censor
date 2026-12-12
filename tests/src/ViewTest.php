<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\View;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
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
}
