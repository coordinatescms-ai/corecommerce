<?php

namespace App\Seo;

/**
 * SEO template with masks, e.g. "{name} - buy online | {shop_name}".
 * A mask whose value is empty disappears together with the separator next to it, so a missing
 * {category} never leaves "Phone -  - Shop" behind.
 */
final class SeoTemplate
{
    private const SEPARATORS = '\-–—|:,·•';

    /** @return string[] mask names used in the template (without braces) */
    public static function masks(string $template): array
    {
        preg_match_all('/\{([^{}]*)\}/u', $template, $found);

        return array_values(array_unique($found[1]));
    }

    /**
     * Problems of a template: unbalanced braces ('braces') or masks that the page does not know ('unknown' => names).
     *
     * @param string[] $allowed
     * @return array{braces: bool, unknown: string[]}
     */
    public static function check(string $template, array $allowed): array
    {
        $rest = preg_replace('/\{[^{}]*\}/u', '', $template) ?? $template;

        return [
            'braces' => str_contains($rest, '{') || str_contains($rest, '}'),
            'unknown' => array_values(array_diff(self::masks($template), $allowed)),
        ];
    }

    /** @param array<string,string|int|float|null> $values mask name => value */
    public static function render(string $template, array $values): string
    {
        $text = preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($values): string {
            return self::plain((string) ($values[$m[1]] ?? ''));
        }, $template) ?? $template;

        return self::tidy($text);
    }

    /** Plain text of a value: no tags, no line breaks. */
    public static function plain(string $value): string
    {
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private static function tidy(string $text): string
    {
        $sep = self::SEPARATORS;
        $text = preg_replace('/\(\s*\)|\[\s*\]/u', '', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        // two or more separators in a row (a mask between them was empty): keep the last one, it belongs to what follows
        $text = preg_replace_callback('/\s*[' . $sep . ']\s*(?:[' . $sep . ']\s*)+/u', static function (array $m) use ($sep): string {
            preg_match_all('/[' . $sep . ']/u', $m[0], $all);
            $last = end($all[0]);

            return $last === ',' ? ', ' : ' ' . $last . ' ';
        }, $text) ?? $text;
        $text = preg_replace('/^[\s' . $sep . ']+|[\s' . $sep . ']+$/u', '', $text) ?? $text;

        return trim($text);
    }
}
