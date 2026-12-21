<?php

declare(strict_types=1);

namespace PHPCensor\Form\Element;

use Override;
use PHPCensor\Security\CsrfTokenManager;
use PHPCensor\View;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Csrf extends Hidden
{
    public function __construct(
        private readonly CsrfTokenManager $csrfTokenManager,
    ) {
        parent::__construct(CsrfTokenManager::FIELD_NAME);
    }

    #[Override]
    public function validate(): bool
    {
        return $this->csrfTokenManager->isValid($this->value);
    }

    #[Override]
    protected function onPreRender(View &$view): void
    {
        parent::onPreRender($view);

        $this->setValue($this->csrfTokenManager->getToken());
        $view->value = $this->getValue();
    }
}
