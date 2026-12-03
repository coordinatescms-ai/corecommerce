<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

/** Puts :name values into a text in one pass (a value that itself contains ":other" is not replaced a second time). */
final class MarketingText
{
    /** @param array<string,string> $vars */
    public static function fill(string $text, array $vars): string
    {
        return preg_replace_callback('/:([a-z_]+)/', fn (array $m): string => $vars[$m[1]] ?? $m[0], $text) ?? $text;
    }
}
