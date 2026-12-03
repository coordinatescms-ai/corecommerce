<?php

declare(strict_types=1);

// Request / ParameterBag: the new typed getters must give exactly what the old inline expressions gave
// for every kind of input (text, empty, digits, arrays, numbers, null). Usage: php tests/Support/request_bag.php [tree]
$tree = rtrim((string) (realpath((string) ($argv[1] ?? dirname(__DIR__, 2))) ?: ''), '/');
require $tree . '/vendor/autoload.php';

use CoreCommerce\Core\Http\ParameterBag;
use CoreCommerce\Core\Http\Request;

$fail = 0;
$n = 0;
$check = function (string $name, mixed $old, mixed $new) use (&$fail, &$n): void {
    $n++;
    if ($old !== $new) {
        $fail++;
        echo "FAIL $name: old=" . json_encode($old) . ' new=' . json_encode($new) . "\n";
    }
};

$values = ['/x', '//x', 'new', '/admin/featured/1', 'a,b,a', 'abc', '', '0', '1', '15', '007', '1234567', '123456789012', ' 5', '-3', '1.5', 'on', "a\x00b\n c", 'Ünï', ['x'], [], 7, null, true];

foreach ($values as $i => $v) {
    $get = ['k' => $v];
    $bag = new ParameterBag($get);
    $absent = new ParameterBag([]);

    // is_string($_GET['k'] ?? null) ? $_GET['k'] : ''
    $check("string#$i", is_string($get['k'] ?? null) ? $get['k'] : '', $bag->string('k'));
    // ctype_digit page pattern (<= 6 digits) and the delivery one (<= 9)
    $check("digits6#$i", is_string($get['k'] ?? null) && ctype_digit($get['k']) && strlen($get['k']) <= 6 ? (int) $get['k'] : 1, $bag->digits('k'));
    $check("digits9#$i", is_string($get['k'] ?? null) && ctype_digit($get['k']) && strlen($get['k']) <= 9 ? (int) $get['k'] : 0, $bag->digits('k', 0, 9));
    // ($_POST['remember'] ?? '') === '1'
    $check("flag#$i", ($get['k'] ?? '') === '1', $bag->string('k') === '1');
    // array passed whole / filtered
    $check("all#$i", $get, $bag->all());
    $check("strings#$i", array_filter($get, 'is_string'), $bag->strings());
    // is_array($_POST['k'] ?? null) ? $_POST['k'] : []
    $check("array#$i", is_array($get['k'] ?? null) ? $get['k'] : [], $bag->array('k'));
    $check("get#$i", $get['k'] ?? null, $bag->get('k'));
    $check("trim_sub#$i", is_string($get['k'] ?? null) ? mb_substr(trim($get['k']), 0, 5) : '', mb_substr(trim($bag->string('k')), 0, 5));
    $check("sub_trim#$i", is_string($get['k'] ?? null) ? trim(mb_substr($get['k'], 0, 5)) : '', trim(mb_substr($bag->string('k'), 0, 5)));
    $check("lower#$i", is_string($get['k'] ?? null) ? strtolower(trim($get['k'])) : '', strtolower(trim($bag->string('k'))));
    $check("amount#$i", trim(is_string($get['k'] ?? null) ? str_replace(',', '.', $get['k']) : ''), trim(str_replace(',', '.', $bag->string('k'))));
    $check("string_default#$i", is_string($get['k'] ?? null) ? $get['k'] : 'dflt', $bag->string('k', 'dflt'));
    // oneOf == is_string && in_array(strict) ? value : default
    $list = ['new', 'done', '15'];
    $check("oneOf#$i", is_string($get['k'] ?? null) && in_array($get['k'], $list, true) ? $get['k'] : null, $bag->oneOf('k', $list, null));
    $check("oneOf_empty#$i", is_string($get['k'] ?? null) && in_array($get['k'], $list, true) ? $get['k'] : '', $bag->oneOf('k', $list));
    // nullableString == is_string ? v : null
    $check("nullableString#$i", is_string($get['k'] ?? null) ? $get['k'] : null, $bag->nullableString('k'));
    // toInt == (int) ($x ?? d) for scalars (arrays give the default)
    if (!is_array($v)) {
        $check("toInt#$i", (int) ($get['k'] ?? 7), $bag->toInt('k', 7));
    }
    // digits without a length cap, wrapped in max/min like the Mailer / Prom pages
    $check("digitsMax2#$i", is_int($v) ? 1 : (@ctype_digit((string) ($get['k'] ?? '')) ? max(1, (int) $get['k']) : 1), is_int($v) ? 1 : max(1, $bag->digits('k', 1, PHP_INT_MAX)));
    $check("promPage#$i", is_string($get['k'] ?? null) && ctype_digit($get['k']) ? max(1, min(100000, (int) $get['k'])) : 1, max(1, min(100000, $bag->digits('k', 1, PHP_INT_MAX))));
    $pages = 3;
    $check("dhlPage#$i", is_string($get['k'] ?? null) && ctype_digit($get['k']) && strlen($get['k']) <= 6 ? min($pages, max(1, (int) $get['k'])) : 1, $bag->digits('k', -1, 6) >= 0 ? min($pages, max(1, $bag->digits('k', 0, 6))) : 1);
    $pages = 0;
    $check("dhlPage0#$i", is_string($get['k'] ?? null) && ctype_digit($get['k']) && strlen($get['k']) <= 6 ? min($pages, max(1, (int) $get['k'])) : 1, $bag->digits('k', -1, 6) >= 0 ? min($pages, max(1, $bag->digits('k', 0, 6))) : 1);
    // local path style: is_string && starts with "/" && not "//"
    $check("localPath#$i", is_string($get['k'] ?? null) && str_starts_with($get['k'], '/') && !str_starts_with($get['k'], '//') ? $get['k'] : '', str_starts_with($bag->string('k'), '/') && !str_starts_with($bag->string('k'), '//') ? $bag->string('k') : '');
    // ?status= filter
    $check("filter#$i", is_string($get['k'] ?? null) && in_array($get['k'], $list, true) ? '?status=' . $get['k'] : '', ($bag->oneOf('k', $list, null) !== null ? '?status=' . $bag->string('k') : ''));
    // explode-style: only when a string was sent
    $check("codes#$i", is_string($get['k'] ?? null) ? array_slice(array_unique(explode(',', $get['k'])), 0, 8) : [], $bag->nullableString('k') !== null ? array_slice(array_unique(explode(',', $bag->string('k'))), 0, 8) : []);
    // isset
    $check("isset#$i", isset($get['k']), $bag->get('k') !== null);
    $check("absent string", '', $absent->string('k'));
    $check("has#$i", array_key_exists('k', $get), $bag->has('k'));
}

