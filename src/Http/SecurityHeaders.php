<?php

declare(strict_types=1);

namespace PHPCensor\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class SecurityHeaders
{
    private const array DEFAULTS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'same-origin',
    ];

    private const string HSTS_HEADER = 'Strict-Transport-Security';
    private const string HSTS_VALUE = 'max-age=31536000';

    public function __construct(
        private Response $response,
        private Request $request,
    ) {
    }

    public function apply(): void
    {
        foreach (self::DEFAULTS as $name => $value) {
            $this->setIfMissing($name, $value);
        }

        if ($this->request->isSecure()) {
            $this->setIfMissing(self::HSTS_HEADER, self::HSTS_VALUE);
        }
    }

    private function setIfMissing(string $name, string $value): void
    {
        if (!$this->response->headers->has($name)) {
            $this->response->headers->set($name, $value);
        }
    }
}
