<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Security;

class AdminGuard
{
    private static string $adminRole = 'admin';
    private static ?string $loginRoute = null;
    private static ?string $dashboardRoute = null;

    public static function setAdminRole(string $role): void
    {
        self::$adminRole = $role;
    }

    public static function setLoginRoute(string $route): void
    {
        self::$loginRoute = $route;
    }

    public static function setDashboardRoute(string $route): void
    {
        self::$dashboardRoute = $route;
    }

    public static function check(): bool
    {
        return Auth::check() && Auth::hasRole(self::$adminRole);
    }

    public static function guest(): bool
    {
        return !self::check();
    }

    public static function allow(): void
    {
        if (!self::check()) {
            self::redirectToLogin();
        }
    }

    public static function deny(): void
    {
        if (self::check()) {
            self::redirectToDashboard();
        }
    }

    private static function redirectToLogin(): void
    {
        if (self::$loginRoute !== null) {
            header('Location: ' . self::$loginRoute);
            exit;
        }

        http_response_code(403);
        echo 'Access Denied';
        exit;
    }

    private static function redirectToDashboard(): void
    {
        if (self::$dashboardRoute !== null) {
            header('Location: ' . self::$dashboardRoute);
            exit;
        }

        header('Location: /');
        exit;
    }

    public static function hasPermission(string $permission): bool
    {
        // The admin role has full access to the admin panel.
        return self::check();
    }

    public static function requirePermission(string $permission): void
    {
        self::allow();

        if (!self::hasPermission($permission)) {
            http_response_code(403);
            echo 'Permission Denied';
            exit;
        }
    }

    public static function isAdmin(): bool
    {
        return self::check();
    }

    public static function getAdminRole(): string
    {
        return self::$adminRole;
    }
}
