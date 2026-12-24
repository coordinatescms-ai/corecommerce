<?php

declare(strict_types=1);

namespace App\Translation;

use App\Services\ProductDescription;
use App\Services\RichContentSanitizer;

/**
 * Cleans the translations posted by an admin form (translations[<language>][<field>] = text).
 *
 * An empty text means "use the main language", so it becomes null. Texts are cleaned like the same field of the
 * main language: one line fields lose line breaks and repeated spaces, plain text keeps its paragraphs, the product
 * description and the text of a content page go through the same HTML sanitizers as in the main language. Languages that are not allowed (not enabled
 * in the shop or the main language itself) and fields that are not translatable are ignored.
 */
final class TranslationInput
{
    public function __construct(private RichContentSanitizer $rich = new RichContentSanitizer())
    {
    }

    /**
     * @param mixed $posted the "translations" part of the request
     * @param string[] $allowed languages that may be saved
     * @return array{rows: array<string, array<string, ?string>>, errors: array<string, array{code: string, params: array<string, int|string>}>}
     *   rows: language => field => text or null; errors: "<language>.<field>" => translation key and its values
     */
    public function clean(string $entity, mixed $posted, array $allowed, string $mainLocale): array
    {
        $rows = [];
        $errors = [];

        if (!is_array($posted)) {
            return ['rows' => $rows, 'errors' => $errors];
        }

        foreach ($allowed as $locale) {
            if (!is_string($locale) || $locale === $mainLocale || !TranslationSchema::isLocale($locale) || !is_array($posted[$locale] ?? null)) {
                continue;
            }

            foreach (TranslationSchema::fields($entity) as $field) {
                $kind = TranslationSchema::kind($entity, $field);
                $max = TranslationSchema::limit($entity, $field);
                $value = $posted[$locale][$field] ?? '';
                // a huge page text is refused before it is parsed as HTML
                $huge = $kind === 'rich' && is_string($value) && mb_strlen($value) > $max * 3;
                $text = $huge ? null : $this->normalize($kind, $value);

                if ($huge || ($text !== null && mb_strlen($text) > $max)) {
                    $errors[$locale . '.' . $field] = ['code' => 'translation_error_too_long', 'params' => ['max' => $max, 'language' => $locale]];
                }

                $rows[$locale][$field] = $text;
            }
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    private function normalize(string $kind, mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $value = str_replace("\0", '', $value);

        $value = match ($kind) {
            'html' => ProductDescription::sanitize($value),
            'rich' => $this->richText($value),
            'text' => $this->multiLine($value),
            default => trim(preg_replace('/\s+/u', ' ', $value) ?? $value),
        };

        return $value === '' ? null : $value;
    }

    /** The HTML of a content page; an editor that holds no text and no picture counts as empty. */
    private function richText(string $value): string
    {
        $html = trim($this->rich->sanitize($value));
        $empty = trim(str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) === '' && !str_contains($html, '<img ');

        return $empty ? '' : $html;
    }

    private function multiLine(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
        $value = preg_replace("/\n{3,}/", "\n\n", $value) ?? $value;

        return trim($value);
    }
}
