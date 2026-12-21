<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use DateTime;
use JasonGrimes\Paginator;
use PHPCensor\Model\Build;
use PHPCensor\Model\Project;
use PHPCensor\Model\User;
use PHPCensor\Store\EnvironmentStore;
use PHPCensor\View;
use PHPUnit\Framework\TestCase;

use function define;
use function defined;

/**
 * @internal
 */
class ViewCsrfTest extends TestCase
{
    public function testLayoutRendersCsrfMetaTag(): void
    {
        if (!defined('REALTIME_UI')) {
            define('REALTIME_UI', false);
        }

        $user = $this->createStub(User::class);
        $user->method('getName')->willReturn('Admin');
        $user->method('getEmail')->willReturn('admin@example.com');
        $user->method('getIsAdmin')->willReturn(true);

        $view = new View('layout');
        $view->title = 'PHP Censor';
        $view->subtitle = '';
        $view->version = '2.0.0';
        $view->content = '<p>Body</p>';
        $view->skin = 'black';
        $view->isLoginDisabled = false;
        $view->groups = [];
        $view->archivedProjects = [];
        $view->user = $user;
        $view->csrfToken = 'tok"en<1>&';

        $rendered = $view->render();

        $this->assertStringContainsString(
            '<meta name="csrf-token" content="tok&quot;en&lt;1&gt;&amp;">',
            $rendered
        );
    }

    public function testLayoutSessionRendersCsrfMetaTag(): void
    {
        $view = new View('layoutSession');
        $view->content = '<p>Login</p>';
        $view->csrfToken = 'session-csrf-token';

        $rendered = $view->render();

        $this->assertStringContainsString(
            '<meta name="csrf-token" content="session-csrf-token">',
            $rendered
        );
    }

    public function testForgotPasswordViewRendersCsrfField(): void
    {
        $view = new View('Session/forgotPassword');
        $view->csrfToken = 'forgot-csrf-token';

        $rendered = $view->render();

        $this->assertStringContainsString('method="POST"', $rendered);
        $this->assertStringContainsString(
            '<input type="hidden" name="_csrf" value="forgot-csrf-token">',
            $rendered
        );
    }

    public function testResetPasswordViewRendersCsrfField(): void
    {
        $view = new View('Session/resetPassword');
        $view->id = 42;
        $view->key = 'reset-key-123';
        $view->csrfToken = 'reset-csrf-token';

        $rendered = $view->render();

        $this->assertStringContainsString('action="' . APP_URL . 'session/reset-password/42/reset-key-123" method="POST"', $rendered);
        $this->assertStringContainsString(
            '<input type="hidden" name="_csrf" value="reset-csrf-token">',
            $rendered
        );
    }

    public function testProjectViewRendersClonePostFormWithCsrfAndDeleteHandlers(): void
    {
        $project = $this->createStub(Project::class);
        $project->method('getId')->willReturn(7);
        $project->method('getArchived')->willReturn(false);
        $project->method('getAllowPublicStatus')->willReturn(false);
        $project->method('getType')->willReturn(Project::TYPE_LOCAL);
        $project->method('hasSshPrivateKey')->willReturn(false);

        $user = $this->createStub(User::class);
        $user->method('getIsAdmin')->willReturn(true);

        $view = new View('Project/view');
        $view->project = $project;
        $view->user = $user;
        $view->environment = '';
        $view->branch = '';
        $view->environments = [];
        $view->branches = [];
        $view->builds = '';
        $view->total = 0;
        $view->paginator = new Paginator(0, 10, 1, '?page=(:num)');
        $view->perPage = 10;
        $view->page = 1;
        $view->csrfToken = 'clone-csrf-token';

        $rendered = $view->render();

        $this->assertStringContainsString(
            '<form method="POST" action="' . APP_URL . 'project/clone/7" style="display: inline-block;">',
            $rendered
        );
        $this->assertStringContainsString(
            '<input type="hidden" name="_csrf" value="clone-csrf-token">',
            $rendered
        );
        $this->assertStringContainsString('<button type="submit" class="btn btn-default">', $rendered);
        $this->assertStringNotContainsString('href="' . APP_URL . 'project/clone/7"', $rendered);
        $this->assertStringContainsString('confirmDelete(', $rendered);
    }

