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
class ApplicationTest extends TestCase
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

    public function testRouteMatchingNoControllerAnswersNotFound(): void
    {
        $response = $this->handle('/no-such-controller/index');

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }
}
