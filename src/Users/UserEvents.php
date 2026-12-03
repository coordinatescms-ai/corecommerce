<?php

namespace App\Users;

use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;

/**
 * What happened to a customer account, told to whoever listens (modules). The core does not know who that is; a failing listener is only logged.
 *
 *   user.registered         (int $userId, string $email, array $input)   a new account was created (after the transaction is saved; $input = the form)
 *   user.marketing_changed  (int $userId, string $email, bool $optIn)    the customer changed the "marketing" box in the profile
 */
final class UserEvents
{
    public const REGISTERED = 'user.registered';
    public const MARKETING_CHANGED = 'user.marketing_changed';

    public static function registered(int $userId, string $email, array $input): void
    {
        self::fire(self::REGISTERED, $userId, $email, $input);
    }

    public static function marketingChanged(int $userId, string $email, bool $optIn): void
    {
        self::fire(self::MARKETING_CHANGED, $userId, $email, $optIn);
    }

    private static function fire(string $name, mixed ...$args): void
    {
        try {
            Application::getInstance()->make(HookService::class)->do($name, ...$args);
        } catch (\Throwable $e) {
            error_log("Listener of {$name} failed: " . $e->getMessage());
        }
    }
}
