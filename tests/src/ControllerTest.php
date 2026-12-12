<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Override;
use PHPCensor\Configuration;
use PHPCensor\Controller;
use PHPCensor\DatabaseManager;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;

class TestController extends Controller
{
    #[Override]
    public function init(): void
    {
    }

    public function data(): array
    {
        return ['status' => 'ok'];
    }
}

/**
 * @internal
 */
#[CoversNothing]
class ControllerTest extends TestCase
{
    private Controller $controller;
    private StoreRegistry $storeRegistry;
    private Configuration $configuration;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $configuration = new Configuration('');

        $databaseManager = $this
            ->getStubBuilder(DatabaseManager::class)
            ->setConstructorArgs([$configuration])
            ->getStub()
        ;

        $this->storeRegistry = $this
            ->getStubBuilder(StoreRegistry::class)
            ->setConstructorArgs([$databaseManager])
            ->getStub()
        ;

        $this->controller = $this->createController(new Request());
    }

    private function createController(Request $request): Controller
    {
        return new TestController($this->configuration, $this->storeRegistry, $request, new Session());
    }

    public function testHandleActionReturningArray(): void
    {
        // Webhook actions return arrays (see WebhookController::handleAction()).
        $this->assertSame(['status' => 'ok'], $this->controller->handleAction('data', []));
    }

    public function testConstruct(): void
    {
        $this->assertInstanceOf(Controller::class, $this->controller);
    }

    public function testGetParam(): void
    {
        $controller = $this->createController(new Request(['param2' => 'value2']));

        $this->assertSame('value2', $controller->getParam('param2'));
        $this->assertNull($controller->getParam('param3'));
        $this->assertSame('default', $controller->getParam('param3', 'default'));
    }

    public function testGetParamLookupOrder(): void
    {
        $request = new Request(
            ['from_query' => 'query', 'both' => 'query', 'all' => 'query'],
            ['from_body' => 'body', 'both' => 'body', 'all' => 'body'],
            ['all' => 'attribute']
        );
        $controller = $this->createController($request);

        $this->assertSame('query', $controller->getParam('from_query'));
        $this->assertSame('body', $controller->getParam('from_body'));
        $this->assertSame('query', $controller->getParam('both'));
        $this->assertSame('attribute', $controller->getParam('all'));
    }

    public function testGetParamWithArrayValue(): void
    {
        $controller = $this->createController(new Request([], ['groups' => ['1', '2']]));

        $this->assertSame(['1', '2'], $controller->getParam('groups'));
    }

    public function testHandleAction(): void
    {
        $controller = $this->createController(new Request(['param5' => 'value5']));

        $this->assertSame('value5', $controller->handleAction('getParam', ['param5']));
    }

    public function testHasActionSuccess(): void
    {
        $this->assertTrue($this->controller->hasAction('getParam'));
    }

    public function testHasActionFailed(): void
    {
        $this->assertFalse($this->controller->hasAction('getParamNew'));
    }
}
