<?php

namespace App\Controllers;

use App\Services\UserService;
use App\Social\SocialLoginService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Security\CsrfProtection;

/** "Sign in with Google / Facebook": /auth/{provider} sends the visitor away, /auth/{provider}/callback brings them back. */
final class SocialAuthController extends BaseController
{
    public function start($provider)
    {
        try {
            $url = $this->make(SocialLoginService::class)->begin((string) $provider);
        } catch (\RuntimeException $e) {
            $this->fail($e);
        }

        header('Cache-Control: no-store');
        $this->redirect($url);
    }

    public function callback($provider)
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        try {
            $result = $this->make(SocialLoginService::class)->complete((string) $provider, $this->request()->query->all());
        } catch (\RuntimeException $e) {
            $this->fail($e);
        }

        $user = $result['user'];
        Auth::login($user);
        CsrfProtection::regenerateToken();
        Flash::add('success', $result['created'] ? 'flash_registered' : 'flash_logged_in');
        $this->redirect(in_array(UserService::ROLE_ADMIN, $user['roles'], true) ? '/admin' : '/');
    }

    /** Back to the login page with the reason; unknown messages (a network error text) are never shown. */
    private function fail(\RuntimeException $e): never
    {
        $key = str_starts_with($e->getMessage(), 'social_error_') ? $e->getMessage() : 'social_error_failed';
        Flash::add('error', $key);
        $this->redirect('/login');
    }
}
