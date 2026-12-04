<?php

declare(strict_types=1);

/** The last-resort error page: a database failure is explained without leaking anything, other errors get a neutral text. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Http\ErrorPage;
use CoreCommerce\Core\Database\DatabaseConnectionException;

$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
};
$lang = dirname(__DIR__, 2) . '/src/lang';
$page = static function (\Throwable $e, bool $debug, string $accept = '') use ($lang): string {
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $accept;
    ob_start();
    ErrorPage::render($e, $lang, $debug);

    return (string) ob_get_clean();
};

$secret = new DatabaseConnectionException('SQLSTATE[HY000] [2002] user=root password=hunter2 host=10.1.2.3');
$html = $page($secret, false);
$check('database failure: explained', str_contains($html, 'Cannot connect to the database'));
$check('database failure: no password, host or SQL details', !str_contains($html, 'hunter2') && !str_contains($html, '10.1.2.3') && !str_contains($html, 'SQLSTATE'));
$check('debug mode adds the message', str_contains($page($secret, true), 'hunter2'));
$check('debug message is escaped', str_contains($page(new \RuntimeException('<script>x</script>'), true), '&lt;script&gt;'));
$check('other errors: neutral text, no message', !str_contains($page(new \RuntimeException('boom secret'), false), 'boom secret'));
$check('language by Accept-Language (uk)', str_contains($page($secret, false, 'uk,en;q=0.8'), 'Не вдалося'));
$check('language by Accept-Language (de)', str_contains($page($secret, false, 'de-DE,de;q=0.9'), 'Datenbank'));
$check('unknown language falls back to English', str_contains($page($secret, false, 'fr-FR,fr;q=0.9'), 'Cannot connect'));
$check('the page is valid UTF-8 HTML with a title', (bool) preg_match('/<title>[^<]+<\/title>/u', $html));

foreach (['en', 'uk', 'de'] as $locale) {
    $m = require "$lang/$locale/messages.php";
    $check("$locale has the four error texts", isset($m['error_db_unavailable_title'], $m['error_db_unavailable_text'], $m['error_server_title'], $m['error_server_text']));
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
