<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Security;

use CoreCommerce\Core\Http\Session;

class CsrfProtection
{
    private static string $tokenKey = 'csrf_token';
    private static int $tokenLength = 32;

    public static function generateToken(): string
    {
        Session::start();

        if (!isset($_SESSION[self::$tokenKey])) {
            $_SESSION[self::$tokenKey] = bin2hex(random_bytes(self::$tokenLength));
        }

        return (string) $_SESSION[self::$tokenKey];
    }

    public static function getToken(): string
    {
        return self::generateToken();
    }

    public static function validateToken(string $token): bool
    {
        Session::start();

        if (!isset($_SESSION[self::$tokenKey])) {
            return false;
        }

        return hash_equals((string) $_SESSION[self::$tokenKey], $token);
    }

    public static function shouldVerify(string $method): bool
    {
        return !in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true);
    }

    public static function validateRequest(): bool
    {
        $token = $_POST[self::$tokenKey] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

        if (!is_string($token) || $token === '') {
            return false;
        }

        return self::validateToken($token);
    }

    public static function regenerateToken(): string
    {
        Session::start();

        $_SESSION[self::$tokenKey] = bin2hex(random_bytes(self::$tokenLength));

        return (string) $_SESSION[self::$tokenKey];
    }

    public static function clearToken(): void
    {
        Session::start();

        unset($_SESSION[self::$tokenKey]);
    }

    public static function field(): string
    {
        $token = self::getToken();
        return '<input type="hidden" name="' . self::$tokenKey . '" value="' . htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    }

    public static function meta(): string
    {
        $token = self::getToken();
        return '<meta name="csrf-token" content="' . htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    }

    public static function setTokenKey(string $key): void
    {
        self::$tokenKey = $key;
    }

    public static function getTokenKey(): string
    {
        return self::$tokenKey;
    }
}
