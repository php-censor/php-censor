<?php

declare(strict_types=1);

namespace PHPCensor\Controller;

use DateTime;
use Override;
use PHPCensor\Common\Exception\RuntimeException;
use PHPCensor\Exception\HttpException;
use PHPCensor\Exception\HttpException\ForbiddenException;
use PHPCensor\Exception\HttpException\NotFoundException;
use PHPCensor\Form;
use PHPCensor\Form\Element\Csrf;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Service\UserService;
use PHPCensor\Store\UserIdentityStore;
use PHPCensor\Store\UserStore;
use PHPCensor\View;
use PHPCensor\WebController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

use function array_merge;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class UserController extends WebController
{
    public string $layoutName = 'layout';

    protected UserStore $userStore;

    protected UserService $userService;

    protected Service $authentication;

    /**
     * Initialise the controller, set up stores and services.
     */
    #[Override]
    public function init(): void
    {
        parent::init();

        $this->userStore = $this->storeRegistry->get('User');
        $this->userService = new UserService($this->storeRegistry, $this->userStore);
        $this->authentication = new Service($this->configuration, $this->storeRegistry);
    }

    /**
     * View user list.
     */
    public function index(): string
    {
        $users = $this->userStore->getWhere([], 1000, 0, ['email' => 'ASC']);
        $this->view->currentUser = $this->getUser();
        $this->view->users = $users;

        // Sign-in method of each account (administrators only): label of the redirect (OpenID Connect) provider, if any.
        $ssoLabels = [];
        foreach ($this->authentication->getRedirectProviders() as $key => $provider) {
            $ssoLabels[(string) $key] = $provider->getLabel();
        }
        $this->view->ssoLabels = $ssoLabels;
        $this->view->ssoLastLogins = $this->getUser()->getIsAdmin() ? $this->ssoLastLogins() : [];

        $this->layout->title = Lang::get('manage_users');

        return $this->view->render();
    }

    /**
     * @return array<int, DateTime|null>
     */
    protected function ssoLastLogins(): array
    {
        /** @var UserIdentityStore $identities */
        $identities = $this->storeRegistry->get('UserIdentity');

        return $identities->getLastLoginDatesByUser();
    }

    /**
     * Allows the user to edit their profile.
     *
     * @throws RuntimeException
     * @throws HttpException
     */
    public function profile(): string
    {
        /** @var User $user */
        $user = $this->getUser();
        $locked = $this->authentication->isPasswordLocked($user);
        // While an OpenID Connect provider is configured, a user must not pick an email that a first SSO sign-in would
        // then match: only admins change emails (here or in /user/edit).
        $emailLocked = $locked || (!$user->getIsAdmin() && $this->authentication->hasRedirectProviderConfigured());

        $csrf = new Csrf($this->session, 'profile_form');
        // Read from the request body only; all() because InputBag::get() rejects arrays.
        $csrf->setValue($this->request->request->all()['profile_form'] ?? null);

        if ('POST' === $this->request->getMethod() && !$csrf->validate()) {
            $this->view->error = Lang::get('form_token_invalid');
        } elseif ('POST' === $this->request->getMethod()) {
            $name = $this->getParam('name', null);
            $email = $emailLocked ? (string) $user->getEmail() : $this->getParam('email', null);
            $password = $locked ? null : $this->getParam('password', null);

            $language = $this->getParam('language', null);
            if (!$language) {
                $language = null;
            }

            $perPage = (int) $this->getParam('per_page', null);
            if (!$perPage) {
                $perPage = null;
            }

            $user = $this->userService->updateUser($user, $name, $email, $password, null, $language, $perPage);

            $this->view->updated = 1;
        }

        $this->layout->title = $user->getName();
        $this->layout->subtitle = Lang::get('edit_profile');

        $form = new Form();

        $form->setAction(APP_URL . 'user/profile');
        $form->setMethod('POST');

        $form->addField(new Csrf($this->session, 'profile_form'));

        $name = new Form\Element\Text('name');
        $name->setClass('form-control');
        $name->setContainerClass('form-group');
        $name->setLabel(Lang::get('name'));
        $name->setRequired(true);
        $name->setValue($user->getName());
        $form->addField($name);

        if (!$emailLocked) {
            $email = new Form\Element\Email('email');
            $email->setClass('form-control');
            $email->setContainerClass('form-group');
            $email->setLabel(Lang::get('email_address'));
            $email->setRequired(true);
            $email->setValue($user->getEmail());
            $form->addField($email);
        }

        if (!$locked) {
            $password = new Form\Element\Password('password');
            $password->setClass('form-control');
            $password->setContainerClass('form-group');
            $password->setLabel(Lang::get('password_change'));
            $password->setRequired(false);
            $password->setValue(null);
            $form->addField($password);
        }

        $language = new Form\Element\Select('language');
        $language->setClass('form-control');
        $language->setContainerClass('form-group');
        $language->setLabel(Lang::get('language'));
        $language->setRequired(true);
        $language->setOptions(
            array_merge(
                ['' => Lang::get('default') . ' (' . $this->configuration->get('php-censor.language') . ')'],
                Lang::getLanguageOptions()
            )
        );
        $language->setValue($user->getLanguage());
        $form->addField($language);

        $perPage = new Form\Element\Select('per_page');
        $perPage->setClass('form-control');
        $perPage->setContainerClass('form-group');
        $perPage->setLabel(Lang::get('per_page'));
        $perPage->setRequired(true);
        $perPage->setOptions([
            '' => Lang::get('default') . ' (' . $this->configuration->get('php-censor.per_page') . ')',
            10 => 10,
            25 => 25,
            50 => 50,
            100 => 100,
        ]);
        $perPage->setValue($user->getPerPage());
        $form->addField($perPage);

        $submit = new Form\Element\Submit();
        $submit->setClass('btn btn-success');
        $submit->setValue(Lang::get('save'));
        $form->addField($submit);

        $this->view->form = $form;

        return $this->view->render();
    }

    /**
     * Add a user - handles both form and processing.
     *
     * @throws HttpException
     */
    public function add(): Response|string
    {
        $this->requireAdmin();

        $this->layout->title = Lang::get('add_user');

        $method = $this->request->getMethod();

        if ('POST' === $method) {
            $values = $this->request->request->all();
        } else {
            $values = [];
        }

        $form = $this->userForm($values);

        if ('POST' !== $method || ('POST' === $method && !$form->validate())) {
            $view = new View('User/edit');
            $view->type = 'add';
            $view->user = null;
            $view->form = $form;

            return $view->render();
        }

        $name = $this->getParam('name', null);
        $email = $this->getParam('email', null);
        $password = $this->getParam('password', null);
        $isAdmin = (bool) $this->getParam('is_admin', 0);

        $this->userService->createUser(
            $name,
            $email,
            'internal',
            ['type' => 'internal'],
            $password,
            $isAdmin
        );

        return new RedirectResponse(APP_URL . 'user');
    }

    /**
     * Edit a user - handles both form and processing.
     *
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws RuntimeException
     * @throws HttpException
     */
    public function edit(int $userId): Response|string
    {
        $currentUser = $this->getUser();

        $method = $this->request->getMethod();

        /** @var User|null $user */
        $user = $this->userStore->getById($userId);

        if (!$currentUser->getIsAdmin() && $currentUser !== $user) {
            throw new ForbiddenException('You do not have permission to do that.');
        }

        if (empty($user)) {
            throw new NotFoundException(Lang::get('user_n_not_found', $userId));
        }

        $this->layout->title = $user->getName();
        $this->layout->subtitle = Lang::get('edit_user');

        $locked = $this->authentication->isPasswordLocked($user);
        $values = array_merge($user->getDataArray(), $this->request->request->all());
        $form = $this->userForm($values, 'edit/' . $userId, $locked);

        if ('POST' !== $method || ('POST' === $method && !$form->validate())) {
            $view = new View('User/edit');
            $view->type = 'edit';
            $view->user = $user;
            $view->form = $form;

            return $view->render();
        }

        $name = $this->getParam('name', null);
        $email = $this->getParam('email', null);
        $password = $locked ? null : $this->getParam('password', null);

        // Only admins can promote/demote users.
        $isAdmin = $user->getIsAdmin();
        if ($currentUser->getIsAdmin()) {
            $isAdmin = (bool) $this->getParam('is_admin', 0);
        }

        // This form has no language or "per page" field: keep the user's own preferences.
        $this->userService->updateUser(
            $user,
            $name,
            $email,
            $password,
            $isAdmin,
            $user->getLanguage(),
            $user->getPerPage(),
        );

        return new RedirectResponse(APP_URL . 'user');
    }

    /**
     * Create user add / edit form.
     *
     * @throws RuntimeException
     * @throws HttpException
     */
    protected function userForm(array $values, string $type = 'add', bool $passwordLocked = false): Form
    {
        $currentUser = $this->getUser();

        $form = new Form();

        $form->setMethod('POST');
        $form->setAction(APP_URL . 'user/' . $type);

        $form->addField(new Csrf($this->session, 'user_form'));

        $field = new Form\Element\Email('email');
        $field->setRequired(true);
        $field->setLabel(Lang::get('email_address'));
        $field->setClass('form-control');
        $field->setContainerClass('form-group');
        $form->addField($field);

        $field = new Form\Element\Text('name');
        $field->setRequired(true);
        $field->setLabel(Lang::get('name'));
        $field->setClass('form-control');
        $field->setContainerClass('form-group');
        $form->addField($field);

        if (!$passwordLocked) {
            $field = new Form\Element\Password('password');

            if ('add' === $type) {
                $field->setRequired(true);
                $field->setLabel(Lang::get('password'));
            } else {
                $field->setRequired(false);
                $field->setLabel(Lang::get('password_change'));
            }

            $field->setClass('form-control');
            $field->setContainerClass('form-group');
            $form->addField($field);
        }

        if ($currentUser->getIsAdmin()) {
            $field = new Form\Element\Checkbox('is_admin');
            $field->setRequired(false);
            $field->setCheckedValue(1);
            $field->setLabel(Lang::get('is_user_admin'));
            $field->setContainerClass('form-group');
            $form->addField($field);
        }

        $field = new Form\Element\Submit();
        $field->setValue(Lang::get('save_user'));
        $field->setClass('btn-success');
        $form->addField($field);

        $form->setValues($values);

        return $form;
    }

    /**
     * Delete a user.
     *
     * @throws NotFoundException
     * @throws HttpException
     */
    public function delete(int $userId): Response
    {
        $this->requireAdmin();

        $user = $this->userStore->getById($userId);

        if (empty($user)) {
            throw new NotFoundException(Lang::get('user_n_not_found', $userId));
        }

        $this->userService->deleteUser($user);

        return new RedirectResponse(APP_URL . 'user');
    }
}
