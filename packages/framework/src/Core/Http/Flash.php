<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Http;

use CoreCommerce\Core\Http\Session;

class Flash
{
    private const KEY = '_flash';

    public static function add(string $type, string $message): void
    {
        self::startSession();
        $_SESSION[self::KEY][] = ['type' => $type, 'message' => $message];
    }

    public static function pull(): array
    {
        self::startSession();

        $messages = $_SESSION[self::KEY] ?? [];
        unset($_SESSION[self::KEY]);

        return $messages;
    }

    private static function startSession(): void
    {
        Session::start();
    }
}
