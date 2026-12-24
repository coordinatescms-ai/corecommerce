<?php

declare(strict_types=1);

/**
 * The language files of the shop (uk, en, de) must be complete: the same keys, no empty text, the same :placeholders,
 * and every key written literally in the code or in a template must exist. Language packs added later (ro, ru ...) may
 * lag behind (a missing text is shown in English), so they are only reported.
 *   php tests/I18n/lang_keys.php
 */

$root = dirname(__DIR__, 2);
$failed = 0;
$check = static function (string $name, array $problems) use (&$failed): void {
    echo ($problems === [] ? '  ok   ' : '  FAIL ') . $name . ($problems === [] ? '' : '  (' . implode(', ', array_slice($problems, 0, 20)) . ')') . "\n";
    $failed += $problems === [] ? 0 : 1;
};
$placeholders = static function (string $text): array {
    preg_match_all('/:[a-z_]{2,}\b/', $text, $m);
    $found = array_values(array_unique($m[0]));
    sort($found);

    return $found;
};

$required = ['uk', 'en', 'de'];
$texts = [];

foreach (glob($root . '/src/lang/*/messages.php') ?: [] as $file) {
    $texts[basename(dirname($file))] = require $file;
}

$check('uk, en and de are present', array_values(array_diff($required, array_keys($texts))));
$all = [];

foreach ($required as $locale) {
    $all += $texts[$locale] ?? [];
}

foreach ($required as $locale) {
    $own = $texts[$locale] ?? [];
    $check($locale . ': has every key', array_keys(array_diff_key($all, $own)));
    $check($locale . ': no empty text', array_keys(array_filter($own, static fn (mixed $v): bool => is_string($v) && trim($v) === '')));

    $different = [];

    foreach ($own as $key => $text) {
        if (is_string($text) && is_string($texts['en'][$key] ?? null) && $placeholders($text) !== $placeholders($texts['en'][$key])) {
            $different[] = (string) $key;
        }
    }

    $check($locale . ': the same :placeholders as English', $different);
}

// keys written as a string literal: translator.trans('key') in templates, ->trans('key') in PHP
$unknown = [];

foreach (['src', 'themes', 'packages/framework/src'] as $directory) {
    if (!is_dir($root . '/' . $directory)) {
        continue;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!preg_match('/\.(php|twig)$/', $file->getFilename()) || str_contains(str_replace('\\', '/', $file->getPathname()), '/lang/')) {
            continue;
        }

        preg_match_all('/(?:translator\.trans|->trans)\(\s*\'([a-z0-9_.]+)\'\s*[,)]/', (string) file_get_contents($file->getPathname()), $m);

        foreach ($m[1] as $key) {
            if (!isset($all[$key])) {
                $unknown[$key] = $key . ' in ' . $file->getFilename();
            }
        }
    }
}

$check('every key used in the code exists', array_values($unknown));

foreach (array_diff(array_keys($texts), $required) as $locale) {
    echo '  note ' . $locale . ': ' . count(array_diff_key($all, $texts[$locale])) . " key(s) not translated yet\n";
}

echo $failed === 0 ? "OK\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
