<?php

declare(strict_types=1);

namespace PHPCensor\Form\Element;

use Override;
use PHPCensor\View;
use Symfony\Component\HttpFoundation\Session\Session;

use function base64_encode;
use function hash_equals;
use function is_string;
use function random_bytes;
use function rtrim;
use function strtr;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Csrf extends Hidden
{
    public function __construct(
        private readonly Session $session,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    #[Override]
    public function validate(): bool
    {
        $tokens = $this->session->get('csrf_tokens');
        $sessionToken = $tokens[$this->getName()] ?? null;

        // No token issued for this form (or an empty one): nothing can match it.
        if (!is_string($sessionToken) || '' === $sessionToken || !is_string($this->value)) {
            return false;
        }

        return hash_equals($sessionToken, $this->value);
    }

    #[Override]
    protected function onPreRender(View &$view): void
    {
        parent::onPreRender($view);

        $this->setValue(
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')
        );

        $view->value = $this->getValue();

        $tokens = $this->session->get('csrf_tokens');
        $tokens[$this->getName()] = $this->getValue();

        $this->session->set('csrf_tokens', $tokens);
    }
}
