<?php

declare(strict_types=1);

// php tests/Support/logger.php
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
spl_autoload_register(static function (string $c): void {
    if (str_starts_with($c, 'App\\')) {
        $f = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($c, 4)) . '.php';
        is_file($f) && require_once $f;
    }
});

use App\Logging\LogBootstrap;
use App\Logging\Logger;

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $ok || $fail++;
};

$dir = sys_get_temp_dir() . '/cc-log-' . bin2hex(random_bytes(4));
$log = new Logger($dir, 'info');
$file = $dir . '/app-' . date('Y-m-d') . '.log';

$log->debug('hidden');
$log->info('hello', ['order' => 5]);
$log->error("multi\nline", ['password' => 'p@ss', 'nested' => ['api_token' => 'abc', 'ok' => 1], 'exception' => new RuntimeException('boom')]);
$text = (string) file_get_contents($file);
$lines = array_filter(explode("\n", $text));

$check('debug below level is skipped', !str_contains($text, 'hidden'));
$check('two lines written', count($lines) === 2);
$check('line format', preg_match('/^\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\] INFO hello \{"order":5\}$/', reset($lines)) === 1);
$check('newline in message flattened', str_contains($text, 'ERROR multi line'));
$check('secrets masked', !str_contains($text, 'p@ss') && !str_contains($text, 'abc') && str_contains($text, '"password":"***"'));
$check('exception without trace', str_contains($text, 'RuntimeException: boom (logger.php:'));

$old = $dir . '/app-2000-01-01.log';
file_put_contents($old, "x\n");
touch($old, time() - 40 * 86400);
unlink($file);
$log->info('new day');
$check('old day file pruned on a new day', !is_file($old));

$check('unwritable dir does not throw', (static function (): bool {
    // a regular file cannot be the parent of a folder, on any operating system
    $blocker = $GLOBALS['dir'] . '/blocker.txt';
    file_put_contents($blocker, 'x');
    (new Logger($blocker . '/logs'))->error('x');
    return true;
})());

$check('register redirects php errors', LogBootstrap::register($dir) && ini_get('error_log') === $dir . DIRECTORY_SEPARATOR . 'php-errors.log');
error_log('from php');
$check('error_log lands in the file', str_contains((string) file_get_contents($dir . '/php-errors.log'), 'from php'));

putenv('LOG_PHP_ERRORS=false');
$check('LOG_PHP_ERRORS=false leaves things alone', LogBootstrap::register($dir . '/other') === false && !is_dir($dir . '/other'));

array_map('unlink', glob($dir . '/*') ?: []);
rmdir($dir);
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
