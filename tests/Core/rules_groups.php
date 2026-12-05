<?php

declare(strict_types=1);

// Generic rules engine: nested groups (AND / OR), and that a malformed group never lets anything through.
// Usage: php tests/Core/rules_groups.php [tree]
$tree = rtrim((string) (realpath((string) ($argv[1] ?? dirname(__DIR__, 2))) ?: ''), '/');
require $tree . '/vendor/autoload.php';

use CoreCommerce\Core\Rules\RuleEvaluator;
use CoreCommerce\Core\Rules\RulesEngine;

$fail = 0;
$check = function (string $name, bool $expected, bool $actual) use (&$fail): void {
    if ($expected !== $actual) {
        $fail++;
        echo "FAIL $name: expected " . json_encode($expected) . ' got ' . json_encode($actual) . "\n";
    }
};

$engine = new RulesEngine(new RuleEvaluator());
$ctx = ['a' => 5, 'c' => 'DE'];
$big = ['condition' => 'a', 'operator' => '>', 'value' => 10];   // false
$small = ['condition' => 'a', 'operator' => '<', 'value' => 10]; // true
$de = ['condition' => 'c', 'operator' => '==', 'value' => 'DE']; // true

$engine->addRuleGroup('and_false', [$small, $big]);
$engine->addRuleGroup('and_true', [$small, $de]);
$engine->addRuleGroup('or_true', [$big, $de], 'OR');
$engine->addRuleGroup('or_false', [$big, $big], 'or');
$engine->addRuleGroup('bad_operator', [$small], 'XOR');
$engine->addRuleSet('nested', [$small, ['type' => 'group', 'operator' => 'OR', 'rules' => [$big, ['type' => 'group', 'operator' => 'AND', 'rules' => [$small, $de]]]]]);
$engine->addRuleSet('nested_false', [['type' => 'group', 'operator' => 'OR', 'rules' => [$big, ['type' => 'group', 'operator' => 'AND', 'rules' => [$small, $big]]]]]);
$engine->addRuleSet('no_rules_key', [['type' => 'group', 'operator' => 'AND']]);
$deep = $small;
for ($i = 0; $i < 12; $i++) {
    $deep = ['type' => 'group', 'operator' => 'AND', 'rules' => [$deep]];
}
$engine->addRuleSet('too_deep', [$deep]);

$check('AND with a false rule', false, $engine->evaluate('and_false', $ctx));
$check('AND all true', true, $engine->evaluate('and_true', $ctx));
$check('OR one true', true, $engine->evaluate('or_true', $ctx));
$check('OR (lower case) all false', false, $engine->evaluate('or_false', $ctx));
$check('unknown group operator is false', false, $engine->evaluate('bad_operator', $ctx));
$check('nested groups true', true, $engine->evaluate('nested', $ctx));
$check('nested groups false', false, $engine->evaluate('nested_false', $ctx));
$check('group without rules is false', false, $engine->evaluate('no_rules_key', $ctx));
$check('too deep is false', false, $engine->evaluate('too_deep', $ctx));
$check('flat rules still work', true, $engine->evaluate('and_true', $ctx) && !$engine->evaluate('and_false', $ctx));

echo $fail === 0 ? "OK\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
