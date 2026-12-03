<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Http;

/**
 * The one place that starts the session.
 *
 * The session is started lazily (only when something needs it), so pages that never touch it
 * stay cacheable and send no cookie. Everything that needs $_SESSION calls Session::start().
 */
final class Session
{
    /** Cookie parameters and strict mode, once at start-up (before the first session_start()). */
    public static function configure(bool $secure): void
    {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
    }

    /** Starts the session when it is not started yet; true when $_SESSION is usable. */
    public static function start(): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        return session_status() === PHP_SESSION_ACTIVE;
    }

    /** True when the session is already started (does not start it). */
    public static function isActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }
}
