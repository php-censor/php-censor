<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Http;

use PHPCensor\Http\SecurityHeaders;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
class SecurityHeadersTest extends TestCase
{
    public function testDefaultsAreAdded(): void
    {
        $response = new Response();

        new SecurityHeaders($response, Request::create('http://localhost/'))->apply();

        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'));
    }

    public function testExistingValuesAreKept(): void
    {
        $response = new Response();
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('referrer-policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'custom');

        new SecurityHeaders($response, Request::create('https://localhost/'))->apply();

        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('custom', $response->headers->get('X-Content-Type-Options'));
    }

    public function testStrictTransportSecurityIsSentOnSecureRequest(): void
    {
        $response = new Response();

        new SecurityHeaders($response, Request::create('https://localhost/'))->apply();

        $this->assertSame('max-age=31536000', $response->headers->get('Strict-Transport-Security'));
    }

    public function testStrictTransportSecurityIsNotSentOnPlainRequest(): void
    {
        $response = new Response();

        new SecurityHeaders($response, Request::create('http://localhost/'))->apply();

        $this->assertFalse($response->headers->has('Strict-Transport-Security'));
    }

    public function testExistingStrictTransportSecurityIsKept(): void
    {
        $response = new Response();
        $response->headers->set('Strict-Transport-Security', 'max-age=60');

        new SecurityHeaders($response, Request::create('https://localhost/'))->apply();

        $this->assertSame('max-age=60', $response->headers->get('Strict-Transport-Security'));
    }
}
