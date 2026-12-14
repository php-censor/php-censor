<?php

declare(strict_types=1);

namespace PHPCensor\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;

use function array_key_exists;
use function base64_encode;
use function hash_equals;
use function is_string;
use function random_bytes;
use function rtrim;
use function strtr;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
final readonly class CsrfTokenManager
{
    public const string SESSION_KEY = 'csrf_token';
    public const string FIELD_NAME = '_csrf';
    public const string HEADER_NAME = 'X-CSRF-Token';

    public function __construct(
        private Session $session,
    ) {
    }

    public function getToken(): string
    {
        $token = $this->session->get(self::SESSION_KEY);
        if (is_string($token) && '' !== $token) {
            return $token;
        }

        return $this->rotateToken();
    }

    public function rotateToken(): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->session->set(self::SESSION_KEY, $token);

        return $token;
    }

    public function isValid(mixed $token): bool
    {
        $sessionToken = $this->session->get(self::SESSION_KEY);
        if (!is_string($sessionToken) || '' === $sessionToken || !is_string($token) || '' === $token) {
            return false;
        }

        return hash_equals($sessionToken, $token);
    }

    public function validateRequest(Request $request): bool
    {
        $body = $request->request->all();
        if (array_key_exists(self::FIELD_NAME, $body)) {
            return $this->isValid($body[self::FIELD_NAME]);
        }

        return $this->isValid($request->headers->get(self::HEADER_NAME));
    }
}
