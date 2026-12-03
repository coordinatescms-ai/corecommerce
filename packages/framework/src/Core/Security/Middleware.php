<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Security;

class Middleware
{
    public static function auth(): void
    {
        if (Auth::guest()) {
            self::redirect('/login');
        }
    }

    public static function guest(): void
    {
        if (Auth::check()) {
            self::redirect('/');
        }
    }

    public static function admin(): void
    {
        if (Auth::guest()) {
            self::redirect('/login');
        }

        if (!AdminGuard::check()) {
            http_response_code(403);
            echo 'Access Denied';
            exit;
        }
    }

    private static function redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }
}
