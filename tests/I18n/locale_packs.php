<?php

declare(strict_types=1);

// Languages installed as folders (no config.php entry) and the English fallback of the translator.
// Usage: php tests/I18n/locale_packs.php [tree]
$tree = rtrim((string) (realpath((string) ($argv[1] ?? dirname(__DIR__, 2))) ?: ''), '/');
require $tree . '/vendor/autoload.php';

use CoreCommerce\Core\I18n\LocaleManager;
use CoreCommerce\Core\I18n\LocalePacks;
use CoreCommerce\Core\I18n\Translator;

$fail = 0;
$check = function (string $name, mixed $expected, mixed $actual) use (&$fail): void {
    if ($expected !== $actual) {
        $fail++;
        echo "FAIL $name: expected " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' got ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
};

$dir = sys_get_temp_dir() . '/cc_locale_packs_' . bin2hex(random_bytes(4));
$make = function (string $code, ?string $messages, ?string $locale = null) use ($dir): void {
    mkdir($dir . '/' . $code, 0777, true);
    if ($messages !== null) {
        file_put_contents($dir . '/' . $code . '/messages.php', $messages);
    }
    if ($locale !== null) {
        file_put_contents($dir . '/' . $code . '/locale.php', $locale);
    }
};

$make('en', "<?php return ['hello' => 'Hello', 'only_en' => 'Only English'];");
$make('ro', "<?php return ['hello' => 'Bună'];", "<?php return ['name' => 'Romanian', 'native_name' => 'Română', 'flag' => '🇷🇴', 'decimal_point' => ',', 'thousands_separator' => '.', 'currency_symbol' => ['RON' => 'lei', 'bad' => 'x', 'EUR' => ['no']], 'currency_symbol_position' => 'after', 'evil' => 'ignored']; ");
$make('pl', "<?php return ['hello' => 'Cześć'];");                                   // no locale.php: defaults
$make('de_at', "<?php return ['hello' => 'Servus'];", "<?php return 'not an array';");   // damaged locale.php: defaults
$make('xx', "<?php return [];", "<?php throw new RuntimeException('boom');");        // a locale.php that throws: defaults
$make('sy', "<?php return [];", "<?php return ['name' => 'Broken' );");               // a locale.php with a syntax error: defaults
$make('nomsg', null, "<?php return ['name' => 'No texts'];");                          // no messages.php: not a language
$make('NotACode', "<?php return [];");                                               // not a language code
$make('x', "<?php return [];");                                                      // too short

$found = LocalePacks::discover($dir);
$check('languages found', ['de_at', 'en', 'pl', 'ro', 'sy', 'xx'], array_keys($found));
$check('no folder: nothing', [], LocalePacks::discover($dir . '/missing'));
$check('ro native name', 'Română', $found['ro']['native_name'] ?? null);
$check('ro decimal point', ',', $found['ro']['decimal_point'] ?? null);
$check('ro position', 'after', $found['ro']['currency_symbol_position'] ?? null);
$check('ro keeps only valid currency symbols', ['RON' => 'lei'], $found['ro']['currency_symbol'] ?? null);
$check('ro unknown keys dropped', false, isset($found['ro']['evil']));
$check('pl default name is the code', 'PL', $found['pl']['name'] ?? null);
$check('pl default decimal point', '.', $found['pl']['decimal_point'] ?? null);
$check('damaged locale.php: defaults', 'DE_AT', $found['de_at']['name'] ?? null);
$check('throwing locale.php: defaults', 'XX', $found['xx']['name'] ?? null);
$check('syntax error in locale.php: defaults', 'SY', $found['sy']['name'] ?? null);

// config.php wins, discovered languages are added
$configured = ['ro' => ['name' => 'Mine'], 'uk' => ['name' => 'Ukrainian']];
$merged = LocalePacks::merge($configured, $dir);
$check('config entry is not changed', 'Mine', $merged['ro']['name'] ?? null);
$check('discovered added', true, isset($merged['pl'], $merged['en'], $merged['uk']));

$manager = new LocaleManager('en', array_keys($merged));
foreach ($merged as $code => $settings) {
    $manager->setLocaleConfig((string) $code, $settings);
}
$check('manager supports discovered language', true, $manager->isSupported('pl'));
$check('manager number format of a default language', '1,234.50', $manager->formatNumber(1234.5, 2, 'pl'));

// translator: own text, fallback to English, then the key
$translator = new Translator('ro', $dir);
$check('own text', 'Bună', $translator->trans('hello'));
$check('missing text falls back to English', 'Only English', $translator->trans('only_en'));
$check('unknown key stays the key', 'nope', $translator->trans('nope'));
$check('explicit locale', 'Cześć', $translator->trans('hello', [], 'pl'));
$check('English itself has no loop', 'zzz', (new Translator('en', $dir))->trans('zzz'));

// real project: the shipped languages are all found and keep working
$real = LocalePacks::discover($tree . '/src/lang');
$check('shipped languages found', true, isset($real['en'], $real['uk'], $real['de']));

$rm = function (string $path) use (&$rm): void {
    foreach (glob($path . '/*') ?: [] as $item) {
        is_dir($item) ? $rm($item) : unlink($item);
    }
    rmdir($path);
};
$rm($dir);

echo $fail === 0 ? "OK\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