// the delivery "q" expression, old vs new
foreach (["  a\x01b\n c ", str_repeat('я', 100), '', ['x'], null] as $i => $q) {
    $get = ['q' => $q];
    $old = is_string($get['q'] ?? null) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $get['q']) ?? ''), 0, 60) : '';
    $new = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (new ParameterBag($get))->string('q')) ?? ''), 0, 60);
    $check("delivery_q#$i", $old, $new);
}

// request method / ajax header
foreach ([['REQUEST_METHOD' => 'POST'], ['REQUEST_METHOD' => 'GET'], ['REQUEST_METHOD' => 'post'], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], ['HTTP_X_REQUESTED_WITH' => 'x']] as $i => $srv) {
    $r = new Request([], [], $srv);
    $check("isPost#$i", ($srv['REQUEST_METHOD'] ?? '') === 'POST', $r->isPost() && ($srv['REQUEST_METHOD'] ?? '') === 'POST');
    $check("ajax#$i", ($srv['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest', $r->header('X-Requested-With') === 'XMLHttpRequest');
}

// typed getters never raise and never return a wrong type
$b = new ParameterBag(['a' => ['x'], 'n' => '42', 'f' => 'on', 'neg' => '-7', 'bad' => '4x']);
$check('int ok', 42, $b->int('n'));
$check('int neg', -7, $b->int('neg'));
$check('int bad->default', 9, $b->int('bad', 9));
$check('int array->default', 3, $b->int('a', 3));
$check('bool on', true, $b->bool('f'));
$check('bool array', false, $b->bool('a'));
$check('array ok', ['x'], $b->array('a'));
$check('array text->default', [], $b->array('n'));

// fromGlobals reflects the current state of the globals
$_GET = ['z' => '1'];
$check('fromGlobals', '1', Request::fromGlobals()->query->string('z'));
$_GET = [];

// guard against a vacuous run
if ($n < 400) {
    echo "too few checks: $n\n";
    $fail++;
}
echo $fail === 0 ? "All passed ($n checks)\n" : "$fail FAILED of $n\n";
exit($fail === 0 ? 0 : 1);
