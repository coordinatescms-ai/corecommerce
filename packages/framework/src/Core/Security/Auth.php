<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Security;

use CoreCommerce\Core\Http\Session;

class Auth
{
    private static ?string $userKey = null;
    private static ?array $user = null;
    private static $userResolver = null;
    private static ?RememberStore $rememberStore = null;

    public const REMEMBER_COOKIE = 'remember_me';
    public const REMEMBER_SECONDS = 2592000; // 30 days

    public static function setUserKey(string $key): void
    {
        self::$userKey = $key;
    }

    /**
     * Registers a callback fn(int $id): ?array that returns the current data (including roles)
     * of a user, or null when the user no longer exists. It is called once per request for
     * a session user, so the session never serves stale roles.
     */
    public static function setUserResolver(?callable $resolver): void
    {
        self::$userResolver = $resolver;
        self::$user = null;
    }

    public static function setRememberStore(?RememberStore $store): void
    {
        self::$rememberStore = $store;
    }

    public static function login(array $user, bool $remember = false): bool
    {
        Session::start();

        if (Session::isActive() && !headers_sent()) {
            session_regenerate_id(true);
        }

        $_SESSION[self::$userKey ?? 'user'] = $user;
        self::$user = $user;

        if ($remember && self::$rememberStore !== null) {
            $value = self::$rememberStore->issue((int) $user['id'], self::REMEMBER_SECONDS);
            self::sendRememberCookie($value, time() + self::REMEMBER_SECONDS);
        }

        return true;
    }

    public static function logout(): void
    {
        Session::start();

        $_SESSION = [];
        self::$user = null;

        $remembered = $_COOKIE[self::REMEMBER_COOKIE] ?? null;

        if (is_string($remembered) && self::$rememberStore !== null) {
            self::$rememberStore->revoke($remembered);
        }

        if ($remembered !== null) {
            self::sendRememberCookie('', time() - 3600);
            unset($_COOKIE[self::REMEMBER_COOKIE]);
        }

        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie((string) session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }

        session_destroy();
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }

        Session::start();

        $user = $_SESSION[self::$userKey ?? 'user'] ?? null;

        if ($user === null) {
            $user = self::userFromRememberCookie();
        }

        if ($user !== null && self::$userResolver !== null) {
            $fresh = (self::$userResolver)((int) ($user['id'] ?? 0));

            if ($fresh === null) {
                unset($_SESSION[self::$userKey ?? 'user']);
                $user = null;
            } else {
                $_SESSION[self::$userKey ?? 'user'] = $fresh;
                $user = $fresh;
            }
        }

        self::$user = $user;
        return $user;
    }

    public static function id(): ?int
    {
        $user = self::user();
        return $user['id'] ?? null;
    }

    public static function guest(): bool
    {
        return !self::check();
    }

    public static function hasRole(string $role): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }

        $userRoles = $user['roles'] ?? [];
        return in_array($role, $userRoles, true);
    }

    public static function hasPermission(string $permission): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }

        $userPermissions = $user['permissions'] ?? [];
        return in_array($permission, $userPermissions, true);
    }

    /**
     * Restores the user from the "remember me" cookie (only when there is no session user).
     * An invalid or expired cookie is removed so it is not checked again on every request.
     */
    private static function userFromRememberCookie(): ?array
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? null;

        if (!is_string($cookie) || $cookie === '' || self::$rememberStore === null || self::$userResolver === null) {
            return null;
        }

        $id = self::$rememberStore->resolve($cookie);
        $user = $id !== null ? (self::$userResolver)($id) : null;

        if ($user === null) {
            self::sendRememberCookie('', time() - 3600);
            unset($_COOKIE[self::REMEMBER_COOKIE]);

            return null;
        }

        // A new session id for the restored session (fixation protection).
        if (Session::isActive() && !headers_sent()) {
            session_regenerate_id(true);
        }

        $_SESSION[self::$userKey ?? 'user'] = $user;

        return $user;
    }

    private static function sendRememberCookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(self::REMEMBER_COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function validateCredentials(array $credentials, string $password): bool
    {
        if (!isset($credentials['password'])) {
            return false;
        }

        return password_verify($password, (string) $credentials['password']);
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }
}
