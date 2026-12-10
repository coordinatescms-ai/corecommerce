<?php

declare(strict_types=1);

// Installing language packs from a ZIP file (admin upload): what is accepted and what is rejected.
// Usage: php tests/I18n/language_pack_installer.php [tree]
$tree = rtrim((string) (realpath((string) ($argv[1] ?? dirname(__DIR__, 2))) ?: ''), '/');
require $tree . '/vendor/autoload.php';
require_once $tree . '/src/Services/LanguagePackInstaller.php';

use App\Services\LanguagePackInstaller;

$fail = 0;
$check = function (string $name, mixed $expected, mixed $actual) use (&$fail): void {
    if ($expected !== $actual) {
        $fail++;
        echo "FAIL $name: expected " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' got ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
};

$base = sys_get_temp_dir() . '/cc_lang_installer_' . bin2hex(random_bytes(4));
$root = $base . '/shop';
$tmp = $base . '/tmp';
mkdir($root . '/src/lang/en', 0777, true);
mkdir($root . '/src/Tax/data', 0777, true);
mkdir($root . '/modules/Mailer/lang/en', 0777, true);
mkdir($tmp, 0777, true);
file_put_contents($root . '/src/lang/en/messages.php', "<?php return ['hello' => 'Hello'];");

$msgs = "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    'hello' => 'Bună',\n    'bye' => \"La revedere\",\n];\n";
$loc = "<?php return ['name' => 'Romanian', 'native_name' => 'Română', 'decimal_point' => ','];";
$regions = "<?php return ['RO' => ['B' => 'București']];";
$mail = "<?php return ['mail_hello' => 'Salut'];";

$zip = function (string $name, array $files) use ($base): string {
    $path = $base . '/' . $name . '.zip';
    $z = new ZipArchive();
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $entry => $content) {
        $z->addFromString($entry, $content);
    }
    $z->close();

    return $path;
};

$pack = fn () => new LanguagePackInstaller($root, ['en', 'uk', 'de'], $tmp);
$good = ['src/lang/ro/messages.php' => $msgs, 'src/lang/ro/locale.php' => $loc, 'src/Tax/data/regions.ro.php' => $regions, 'modules/Mailer/lang/ro/messages.php' => $mail, 'README.txt' => 'notes', 'config-snippet.txt' => 'x'];

// 1. a good pack installs, notes are ignored
$r = $pack()->install($zip('good', $good));
$check('good: ok', true, $r['ok']);
$check('good: code', 'ro', $r['code']);
$check('good: not an update', false, $r['updated']);
$check('good: messages written', true, is_file($root . '/src/lang/ro/messages.php'));
$check('good: regions written', true, is_file($root . '/src/Tax/data/regions.ro.php'));
$check('good: module texts written', true, is_file($root . '/modules/Mailer/lang/ro/messages.php'));
$check('good: notes not copied', false, is_file($root . '/README.txt'));
$check('good: listed as installed', ['ro'], array_keys($pack()->installed()));
$check('good: content is readable', 'Bună', (include $root . '/src/lang/ro/messages.php')['hello'] ?? null);
$check('good: tmp dir left clean', [], array_values(array_diff(scandir($tmp), ['.', '..'])));

// 2. the same pack again is an update; a single top-level folder is accepted
$prefixed = [];
foreach ($good as $k => $v) {
    $prefixed['romanian-language-pack/' . $k] = $v;
}
$r = $pack()->install($zip('prefixed', $prefixed));
$check('prefixed: ok', true, $r['ok']);
$check('prefixed: update', true, $r['updated']);

// 3. a module that is not installed is skipped silently
$r = $pack()->install($zip('nomodule', ['src/lang/pl/messages.php' => "<?php return ['hello' => 'Cześć'];", 'modules/Shipping/lang/pl/messages.php' => $mail]));
$check('missing module: ok', true, $r['ok']);
$check('missing module: not created', false, is_dir($root . '/modules/Shipping'));

