<?php

namespace App\Support;

/**
 * Builds URL slugs: lowercase latin letters, digits and single hyphens.
 * Ukrainian and Russian Cyrillic and German umlauts are transliterated explicitly; other scripts
 * go through intl (if installed) or iconv.
 */
class Slugger
{
    private const MAP = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'h', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'є' => 'ye',
        'ж' => 'zh', 'з' => 'z', 'и' => 'y', 'і' => 'i', 'ї' => 'yi', 'й' => 'y', 'к' => 'k', 'л' => 'l',
        'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch', 'ь' => '', 'ю' => 'yu',
        'я' => 'ya', 'ы' => 'y', 'э' => 'e', 'ё' => 'yo', 'ъ' => '', "'" => '', '’' => '', 'ʼ' => '',
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
    ];

    public static function slug(string $text, int $maxLength = 150): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $text = strtr($text, self::MAP);

        if (class_exists(\Transliterator::class)) {
            $transliterator = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');

            if ($transliterator !== null) {
                $text = $transliterator->transliterate($text) ?: $text;
            }
        } elseif (function_exists('iconv')) {
            $text = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;
        }

        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
        $text = trim($text, '-');

        if (strlen($text) > $maxLength) {
            $text = rtrim(substr($text, 0, $maxLength), '-');
        }

        return $text;
    }
}
