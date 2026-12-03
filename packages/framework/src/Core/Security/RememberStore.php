<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Security;

/**
 * Storage of "remember me" tokens. The framework only defines the contract;
 * the application provides the implementation (database, Redis, ...).
 */
interface RememberStore
{
    /**
     * Creates a token for the user and returns the value for the cookie.
     */
    public function issue(int $userId, int $ttlSeconds): string;

    /**
     * Returns the user id for a valid, unexpired cookie value, otherwise null.
     */
    public function resolve(string $cookieValue): ?int;

    /**
     * Invalidates the token of this cookie value (no error if it does not exist).
     */
    public function revoke(string $cookieValue): void;
}
