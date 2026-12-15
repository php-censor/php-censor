<?php

declare(strict_types=1);

namespace PHPCensor;

use Override;
use PHPCensor\Common\Application\ConfigurationInterface;
use PHPCensor\Exception\HttpException;
use PHPCensor\Exception\HttpException\ForbiddenException;
use PHPCensor\Model\User;
use PHPCensor\Security\CsrfTokenManager;
use PHPCensor\Security\RequirePost;
use PHPCensor\Store\UserStore;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;

use function array_pop;
use function explode;
use function file_get_contents;
use function is_string;
use function method_exists;
use function substr;
use function trim;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
abstract class WebController extends Controller
{
    protected string $className;

    protected ?View $view = null;

    protected CsrfTokenManager $csrfTokenManager;

    public string $layoutName = '';

    public ?View $layout = null;

    public function __construct(
        ConfigurationInterface $configuration,
        StoreRegistry $storeRegistry,
        Request $request,
        Session $session,
    ) {
        parent::__construct($configuration, $storeRegistry, $request, $session);

        $this->csrfTokenManager = new CsrfTokenManager($this->session);

        $class = explode('\\', static::class);
        $this->className = substr(array_pop($class), 0, -10);
    }

    #[Override]
    public function init(): void
    {
        if (!empty($this->layoutName)) {
            $this->layout = new View($this->layoutName);

            $this->layout->title = 'PHP Censor';
            $this->layout->breadcrumb = [];

            $version = trim(file_get_contents(ROOT_DIR . 'VERSION.md'));
            $version = !empty($version) ? $version : '0.0.0 (UNKNOWN)';

            $this->layout->version = $version;
            $this->layout->isLoginDisabled = (bool) $this->configuration->get('php-censor.security.disable_auth', false);

            $this->layout->globalError = $this->session->get('global_error');
            $this->session->remove('global_error');

            $groups = [];
            $groupStore = $this->storeRegistry->get('ProjectGroup');
            $groupList = $groupStore->getWhere([], 100, 0, ['title' => 'ASC']);

            foreach ($groupList['items'] as $group) {
                $thisGroup = ['title' => $group->getTitle()];
                $projects = $this->storeRegistry->get('Project')->getByGroupId($group->getId(), false);
                $thisGroup['projects'] = $projects['items'];
                $groups[] = $thisGroup;
            }

            $archivedProjects = $this->storeRegistry->get('Project')->getAll('read');
            $this->layout->archivedProjects = $archivedProjects['items'];
            $this->layout->groups = $groups;
            $this->layout->user = $this->getUser();
        }
    }

    /**
     * Handle the incoming request.
     *
     * @throws Common\Exception\RuntimeException
     * @throws HttpException
     */
    #[Override]
    public function handleAction(string $action, array $actionParams): Response
    {
        if (
            method_exists($this, $action)
            && [] !== new ReflectionMethod($this, $action)->getAttributes(RequirePost::class)
            && 'POST' !== $this->request->getMethod()
        ) {
            throw new ForbiddenException('You do not have permission to do that.');
        }

        if ('POST' === $this->request->getMethod() && !$this->csrfTokenManager->validateRequest($this->request)) {
            throw new ForbiddenException('You do not have permission to do that.');
        }

        if (View::exists($this->className . '/' . $action)) {
            $this->view = new View($this->className . '/' . $action);
            $this->view->csrfToken = $this->csrfTokenManager->getToken();
        }

        $result = parent::handleAction($action, $actionParams);

        if ($result instanceof Response) {
            return $result;
        }

        $content = '';
        if (is_string($result)) {
            $content = $result;
        } elseif ($this->view) {
            $this->view->csrfToken = $this->csrfTokenManager->getToken();
            $content = $this->view->render();
        }

        $response = new Response();
        if ($this->layout) {
            $this->layout->csrfToken = $this->csrfTokenManager->getToken();
            $this->layout->content = $content;

            $response->setContent($this->layout->render());
        } else {
            $response->setContent($content);
        }

        return $response;
    }

    /**
     * Require that the currently logged in user is an administrator.
     *
     * @throws HttpException
     */
    protected function requireAdmin(): void
    {
        if (!$this->currentUserIsAdmin()) {
            throw new ForbiddenException('You do not have permission to do that.');
        }
    }

    /**
     * Check if the currently logged in user is an administrator.
     *
     * @throws HttpException
     */
    protected function currentUserIsAdmin(): bool
    {
        $user = $this->getUser();
        if (!$user) {
            return false;
        }

        return $this->getUser()->getIsAdmin();
    }

    /**
     * @throws Common\Exception\RuntimeException
     * @throws HttpException
     */
    protected function getUser(): ?User
    {
        $sessionUserId = $this->session->get('php-censor-user-id');
        if (empty($sessionUserId)) {
            return null;
        }

        /** @var UserStore $userStore */
        $userStore = $this->storeRegistry->get('User');

        return $userStore->getById((int) $sessionUserId);
    }
}
