<?php

declare(strict_types=1);

namespace PHPCensor\Form\Element;

use Override;
use PHPCensor\Form\Input;
use PHPCensor\View;

use function is_bool;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Checkbox extends Input
{
    protected bool $checked = false;

    protected $checkedValue;

    public function getCheckedValue()
    {
        return $this->checkedValue;
    }

    public function setCheckedValue(mixed $value): self
    {
        $this->checkedValue = $value;

        return $this;
    }

    #[Override]
    public function setValue($value): self
    {
        if (is_bool($value) && true === $value) {
            $this->value = $this->getCheckedValue();
            $this->checked = true;

            return $this;
        }

        if ($value === $this->getCheckedValue()) {
            $this->value = $this->getCheckedValue();
            $this->checked = true;

            return $this;
        }

        $this->value = $value;
        $this->checked = false;

        return $this;
    }

    #[Override]
    protected function onPreRender(View &$view): void
    {
        parent::onPreRender($view);

        $view->checkedValue = $this->getCheckedValue();
        $view->checked = $this->checked;
    }
}
