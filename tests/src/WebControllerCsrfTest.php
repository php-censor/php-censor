<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Exception\HttpException\ForbiddenException;
use PHPCensor\Security\CsrfTokenManager;
use PHPCensor\Security\RequirePost;
use PHPCensor\StoreRegistry;
use PHPCensor\View;
use PHPCensor\WebController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
class WebControllerCsrfTest extends TestCase
{
    private Session $session;

    private CsrfTokenManager $csrfTokenManager;

    #[Override]
    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->csrfTokenManager = new CsrfTokenManager($this->session);
    }

    private function createFakeView(string $label): View
    {
        return new class($label) extends View {
            public function __construct(
                private readonly string $label,
            ) {
            }

            #[Override]
            public function render(): string
            {
                $token = (string) ($this->data['csrfToken'] ?? '');
                $content = (string) ($this->data['content'] ?? '');

                return $this->label . ':' . $token . ('' !== $content ? '|' . $content : '');
            }
        };
    }

    private function createController(Request $request, ?View $view = null, ?View $layout = null): WebController
    {
        $configuration = $this->createStub(ConfigurationInterface::class);
        $storeRegistry = $this->createStub(StoreRegistry::class);

        $controller = new class($configuration, $storeRegistry, $request, $this->session) extends WebController {
            public bool $actionCalled = false;

            #[Override]
            public function init(): void
            {
                // Intentionally does not call parent::init() to verify constructor initialization.
            }

            public function setClassName(string $className): void
            {
                // Anonymous classes have NUL bytes in their names, so the auto-derived
                // className would break file_exists() on PHP >= 8.6.
                $this->className = $className;
            }

            public function setView(?View $view): void
            {
                $this->view = $view;
            }

            public function openAction(): Response
            {
                $this->actionCalled = true;

                return new Response('ok');
            }

            public function renderAction(): void
            {
                $this->actionCalled = true;
            }

            public function rotateAndRenderAction(): void
            {
                $this->actionCalled = true;
                $this->csrfTokenManager->rotateToken();
            }

            public function invalidateAndRenderAction(): void
            {
                $this->actionCalled = true;
                $this->session->invalidate();
            }

            #[RequirePost]
            public function protectedAction(): Response
            {
                $this->actionCalled = true;

                return new Response('deleted');
            }
        };

        $controller->setClassName('Fake');
        $controller->setView($view);
        $controller->layout = $layout;

        return $controller;
    }

    public function testRequirePostRejectsGetBeforeExecutingAction(): void
    {
        $controller = $this->createController(Request::create('/protected', 'GET'));

        try {
            $controller->handleAction('protectedAction', []);
            $this->fail('Expected ForbiddenException for GET on #[RequirePost] action.');
        } catch (ForbiddenException) {
            $this->assertFalse($controller->actionCalled);
            $this->assertNull($this->session->get(CsrfTokenManager::SESSION_KEY));
        }
    }

    public function testRequirePostAllowsValidPostWithBodyToken(): void
    {
        $token = $this->csrfTokenManager->getToken();
        $request = Request::create('/protected', 'POST', [CsrfTokenManager::FIELD_NAME => $token]);
        $controller = $this->createController($request);

        $response = $controller->handleAction('protectedAction', []);

        $this->assertTrue($controller->actionCalled);
        $this->assertSame('deleted', $response->getContent());
    }

    public function testRequirePostAllowsValidPostWithHeaderToken(): void
    {
        $token = $this->csrfTokenManager->getToken();
        $request = Request::create('/protected', 'POST');
        $request->headers->set(CsrfTokenManager::HEADER_NAME, $token);
        $controller = $this->createController($request);

        $response = $controller->handleAction('protectedAction', []);

        $this->assertTrue($controller->actionCalled);
        $this->assertSame('deleted', $response->getContent());
    }

    public function testPostWithoutTokenIsRejectedAndDoesNotGenerateSessionToken(): void
    {
        $controller = $this->createController(Request::create('/open', 'POST'));

        try {
            $controller->handleAction('openAction', []);
            $this->fail('Expected ForbiddenException for POST without CSRF token.');
        } catch (ForbiddenException) {
            $this->assertFalse($controller->actionCalled);
            $this->assertNull($this->session->get(CsrfTokenManager::SESSION_KEY));
        }
    }

    public function testPostWithArrayTokenIsRejectedWithForbiddenException(): void
    {
        $token = $this->csrfTokenManager->getToken();
        $request = Request::create('/open', 'POST', [CsrfTokenManager::FIELD_NAME => [$token]]);
        $controller = $this->createController($request);

        try {
            $controller->handleAction('openAction', []);
            $this->fail('Expected ForbiddenException for POST with array CSRF token.');
        } catch (ForbiddenException) {
            $this->assertFalse($controller->actionCalled);
        }
    }

    public function testGetOnRegularActionIsAllowed(): void
    {
        $controller = $this->createController(Request::create('/open', 'GET'));

        $response = $controller->handleAction('openAction', []);

        $this->assertTrue($controller->actionCalled);
        $this->assertSame('ok', $response->getContent());
    }

    public function testHandleActionInjectsSessionCsrfTokenIntoViewAndLayout(): void
    {
        $view = $this->createFakeView('view');
        $layout = $this->createFakeView('layout');
        $controller = $this->createController(Request::create('/render', 'GET'), $view, $layout);

        $response = $controller->handleAction('renderAction', []);

        $sessionToken = $this->session->get(CsrfTokenManager::SESSION_KEY);
        $this->assertIsString($sessionToken);
        $this->assertNotSame('', $sessionToken);
        $this->assertSame($sessionToken, $view->csrfToken);
        $this->assertSame($sessionToken, $layout->csrfToken);
        $this->assertSame('layout:' . $sessionToken . '|view:' . $sessionToken, $response->getContent());
    }

    public function testHandleActionRefreshesViewAndLayoutCsrfTokenAfterRotation(): void
    {
        $oldToken = $this->csrfTokenManager->getToken();
        $view = $this->createFakeView('view');
        $layout = $this->createFakeView('layout');
        $request = Request::create('/rotate', 'POST', [CsrfTokenManager::FIELD_NAME => $oldToken]);
        $controller = $this->createController($request, $view, $layout);

        $response = $controller->handleAction('rotateAndRenderAction', []);

        $newToken = $this->session->get(CsrfTokenManager::SESSION_KEY);
        $this->assertIsString($newToken);
        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame($newToken, $view->csrfToken);
        $this->assertSame($newToken, $layout->csrfToken);
        $this->assertSame('layout:' . $newToken . '|view:' . $newToken, $response->getContent());
    }

    public function testHandleActionRefreshesViewAndLayoutCsrfTokenAfterSessionInvalidate(): void
    {
        $oldToken = $this->csrfTokenManager->getToken();
        $view = $this->createFakeView('view');
        $layout = $this->createFakeView('layout');
        $request = Request::create('/invalidate', 'POST', [CsrfTokenManager::FIELD_NAME => $oldToken]);
        $controller = $this->createController($request, $view, $layout);

        $response = $controller->handleAction('invalidateAndRenderAction', []);

        $newToken = $this->session->get(CsrfTokenManager::SESSION_KEY);
        $this->assertIsString($newToken);
        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame($newToken, $view->csrfToken);
        $this->assertSame($newToken, $layout->csrfToken);
        $this->assertSame('layout:' . $newToken . '|view:' . $newToken, $response->getContent());
    }
}
