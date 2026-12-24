<?php

declare(strict_types=1);

namespace App\Bootstrap;

use CoreCommerce\Core\Application;

/** Adds the "you are previewing a theme" bar to the finished page of the administrator who previews it. */
final class ThemePreviewBanner
{
    public static function start(Application $app, string $themeName): void
    {
        $translator = $app->make('translator');
        $csrf = $app->make('csrf');

        ob_start(static function (string $html) use ($themeName, $translator, $csrf): string {
            if (!str_contains($html, '<html') || !str_contains($html, '</body>') || str_contains($html, 'data-theme-preview')) {
                return $html;
            }

            foreach (headers_list() as $header) {
                if (stripos($header, 'Content-Type: application/json') === 0) {
                    return $html;
                }
            }

            $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $banner = '<div data-theme-preview class="bg-blue-50 border-b border-blue-200 px-4 py-3 text-blue-900" role="status">'
                . '<div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3">'
                . '<p class="text-sm font-medium">' . $escape($translator->trans('theme_preview_active', ['name' => $themeName])) . '</p>'
                . '<form method="POST" action="/theme/preview/exit">' . $csrf->field()
                . '<button type="submit" class="rounded-md border border-blue-300 bg-white px-3 py-1.5 text-sm font-medium hover:bg-blue-100">'
                . $escape($translator->trans('theme_preview_exit')) . '</button></form></div></div>';

            return preg_replace_callback('/<body\b[^>]*>/i', static fn (array $match): string => $match[0] . $banner, $html, 1) ?? $html;
        });
    }
}
