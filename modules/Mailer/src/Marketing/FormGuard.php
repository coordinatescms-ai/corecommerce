<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

/**
 * Protection of the public subscription forms against bots, without a third-party service:
 *  - a hidden field "website" that people never see and bots fill in;
 *  - a signed time stamp: a form sent faster than MIN_SECONDS (a robot) or later than MAX_SECONDS (a stale page) is refused.
 * A refused request gets the same friendly answer as a real one, so a bot learns nothing.
 */
final class FormGuard
{
    public const MIN_SECONDS = 3;
    public const MAX_SECONDS = 86400;
    public const HONEYPOT = 'website';
    public const FIELD = 'ft';

    public function __construct(private string $key)
    {
    }

    public function token(?int $now = null): string
    {
        $time = (string) ($now ?? time());

        return $time . '.' . hash_hmac('sha256', 'newsletter-form|' . $time, $this->key);
    }

    public function passes(array $input, ?int $now = null): bool
    {
        if (($input[self::HONEYPOT] ?? '') !== '') {
            return false;
        }

        $token = is_string($input[self::FIELD] ?? null) ? $input[self::FIELD] : '';

        if (!preg_match('/^(\d{9,11})\.([a-f0-9]{64})$/', $token, $m) || $this->key === '') {
            return false;
        }

        if (!hash_equals(hash_hmac('sha256', 'newsletter-form|' . $m[1], $this->key), $m[2])) {
            return false;
        }

        $age = ($now ?? time()) - (int) $m[1];

        return $age >= self::MIN_SECONDS && $age <= self::MAX_SECONDS;
    }
}
