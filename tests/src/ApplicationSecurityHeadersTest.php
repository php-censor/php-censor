<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use PHPCensor\Application;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
class ApplicationSecurityHeadersTest extends TestCase
{
    private function handle(string $uri): Response
    {
        $application = new Application(
            $this->createStub(ConfigurationInterface::class),
            $this->createStub(StoreRegistry::class),
            Request::create($uri),
            new Session(new MockArraySessionStorage()),
        );

        return $application->handleRequest();
    }

    public function testErrorResponseCarriesSecurityHeaders(): void
    {
        $response = $this->handle('https://localhost/no-such-controller/index');

        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'));
        $this->assertSame('max-age=31536000', $response->headers->get('Strict-Transport-Security'));
    }

    public function testPlainRequestCarriesNoStrictTransportSecurity(): void
    {
        $response = $this->handle('http://localhost/no-such-controller/index');

        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertFalse($response->headers->has('Strict-Transport-Security'));
    }
}