// 3b. numeric region codes ('10' becomes an integer key in PHP) are valid
$r = $pack()->install($zip('numeric', ['src/lang/sk/messages.php' => "<?php return ['hello' => 'Ahoj'];", 'src/Tax/data/regions.sk.php' => "<?php return ['FR' => ['10' => 'Aube', '02' => 'Aisne']];"]));
$check('numeric region keys: ok', true, $r['ok']);
$pack()->remove('sk');

// 4. rejected packs
$bad = function (string $name, array $files, string $error) use ($zip, $pack, $check, $root): void {
    $before = glob($root . '/src/lang/*') ?: [];
    $r = $pack()->install($zip($name, $files));
    $check("$name: rejected", false, $r['ok']);
    $check("$name: error", $error, $r['error']);
    $check("$name: nothing written", $before, glob($root . '/src/lang/*') ?: []);
};
$m = "<?php return ['a' => 'b'];";
$bad('protected', ['src/lang/uk/messages.php' => $m], 'error_language_pack_protected');
$bad('english', ['src/lang/en/messages.php' => $m], 'error_language_pack_protected');
$bad('several', ['src/lang/fr/messages.php' => $m, 'src/lang/it/messages.php' => $m], 'error_language_pack_several');
$bad('nomessages', ['src/lang/fr/locale.php' => $loc], 'error_language_pack_no_texts');
$bad('empty', ['README.txt' => 'x'], 'error_language_pack_empty');
$bad('function call', ['src/lang/fr/messages.php' => "<?php system('id'); return ['a' => 'b'];"], 'error_language_pack_file_invalid');
$bad('function in value', ['src/lang/fr/messages.php' => "<?php return ['a' => strtoupper('b')];"], 'error_language_pack_file_invalid');
$bad('variable', ['src/lang/fr/messages.php' => "<?php \$x = 1; return ['a' => 'b'];"], 'error_language_pack_file_invalid');
$bad('include', ['src/lang/fr/messages.php' => "<?php include '/etc/passwd'; return [];"], 'error_language_pack_file_invalid');
$bad('interpolation', ['src/lang/fr/messages.php' => "<?php return ['a' => \"x {\$_GET['q']}\"];"], 'error_language_pack_file_invalid');
$bad('closing tag', ['src/lang/fr/messages.php' => "<?php return ['a' => 'b']; ?><b>x</b>"], 'error_language_pack_file_invalid');
$bad('syntax error', ['src/lang/fr/messages.php' => "<?php return ['a' => 'b' ;"], 'error_language_pack_file_invalid');
$bad('not an array', ['src/lang/fr/messages.php' => "<?php return 'text';"], 'error_language_pack_file_invalid');
$bad('nested texts', ['src/lang/fr/messages.php' => "<?php return ['a' => ['b' => 'c']];"], 'error_language_pack_file_invalid');
$bad('bad key', ['src/lang/fr/messages.php' => "<?php return ['a b' => 'c'];"], 'error_language_pack_file_invalid');
$bad('script text', ['src/lang/fr/messages.php' => "<?php return ['a' => '<script>alert(1)</script>'];"], 'error_language_pack_unsafe_text');
$bad('event handler text', ['src/lang/fr/messages.php' => "<?php return ['a' => '<b onclick=\"x()\">y</b>'];"], 'error_language_pack_unsafe_text');
$bad('javascript url', ['src/lang/fr/messages.php' => "<?php return ['a' => 'javascript:alert(1)'];"], 'error_language_pack_unsafe_text');
$bad('parent path', ['src/lang/fr/messages.php' => $m, '../evil.php' => '<?php'], 'error_language_pack_unsafe');
$bad('nested parent', ['src/lang/fr/../../../evil.php' => '<?php'], 'error_language_pack_unsafe');
$bad('absolute path', ['/etc/evil.php' => '<?php'], 'error_language_pack_unsafe');
$bad('backslash', ['src\\lang\\fr\\messages.php' => $m], 'error_language_pack_unsafe');
$bad('foreign file', ['src/lang/fr/messages.php' => $m, 'public/shell.php' => '<?php'], 'error_language_pack_file');
$bad('extra file in lang folder', ['src/lang/fr/messages.php' => $m, 'src/lang/fr/shell.php' => '<?php'], 'error_language_pack_file');
$bad('regions shape', ['src/lang/fr/messages.php' => $m, 'src/Tax/data/regions.fr.php' => "<?php return ['xx' => 'y'];"], 'error_language_pack_file_invalid');
$bad('regions of another language', ['src/lang/fr/messages.php' => $m, 'src/Tax/data/regions.it.php' => "<?php return [];"], 'error_language_pack_several');
$bad('not a zip', [], 'error_language_pack_zip_invalid');
file_put_contents($base . '/text.zip', 'this is not a zip');
$r = $pack()->install($base . '/text.zip');
$check('text file: rejected', 'error_language_pack_zip_invalid', $r['error']);

