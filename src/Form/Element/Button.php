<?php

declare(strict_types=1);

namespace PHPCensor\Form\Element;

use Override;
use PHPCensor\Form\Input;
use PHPCensor\View;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Button extends Input
{
    #[Override]
    public function validate(): bool
    {
        return true;
    }

    #[Override]
    protected function onPreRender(View &$view): void
    {
        parent::onPreRender($view);

        $view->type = 'button';
    }
}
