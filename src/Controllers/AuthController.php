<?php

namespace App\Controllers;

use App\Monitoring\LoginMonitor;
use App\Services\LoginThrottle;
use App\Services\PasswordResetService;
use App\Services\UserService;
use App\Support\RateLimit\RateLimiter;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Security\CsrfProtection;

class AuthController extends BaseController
{
    private const REGISTER_LIMIT = 10;
    private const REGISTER_WINDOW = 3600;

    public function showLogin()
    {
        $this->renderLogin();
    }

    public function login()
    {
        $email = $this->input('email');
        $password = $this->input('password');

        // Format checks come first and do not touch the database or the throttle.
        $errors = [];
        $emailError = UserService::emailError(strtolower(trim($email)));

        if ($emailError !== null) {
            $errors['email'] = $emailError;
        }

        if ($password === '') {
            $errors['password'] = 'error_password_required';
        }

        if ($errors !== []) {
            http_response_code(422);
            $this->renderLogin($errors, $email);
            return;
        }

        $throttle = $this->make(LoginThrottle::class);
        $attempt = $throttle->hit($email, $this->clientIp());

        if (!$attempt['allowed']) {
            $this->watch(LoginMonitor::EVENT_THROTTLED, $email);
            http_response_code(429);
            header('Retry-After: ' . $attempt['retryAfter']);
            $this->renderLogin(['_form' => 'error_login_throttled'], $email);
            return;
        }

        $users = $this->users();
        $user = $users->attempt($email, $password);

        if ($user === null) {
            $this->watch($users->lastAttemptBlocked() ? LoginMonitor::EVENT_BLOCKED : LoginMonitor::EVENT_FAILED, $email);
            http_response_code(422);
            $this->renderLogin(['_form' => $users->lastAttemptBlocked() ? 'error_account_blocked' : 'error_login_failed'], $email);
            return;
        }

        $throttle->succeed($attempt);
        $this->watch(LoginMonitor::EVENT_SUCCESS, $email);
        $this->signIn($user, 'flash_logged_in', $this->request()->post->string('remember') === '1');
    }

    public function showRegister()
    {
        $this->renderRegister();
    }

    public function register()
    {
        // Every try counts (a robot creating accounts); a person who mistypes a few times is far below the limit.
        if (!$this->make(RateLimiter::class)->hit('auth:register', $this->clientIp(), self::REGISTER_LIMIT, self::REGISTER_WINDOW)) {
            http_response_code(429);
            header('Retry-After: ' . self::REGISTER_WINDOW);
            $this->renderRegister(['_form' => 'error_too_many_requests'], $this->input('name'), $this->input('email'));
            return;
        }

        $result = $this->users()->register($this->request()->post->all());

        if ($result['user'] === null) {
            http_response_code(422);
            $this->renderRegister($result['errors'], $this->input('name'), $this->input('email'));
            return;
        }

        $isAdmin = in_array(UserService::ROLE_ADMIN, $result['user']['roles'], true);

        $this->signIn($result['user'], $isAdmin ? 'flash_registered_admin' : 'flash_registered');
    }

    public function showForgotPassword()
    {
        $this->renderForgot();
    }

    public function sendResetLink()
    {
        $email = $this->input('email');
        $result = $this->make(PasswordResetService::class)->request($email, $this->clientIp());

        if ($result['status'] === 'invalid') {
            http_response_code(422);
            $this->renderForgot(['email' => UserService::emailError(strtolower(trim($email))) ?? 'error_email_invalid'], $email);
            return;
        }

        if ($result['status'] === 'throttled') {
            http_response_code(429);
            header('Retry-After: ' . (int) $result['retryAfter']);
            $this->renderForgot(['_form' => 'error_login_throttled'], $email);
            return;
        }

        // The same answer for known and unknown addresses.
        $this->renderForgot([], '', true);
    }

    public function showResetPassword($token)
    {
        $token = $this->token($token);

        if (!$this->make(PasswordResetService::class)->isValid($token)) {
            http_response_code(410);
            $this->renderReset($token, ['_form' => 'error_reset_link_invalid'], false);
            return;
        }

        $this->renderReset($token);
    }

    public function resetPassword($token)
    {
        $token = $this->token($token);
        $result = $this->make(PasswordResetService::class)->reset($token, $this->input('password'), $this->input('password_confirmation'));

        if (!$result['ok']) {
            http_response_code($result['status']);
            $this->renderReset($token, $result['errors'], $result['status'] !== 410);
            return;
        }

        Flash::add('success', 'flash_password_reset');
        $this->redirect('/login');
    }

    public function logout()
    {
        Auth::logout();
        Flash::add('success', 'flash_logged_out');

        $this->redirect('/');
    }

    private function signIn(array $user, string $flashMessage, bool $remember = false): void
    {
        Auth::login($user, $remember);
        CsrfProtection::regenerateToken();
        Flash::add('success', $flashMessage);

        $isAdmin = in_array(UserService::ROLE_ADMIN, $user['roles'], true);

        $this->redirect($isAdmin ? '/admin' : '/');
    }

    private function renderForgot(array $errors = [], string $email = '', bool $sent = false): void
    {
        $this->view('forgot_password', ['errors' => $errors, 'old' => ['email' => trim($email)], 'sent' => $sent, 'minutes' => PasswordResetService::TTL_MINUTES, 'rules' => $this->rules()]);
    }

    private function renderReset(string $token, array $errors = [], bool $showForm = true): void
    {
        // The link is a secret: it must not leak to other sites through the Referer header.
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        $this->view('reset_password', ['token' => $token, 'errors' => $errors, 'show_form' => $showForm, 'rules' => $this->rules()]);
    }

    private function token(mixed $value): string
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/', $value) ? $value : '';
    }

    private function renderLogin(array $errors = [], string $email = ''): void
    {
        $this->view('login', [
            'errors' => $errors,
            'old' => ['email' => trim($email), 'remember' => $this->request()->post->string('remember') === '1'],
            'social' => $this->make(\App\Social\SocialSettingsService::class)->enabled(),
            'rules' => $this->rules(),
        ]);
    }

    private function renderRegister(array $errors = [], string $name = '', string $email = ''): void
    {
        $this->view('register', [
            'errors' => $errors,
            'old' => ['name' => trim($name), 'email' => trim($email)],
            'social' => $this->make(\App\Social\SocialSettingsService::class)->enabled(),
            'rules' => $this->rules(),
        ]);
    }

    private function rules(): array
    {
        return [
            'name_min' => UserService::NAME_MIN,
            'name_max' => UserService::NAME_MAX,
            'email_max' => UserService::EMAIL_MAX,
            'password_min' => UserService::PASSWORD_MIN,
        ];
    }

    private function users(): UserService
    {
        return $this->make(UserService::class);
    }

    private function input(string $key): string
    {
        $value = $this->request()->post->get($key, '');

        return is_string($value) ? $value : '';
    }

    /** Writes the result of a login attempt for the "Login monitoring" block of the System page. */
    private function watch(string $event, string $email): void
    {
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $this->make(LoginMonitor::class)->record($event, $email, $this->clientIp(), is_string($agent) ? $agent : '');
    }

    private function clientIp(): string
    {
        return \App\Security\ClientIp::current();
    }
}
