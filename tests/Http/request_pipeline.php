<?php

declare(strict_types=1);

/**
 * Parts of the request pipeline (src/Bootstrap): which missing addresses get a short 404 and the lists templates load on demand.
 *   php tests/Http/request_pipeline.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/src/Bootstrap/WebKernel.php';
require_once $tree . '/src/View/LazyList.php';

use App\Bootstrap\WebKernel;
use App\View\LazyList;

ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
};

$check('a missing file', WebKernel::looksLikeFile('/favicon.ico') && WebKernel::looksLikeFile('/wp-login.php'));
$check('a page', !WebKernel::looksLikeFile('/') && !WebKernel::looksLikeFile('/products/x') && !WebKernel::looksLikeFile('/v1.2/page'));

$loads = 0;
$list = new LazyList(static function () use (&$loads): array {
    $loads++;

    return ['footer' => ['a'], 'header' => ['b']];
});
$check('nothing is loaded until the list is read', $loads === 0);
$read = [];

foreach ($list as $key => $value) {
    $read[$key] = $value;
}

$check('read like an array', count($list) === 2 && isset($list['footer']) && $list['header'] === ['b'] && count($read) === 2);
$check('loaded once', $loads === 1);

$broken = new LazyList(static fn (): array => throw new \RuntimeException('no database'));
$check('a failure gives an empty list', count($broken) === 0 && $broken['footer'] === null);

try {
    $list['x'] = 1;
    $check('read only', false);
} catch (\LogicException) {
    $check('read only', true);
}

echo $failed === 0 ? "All checks passed.\n" : "{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
