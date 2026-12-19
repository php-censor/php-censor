<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Override;
use PHPCensor\Configuration;
use PHPCensor\Controller;
use PHPCensor\DatabaseManager;
use PHPCensor\Exception\HttpException\NotFoundException;
use PHPCensor\StoreRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function view(int $projectId): string
    {
        return 'view:' . $projectId;
    }

    public function untyped($buildId): string
    {
        return 'untyped:' . $buildId;
    }

    public function edit(?int $groupId = null): string
    {
        return 'edit:' . ($groupId ?? 'new');
    }

    public function reset(int $userId, string $key): string
    {
        return 'reset:' . $userId . ':' . $key;
    }

    public function label(string $name): string
    {
        return 'label:' . $name;
    }
}

/**
 * @internal
 */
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

    public function testHandleActionPassesValidId(): void
    {
        $this->assertSame('view:42', $this->controller->handleAction('view', [42]));
        $this->assertSame('view:42', $this->controller->handleAction('view', ['projectId' => 42]));
        $this->assertSame('view:2147483647', $this->controller->handleAction('view', [2147483647]));
        $this->assertSame('untyped:7', $this->controller->handleAction('untyped', [7]));
        $this->assertSame('untyped:7', $this->controller->handleAction('untyped', ['7']));
        $this->assertSame('reset:3:abc', $this->controller->handleAction('reset', [3, 'abc']));
    }

    public function testHandleActionLeavesOptionalIdAbsent(): void
    {
        $this->assertSame('edit:new', $this->controller->handleAction('edit', []));
        $this->assertSame('edit:5', $this->controller->handleAction('edit', [5]));
    }

    public function testHandleActionIgnoresParametersThatAreNotIds(): void
    {
        $this->assertSame('label:abc', $this->controller->handleAction('label', ['abc']));
    }

    #[DataProvider('provideMalformedIds')]
    public function testHandleActionRejectsMalformedId(mixed $id): void
    {
        $this->expectException(NotFoundException::class);

        $this->controller->handleAction('view', [$id]);
    }

    #[DataProvider('provideMalformedIds')]
    public function testHandleActionRejectsMalformedIdOnUntypedParameter(mixed $id): void
    {
        $this->expectException(NotFoundException::class);

        $this->controller->handleAction('untyped', [$id]);
    }

    #[DataProvider('provideMalformedIds')]
    public function testHandleActionRejectsMalformedOptionalId(mixed $id): void
    {
        $this->expectException(NotFoundException::class);

        $this->controller->handleAction('edit', [$id]);
    }

    public static function provideMalformedIds(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'empty string' => [''];
        yield 'negative string' => ['-1'];
        yield 'negative int' => [-1];
        yield 'quote' => ["1'"];
        yield 'null byte' => ["1\0"];
        yield 'encoded null byte' => ['%00'];
        yield 'trailing newline' => ["1\n"];
        yield 'decimal' => ['1.5'];
        yield 'out of range string' => ['99999999999999999999'];
        yield 'out of range int' => [2147483648];
        yield 'array' => [[1]];
        yield 'null' => [null];
    }

    public function testHandleActionRejectsMissingRequiredId(): void
    {
        $this->expectException(NotFoundException::class);

        $this->controller->handleAction('view', []);
    }

    public function testHandleActionRejectsMissingRequiredIdAfterOtherArguments(): void
    {
        $this->expectException(NotFoundException::class);

        $this->controller->handleAction('reset', []);
    }
}
