<?php

declare(strict_types=1);

namespace PHPCensor\Controller;

use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Override;
use PHPCensor\Common\Exception\InvalidArgumentException;
use PHPCensor\Exception\HttpException;
use PHPCensor\Form;
use PHPCensor\Form\Element\Checkbox;
use PHPCensor\Form\Element\Csrf;
use PHPCensor\Form\Element\Password;
use PHPCensor\Form\Element\Submit;
use PHPCensor\Form\Element\Text;
use PHPCensor\Helper\Email;
use PHPCensor\Helper\Lang;
use PHPCensor\Model\User;
use PHPCensor\Security\Authentication\LoginThrottle;
use PHPCensor\Security\Authentication\Openid\AccessDeniedException;
use PHPCensor\Security\Authentication\Openid\OpenidException;
use PHPCensor\Security\Authentication\Service;
use PHPCensor\Store\UserStore;
use PHPCensor\WebController;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function date;
use function md5;
use function password_hash;
use function random_bytes;
use function sprintf;
use function time;

/**
 * @author Dan Cryer <dan@block8.co.uk>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class SessionController extends WebController
{
    public string $layoutName = 'layoutSession';

    protected UserStore $userStore;

    protected Service $authentication;

    protected ?LoggerInterface $logger = null;

    protected ?LoginThrottle $loginThrottle = null;

    /**
     * Initialise the controller, set up stores and services.
     */
    #[Override]
    public function init(): void
    {
        parent::init();

        $this->userStore = $this->storeRegistry->get('User');
        $this->authentication = new Service($this->configuration, $this->storeRegistry);
    }

    protected function loginForm(array $values): Form
    {
        $form = new Form();
        $form->setMethod('POST');
        $form->setAction(APP_URL . 'session/login');

        $form->addField(new Csrf($this->csrfTokenManager));

        $email = new Text('email');
        $email->setLabel(Lang::get('login'));
        $email->setRequired(true);
        $email->setContainerClass('form-group');
        $email->setClass('form-control');
        $form->addField($email);

        $pwd = new Password('password');
        $pwd->setLabel(Lang::get('password'));
        $pwd->setRequired(true);
        $pwd->setContainerClass('form-group');
        $pwd->setClass('form-control');
        $form->addField($pwd);

        $remember = Checkbox::create('remember_me', Lang::get('remember_me'), false);
        $remember->setContainerClass('form-group');
        $remember->setCheckedValue(1);
        $remember->setValue(0);
        $form->addField($remember);

        $pwd = new Submit();
        $pwd->setValue(Lang::get('log_in'));
        $pwd->setClass('btn-success');
        $form->addField($pwd);

        $form->setValues($values);

        return $form;
    }

    /**
     * Handles user login (form and processing).
     *
     * @throws HttpException
     * @throws InvalidArgumentException
     */
    public function login(): Response|string
    {
        $loginError = $this->session->get('php-censor-login-error');
        $this->session->remove('php-censor-login-error');

        $rememberKey = $this->request->cookies->get('remember_key');
        if (!empty($rememberKey)) {
            $user = $this->userStore->getByRememberKey($rememberKey);
            // A password-locked account (OpenID Connect) must sign in through its provider, never with a remember-me cookie.
            if ($user && !$this->authentication->isPasswordLocked($user)) {
                $this->logUserIn($user);

                return new RedirectResponse($this->getLoginRedirect());
            }
        }

        $method = $this->request->getMethod();

        if ('POST' === $method) {
            $values = $this->request->request->all();
        } else {
            $values = [];
        }

        $form = $this->loginForm($values);

        $isLoginFailure = false;

        if ('POST' === $this->request->getMethod()) {
            $email = $this->getParam('email');
            $password = $this->getParam('password', '');
            $rememberMe = (bool) $this->getParam('remember_me', 0);
            $isLoginFailure = true;
            $clientIp = $this->request->getClientIp();
            $isThrottled = $this->loginThrottle()->isBlocked((string) $email, $clientIp);

            $user = $this->userStore->getByEmailOrName($email);
            $providers = $this->authentication->getLoginPasswordProviders();

            if ($isThrottled) {
                $user = null;
            } elseif (null !== $user) {
                // Delegate password verification to the user provider, if found
                $key = $user->getProviderKey();
                $isLoginFailure = !isset($providers[$key]) || !$providers[$key]->verifyPassword($user, $password);
            } else {
                // Ask each provider to provision the user
                foreach ($providers as $provider) {
                    $user = $provider->provisionUser($email);
                    if ($user && $provider->verifyPassword($user, $password)) {
                        $this->userStore->save($user);
                        $isLoginFailure = false;

                        break;
                    }
                    if ($user && null !== $user->getId()) {
                        // A failed login must never leave a provisioned row behind (it would squat the email).
                        $this->userStore->delete($user);
                    }
                }
            }

            if ($isLoginFailure && !$isThrottled) {
                $this->loginThrottle()->recordFailure((string) $email, $clientIp);
            }

            if (!$isLoginFailure) {
                $this->loginThrottle()->reset((string) $email, $clientIp);
                $this->logUserIn($user);

                $response = new RedirectResponse($this->getLoginRedirect());
                if ($rememberMe) {
                    $rememberKey = md5(random_bytes(64));

                    $user->setRememberKey($rememberKey);
                    $this->userStore->save($user);

                    $response->headers->setCookie(new Cookie(
                        'remember_key',
                        $rememberKey,
                        time() + 60 * 60 * 24 * 30,
                        '/',
                        null,
                        false,
                        true
                    ));
                }

                return $response;
            }
        }

        $this->view->form = $form->render();
        $this->view->failed = $isLoginFailure;

        $this->view->loginError = $loginError;

        $openidProviders = [];
        foreach ($this->authentication->getRedirectProviders() as $key => $provider) {
            $openidProviders[$key] = $provider->getLabel();
        }
        $this->view->openidProviders = $openidProviders;

        return $this->view->render();
    }

    /**
     * Starts the sign-in through a redirect provider (OpenID Connect): redirects the browser to the identity provider.
     */
    public function openidLogin(string|int $providerKey = ''): Response
    {
        // The router casts numeric path segments to int: such a key is simply not a configured provider.
        $providerKey = (string) $providerKey;
        $provider = $this->authentication->getRedirectProviders()[$providerKey] ?? null;
        if (null === $provider) {
            return $this->redirectToLogin();
        }

        try {
            $url = $provider->getAuthorizationUrl($this->getOpenidRedirectUri($providerKey), $this->session);

            return new RedirectResponse($url);
        } catch (Throwable $e) {
            // The provider does not log these failures (e.g. discovery down); no tokens, codes, secrets or emails are logged.
            $this->logger()->error(sprintf(
                'OpenID Connect provider "%s": unable to start sign-in (%s).',
                $providerKey,
                $e instanceof OpenidException ? $e->getMessage() : $e::class
            ));

            return $this->redirectToLogin(Lang::get('openid_error_generic', $provider->getLabel()));
        }
    }

    /**
     * Completes the sign-in from the identity provider's callback. Failures are already logged by the provider.
     */
    public function openidCallback(string|int $providerKey = ''): Response
    {
        // The router casts numeric path segments to int: such a key is simply not a configured provider.
        $providerKey = (string) $providerKey;
        $provider = $this->authentication->getRedirectProviders()[$providerKey] ?? null;
        if (null === $provider) {
            return $this->redirectToLogin();
        }

        try {
            $user = $provider->handleCallback(
                $this->request,
                $this->getOpenidRedirectUri($providerKey),
                $this->session
            );

            $this->logUserIn($user);

            return new RedirectResponse($this->getLoginRedirect());
        } catch (AccessDeniedException $e) {
            return $this->redirectToLogin(Lang::get($e->getLangKey()));
        } catch (Throwable) {
            return $this->redirectToLogin(Lang::get('openid_error_generic', $provider->getLabel()));
        }
    }

    private function getOpenidRedirectUri(string $providerKey): string
    {
        return APP_URL . 'session/openid-callback/' . $providerKey;
    }

    private function redirectToLogin(?string $error = null): RedirectResponse
    {
        if (null !== $error) {
            $this->session->set('php-censor-login-error', $error);
        }

        return new RedirectResponse(APP_URL . 'session/login');
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= new Logger('openid', [new ErrorLogHandler()]);
    }

    private function loginThrottle(): LoginThrottle
    {
        return $this->loginThrottle ??= new LoginThrottle(
            new FilesystemAdapter('login-throttle', 0, RUNTIME_DIR . 'cache'),
            (int) $this->configuration->get(
                'php-censor.security.login_throttle.max_attempts',
                LoginThrottle::DEFAULT_MAX_ATTEMPTS
            ),
            (int) $this->configuration->get('php-censor.security.login_throttle.window', LoginThrottle::DEFAULT_WINDOW)
        );
    }

    /**
     * Handles user logout.
     */
    public function logout(): Response
    {
        // Empty the session and give it a new id.
        $this->session->invalidate();

        $response = new RedirectResponse(APP_URL);
        $response->headers->setCookie(new Cookie(
            'remember_key',
            '',
            time() - 1,
            null,
            null,
            false,
            true
        ));

        return $response;
    }

    /**
     * Allows the user to request a password reset email.
     *
     * @throws HttpException
     */
    public function forgotPassword(): string
    {
        if ('POST' === $this->request->getMethod()) {
            $email = $this->getParam('email', null);
            $user = $this->userStore->getByEmail($email);

            if (empty($user)) {
                $this->view->error = Lang::get('reset_no_user_exists');

                return $this->view->render();
            }

            if ($this->authentication->isPasswordLocked($user)) {
                $this->view->error = Lang::get('reset_openid_account');

                return $this->view->render();
            }

            $key = md5(date('Y-m-d') . $user->getHash());
            $message = Lang::get('reset_email_body', $user->getName(), APP_URL, $user->getId(), $key);

            $email = new Email($this->configuration);
            $email->setEmailTo($user->getEmail(), $user->getName());
            $email->setSubject(Lang::get('reset_email_title', $user->getName()));
            $email->setBody($message);
            $email->send();

            $this->view->emailed = true;
        }

        return $this->view->render();
    }

    /**
     * Allows the user to change their password after a password reset email.
     *
     * @throws HttpException
     * @throws InvalidArgumentException
     */
    public function resetPassword(int $userId, string $key): Response|string
    {
        $user = $this->userStore->getById($userId);

        if (
            empty($user)
            || $this->authentication->isPasswordLocked($user)
            || $key !== md5(date('Y-m-d') . $user->getHash())
        ) {
            $this->view->error = Lang::get('reset_invalid');

            return $this->view->render();
        }

        if ('POST' === $this->request->getMethod()) {
            $hash = password_hash((string) $this->getParam('password'), \PASSWORD_DEFAULT);
            $user->setHash($hash);

            $this->userStore->save($user);

            $this->logUserIn($user);

            return new RedirectResponse(APP_URL);
        }

        $this->view->id = $userId;
        $this->view->key = $key;

        return $this->view->render();
    }

    /**
     * Open the user's session under a new session id, so that an id known before the login (session fixation) is
     * worthless. The session data (e.g. the login redirect) is kept.
     */
    protected function logUserIn(User $user): void
    {
        $this->session->migrate(true);
        $this->csrfTokenManager->rotateToken();
        $this->session->set('php-censor-user-id', $user->getId());
    }

    /**
     * Get the URL the user was trying to go to prior to being asked to log in.
     */
    protected function getLoginRedirect(): string
    {
        $rtn = APP_URL;

        $sessionLoginRedirect = $this->session->get('php-censor-login-redirect');
        if (!empty($sessionLoginRedirect)) {
            $rtn .= $sessionLoginRedirect;

            $this->session->remove('php-censor-login-redirect');
        }

        return $rtn;
    }
}
