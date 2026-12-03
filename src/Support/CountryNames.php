<?php

namespace App\Support;

/** Names of countries in the language of the page (PHP intl); without intl the ISO code stands for the name. */
final class CountryNames
{
    public static function name(string $code, string $locale): string
    {
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-' . $code, $locale);

            if (is_string($name) && $name !== '' && $name !== $code && !str_starts_with($name, 'Unknown')) {
                return $name;
            }
        }

        return $code;
    }
}
