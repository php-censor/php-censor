<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use PHPCensor\Configuration;
use PHPCensor\Controller;
use PHPCensor\DatabaseManager;
use Symfony\Component\HttpFoundation\Request;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

class TestController extends Controller
{
    public function init(): void
    {
    }

    public function data(): array
    {
        return ['status' => 'ok'];
    }
}

class ControllerTest extends TestCase
{
    private Request $request;
    private Controller $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $configuration = new Configuration('');

        $databaseManager = $this
            ->getMockBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getMock();

        $storeRegistry = $this
            ->getMockBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getMock();

        $this->request = $this
            ->getMockBuilder(Request::class)
            ->getMock();

        $this->controller = new TestController($configuration, $storeRegistry, $this->request, new Session());
    }

    public function testHandleActionReturningArray(): void
    {
        // Webhook actions return arrays (see WebhookController::handleAction()).
        self::assertEquals(['status' => 'ok'], $this->controller->handleAction('data', []));
    }

    public function testConstruct(): void
    {
        self::assertInstanceOf(Controller::class, $this->controller);
    }

    public function testGetParam(): void
    {
        $this->request
            ->expects($this->once())
            ->method('get')
            ->with('param2')
            ->willReturn('value2');

        self::assertEquals('value2', $this->controller->getParam('param2'));
    }

    public function testHandleAction(): void
    {
        $this->request
            ->expects($this->once())
            ->method('get')
            ->with('param5');

        $this->controller->handleAction('getParam', ['param5']);
    }

    public function testHasActionSuccess(): void
    {
        self::assertEquals(true, $this->controller->hasAction('getParam'));
    }

    public function testHasActionFailed(): void
    {
        self::assertEquals(false, $this->controller->hasAction('getParamNew'));
    }
}