// 5. limits
$many = ['src/lang/fr/messages.php' => $m];
for ($i = 0; $i < LanguagePackInstaller::MAX_ENTRIES + 1; $i++) {
    $many["modules/Mailer/lang/fr/f$i.php"] = '<?php';
}
$r = $pack()->install($zip('many', $many));
$check('too many entries: rejected', false, $r['ok']);
$r = $pack()->install($zip('big', ['src/lang/fr/messages.php' => "<?php return ['a' => '" . str_repeat('x', LanguagePackInstaller::MAX_FILE + 10) . "'];"]));
$check('too big: rejected', 'error_language_pack_too_big', $r['error']);
$check('too big: nothing written', false, is_dir($root . '/src/lang/fr'));

// 6. symlinks inside the archive are rejected (unix mode 0120000)
$sl = $base . '/symlink.zip';
$z = new ZipArchive();
$z->open($sl, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFromString('src/lang/fr/messages.php', '/etc/passwd');
$z->setExternalAttributesName('src/lang/fr/messages.php', ZipArchive::OPSYS_UNIX, 0120777 << 16);
$z->close();
$r = $pack()->install($sl);
$check('symlink: rejected', false, $r['ok']);
$check('symlink: nothing written', false, is_dir($root . '/src/lang/fr'));

// 7. removing a language
$before = file_get_contents($root . '/src/lang/en/messages.php');
$check('remove: protected language', false, $pack()->remove('en')['ok']);
$check('remove: unknown language', false, $pack()->remove('zz')['ok']);
$check('remove: bad code', false, $pack()->remove('../src')['ok']);
$check('remove: core file kept', $before, file_get_contents($root . '/src/lang/en/messages.php'));
file_put_contents($root . '/src/lang/ro/custom.txt', 'mine');
$r = $pack()->remove('ro');
$check('remove: ok', true, $r['ok']);
$check('remove: texts gone', false, is_file($root . '/src/lang/ro/messages.php'));
$check('remove: regions gone', false, is_file($root . '/src/Tax/data/regions.ro.php'));
$check('remove: module texts gone', false, is_file($root . '/modules/Mailer/lang/ro/messages.php'));
$check('remove: foreign file kept', true, is_file($root . '/src/lang/ro/custom.txt'));
$check('remove: no longer listed', ['pl'], array_keys($pack()->installed()));

// 8. the literal-array reader
$check('literal: plain array', ['a' => 'b'], LanguagePackInstaller::literalArray("<?php return ['a' => 'b'];", $tmp));
$check('literal: with declare', ['a' => 'b'], LanguagePackInstaller::literalArray("<?php\ndeclare(strict_types=1);\nreturn ['a' => 'b'];", $tmp));
$check('literal: constant refused', null, LanguagePackInstaller::literalArray("<?php return ['a' => PHP_VERSION];", $tmp));
$check('literal: comments ok', ['a' => 'b'], LanguagePackInstaller::literalArray("<?php /* x */ // y\nreturn ['a' => 'b'];", $tmp));

// cleanup
$rm = function (string $d) use (&$rm): void {
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        is_dir("$d/$f") && !is_link("$d/$f") ? $rm("$d/$f") : @unlink("$d/$f");
    }
    @rmdir($d);
};
$rm($base);

echo $fail === 0 ? "OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
