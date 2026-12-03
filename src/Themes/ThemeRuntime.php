<?php

namespace App\Themes;

use CoreCommerce\Core\Security\AdminGuard;
use CoreCommerce\Core\View\TwigEngine;

/** Applies the configured storefront theme per request and exposes validated theme options to Twig. */
final class ThemeRuntime
{
    public static function apply(object $view, TwigEngine $engine, ThemeCatalog $catalog, string $appKey): ?array
    {
        try {
            $active = $catalog->activeSlug();
            $selected = $active;
            $preview = null;
            $cookie = $_COOKIE['cc_theme_preview'] ?? null;

            if (is_string($cookie) && $cookie !== '' && $appKey !== '' && AdminGuard::check()) {
                $parts = explode('.', $cookie, 2);
                $slug = $parts[0] ?? '';
                $signature = $parts[1] ?? '';
                $theme = $catalog->find($slug);
                $expected = hash_hmac('sha256', $slug, $appKey);

                if ($theme !== null && $signature !== '' && hash_equals($expected, $signature)) {
                    $selected = $slug;
                    $preview = ['name' => $theme['name'], 'slug' => $slug];
                }
            }

            $theme = $catalog->find($selected) ?? $catalog->find('default');

            if ($theme !== null) {
                $view->setTheme($theme['slug']);
                $engine->getTwig()->setLoader(new \Twig\Loader\FilesystemLoader($catalog->viewPaths($theme['slug'])));
                $view->addGlobal('theme_settings', $theme['values']);
            }

            $view->addGlobal('theme_preview', $preview);

            return $preview;
        } catch (\Throwable $e) {
            // A missing settings table or invalid theme must never take down normal page rendering.
            error_log('Theme runtime could not load configured theme: ' . $e->getMessage());
            $view->addGlobal('theme_settings', []);
            $view->addGlobal('theme_preview', null);

            return null;
        }
    }
}