    public function testUserIndexViewRemovesDataCsrfAndUsesUnifiedConfirmDelete(): void
    {
        $admin = $this->createStub(User::class);
        $admin->method('getId')->willReturn(1);
        $admin->method('getIsAdmin')->willReturn(true);
        $admin->method('getEmail')->willReturn('admin@example.com');
        $admin->method('getName')->willReturn('Admin');
        $admin->method('getProviderKey')->willReturn('internal');

        $view = new View('User/index');
        $view->currentUser = $admin;
        $view->users = ['items' => [$admin]];
        $view->ssoLabels = [];
        $view->ssoLastLogins = [];

        $rendered = $view->render();

        $this->assertStringContainsString('href="' . APP_URL . 'user/delete/1"', $rendered);
        $this->assertStringNotContainsString('data-csrf', $rendered);
        $this->assertStringContainsString('confirmDelete(e.currentTarget.href)', $rendered);
        $this->assertStringNotContainsString('_csrf:', $rendered);
    }

    public function testGroupAndSecretAndAjaxBuildsViewsUseUnifiedConfirmDelete(): void
    {
        $admin = $this->createStub(User::class);
        $admin->method('getIsAdmin')->willReturn(true);

        $groupView = new View('Group/index');
        $groupView->user = $admin;
        $groupView->groups = [['id' => 3, 'title' => 'Default', 'projects' => []]];
        $groupHtml = $groupView->render();

        $this->assertStringContainsString('href="' . APP_URL . 'group/delete/3"', $groupHtml);
        $this->assertStringContainsString('confirmDelete(e.currentTarget.href)', $groupHtml);

        $secretView = new View('Secret/index');
        $secretView->user = $admin;
        $secretView->secrets = [['id' => 5, 'name' => 'API_KEY']];
        $secretHtml = $secretView->render();

        $this->assertStringContainsString('href="' . APP_URL . 'secret/delete/5"', $secretHtml);
        $this->assertStringContainsString('confirmDelete(e.currentTarget.href)', $secretHtml);

        $build = $this->createStub(Build::class);
        $build->method('getId')->willReturn(11);
        $build->method('getStatus')->willReturn(Build::STATUS_SUCCESS);
        $build->method('getCreateDate')->willReturn(new DateTime('2026-01-01 00:00:00'));
        $build->method('getSourceHumanize')->willReturn('Manual');
        $build->method('getCommitId')->willReturn('');
        $build->method('getSource')->willReturn(Build::SOURCE_MANUAL_WEB);
        $build->method('getBranchLink')->willReturn('#');
        $build->method('getBranch')->willReturn('main');
        $build->method('getExtra')->willReturn(null);
        $build->method('getTag')->willReturn(null);
        $build->method('getEnvironmentId')->willReturn(null);
        $build->method('getDuration')->willReturn(1);
        $build->method('getErrorsTrend')->willReturn(['trend' => 0, 'delta' => 0]);
        $build->method('getErrorsTotal')->willReturn(0);
        $build->method('getErrorsNew')->willReturn(0);
        $build->method('getTestCoverageTrend')->willReturn(['trend' => 0, 'delta' => 0]);
        $build->method('getTestCoverage')->willReturn('0.00');

        $ajaxBuildsView = new View('Project/ajax-builds');
        $ajaxBuildsView->user = $admin;
        $ajaxBuildsView->builds = [$build];
        $ajaxBuildsView->environmentStore = $this->createStub(EnvironmentStore::class);
        $ajaxBuildsHtml = $ajaxBuildsView->render();

        $this->assertStringContainsString('href="' . APP_URL . 'build/delete/11"', $ajaxBuildsHtml);
        $this->assertStringContainsString('confirmDelete(e.currentTarget.href)', $ajaxBuildsHtml);
    }
}
