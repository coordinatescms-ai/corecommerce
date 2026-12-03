<?php

// php tests/Support/key_generate.php : the console command key:generate (works on a copy of .env, never on the real one).

declare(strict_types=1);

$console = dirname(__DIR__, 2) . '/bin/console';
$failed = 0;
$check = function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
};
$run = function (string $file, string $extra = '') use ($console): array {
    $out = [];
    exec('php ' . escapeshellarg($console) . ' key:generate --file=' . escapeshellarg($file) . ' ' . $extra . ' 2>&1', $out, $code);

    return [$code, implode("\n", $out)];
};
$tmp = sys_get_temp_dir() . '/key_generate_' . bin2hex(random_bytes(4)) . '.env';

[$code] = $run($tmp);
$check('a missing file is an error, nothing is created', $code === 1 && !is_file($tmp));

file_put_contents($tmp, "APP_NAME=\"Shop\"\nAPP_KEY=\nDB_HOST=localhost\n");
[$code] = $run($tmp);
$text = (string) file_get_contents($tmp);
$check('an empty key is filled', $code === 0 && preg_match('/^APP_KEY=base64:[A-Za-z0-9+\/=]{44}$/m', $text) === 1);
$check('other lines are untouched', str_contains($text, "APP_NAME=\"Shop\"\n") && str_contains($text, "DB_HOST=localhost\n"));
$first = $text;

[$code, $out] = $run($tmp);
$check('an existing key is not replaced without --force', $code === 1 && (string) file_get_contents($tmp) === $first && str_contains($out, '--force'));

[$code] = $run($tmp, '--force');
$check('--force replaces the key', $code === 0 && (string) file_get_contents($tmp) !== $first && substr_count((string) file_get_contents($tmp), 'APP_KEY=') === 1);

file_put_contents($tmp, "APP_NAME=Shop\n");
[$code] = $run($tmp);
$check('a file without APP_KEY gets the line', $code === 0 && preg_match('/^APP_KEY=base64:/m', (string) file_get_contents($tmp)) === 1);

unlink($tmp);
echo $failed === 0 ? "All passed\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
