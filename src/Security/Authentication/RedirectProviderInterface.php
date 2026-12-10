<?php

declare(strict_types=1);

namespace PHPCensor\Security\Authentication;

use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Openid\AccessDeniedException;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * User provider which authenticates by redirecting the browser to an external identity provider.
 *
 * @package    PHP Censor
 * @subpackage Application
 */
interface RedirectProviderInterface extends UserProviderInterface
{
    public function getKey(): string;

    /**
     * Text of the login button.
     */
    public function getLabel(): string;

    /**
     * Prepares the flow state in the session and returns the URL to redirect the browser to.
     *
     * @throws OpenidException
     */
    public function getAuthorizationUrl(string $redirectUri, SessionInterface $session): string;

    /**
     * Completes the flow from the provider's callback request and returns the authenticated user.
     * The flow state is consumed from the session on every call, successful or not.
     * Session migration and the login itself are left to the caller.
     *
     * @throws AccessDeniedException Policy refusal (carries a language key for the user)
     * @throws OpenidException         Any other failure
     */
    public function handleCallback(Request $request, string $redirectUri, SessionInterface $session): User;
}
