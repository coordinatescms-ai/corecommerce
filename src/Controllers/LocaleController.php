<?php

namespace App\Controllers;

use App\Http\LocaleUrl;
use CoreCommerce\Controllers\BaseController;
use App\Support\LocalePolicy;
use CoreCommerce\Core\RouteLoader;
use CoreCommerce\Core\Security\AdminGuard;

class LocaleController extends BaseController
{
    public const COOKIE = 'locale';

    public function switch($locale)
    {
        $manager = $this->make('locale');
        $locale = (string) $locale;

        if (!$manager->isSupported($locale)) {
            $this->notFound();
        }

        // The administrator may reserve the language choice for themselves: visitors then cannot switch.
        if (!$this->make(LocalePolicy::class)->allows($locale, AdminGuard::check(), $manager->getSupportedLocales())) {
            $this->redirect($this->returnPath());

            return;
        }

        setcookie(self::COOKIE, $locale, [
            'expires' => time() + 365 * 24 * 60 * 60,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        // the same page at the address of the chosen language
        $urls = $this->make(LocaleUrl::class);
        $this->redirect($urls->add($urls->split($this->returnPath())[1], $locale));
    }

    /**
     * Local path to return to after the switch. Anything else (other host, protocol-relative URL,
     * a path that is not a page) falls back to the home page, so this cannot be used as an open redirect.
     */
    private function returnPath(): string
    {
        $path = $this->request()->query->get('return', '');

        if (
            !is_string($path)
            || $path === ''
            || strlen($path) > 2048
            || $path[0] !== '/'
            || str_starts_with($path, '//')
            || preg_match('/[\\\\\x00-\x1F\x7F]/', $path)
        ) {
            return '/';
        }

        $path = $this->make(LocaleUrl::class)->split($path)[1];
        $route = RouteLoader::match('GET', $path);

        if ($route === null || str_starts_with((string) parse_url($path, PHP_URL_PATH), '/locale/')) {
            return '/';
        }

        return $path;
    }
}
