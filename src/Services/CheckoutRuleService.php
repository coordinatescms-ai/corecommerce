<?php

namespace App\Services;

use App\Checkout\Action;
use App\Checkout\Condition;
use App\Checkout\Rule;
use App\Delivery\IsoCountries;
use App\Support\Money;
use App\Tax\RegionCatalog;
use CoreCommerce\Core\Database\Connection;

/**
 * Rules of checkout (table checkout_rules): storing, validating what the admin typed, and turning rows into App\Checkout\Rule.
 *
 * Form rows (what is typed, and what is shown again after an error):
 *   condition: ['field', 'op', 'value'] — value is text: "49.90", "3", "UA, PL", "guest", a method id;
 *   action:    ['type', 'value', 'included'].
 * Errors are translation keys: general ones under "name" / "priority" / "match_mode" / "actions" / "conditions",
 * and one per row under "c<N>" / "a<N>" (N counts from 0).
 */
class CheckoutRuleService
{
    public const NAME_MAX = 150;
    public const PRIORITY_MAX = 9999;
    public const MAX_CONDITIONS = 10;
    public const MAX_ACTIONS = 10;
    public const MAX_COUNTRIES = 50;
    public const DEFAULT_PRIORITY_STEP = 10;

    /** @var Rule[]|null */
    private ?array $enabled = null;

    public function __construct(
        private ?CurrencyService $currencies = null,
        private ?PaymentMethodService $payments = null,
        private ?DeliveryMethodService $deliveries = null,
        private ?\Closure $currentLocale = null,
        private ?\Closure $enabledLocales = null,
    ) {
    }

    /** @return string[] languages enabled in the shop: the name of a rule is entered for each of them */
    public function locales(): array
    {
        $list = $this->enabledLocales !== null ? (array) ($this->enabledLocales)() : [];

        return array_values(array_filter($list, fn ($l): bool => is_string($l) && preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $l) === 1));
    }

    /** The column name_i18n exists (the migration is applied); without it only the base name is kept. */
    private function hasNamesColumn(): bool
    {
        static $has = null;

        if ($has === null) {
            try {
                $table = Connection::getQuotedTableName('checkout_rules');
                $has = Connection::getInstance()->query("SHOW COLUMNS FROM {$table} LIKE 'name_i18n'")->fetch() !== false;
            } catch (\PDOException) {
                $has = false;
            }
        }

        return $has;
    }

    /** @return array<int,array<string,mixed>> every rule, in the order they are looked at */
    public function all(): array
    {
        $table = Connection::getQuotedTableName('checkout_rules');
        $rows = Connection::getInstance()->query("SELECT * FROM {$table} ORDER BY priority, id")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => $this->hydrate($row), $rows);
    }

    public function find(int $id): ?array
    {
        $table = Connection::getQuotedTableName('checkout_rules');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /** The rules the engine works with: enabled and readable. @return Rule[] */
    public function enabledRules(): array
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        $this->enabled = [];

        try {
            foreach ($this->all() as $rule) {
                if ($rule['is_enabled'] && !$rule['broken']) {
                    $this->enabled[] = $this->toRule($rule);
                }
            }
        } catch (\PDOException $e) {
            // The migration is not applied yet: checkout works without rules.
            error_log('Checkout rules are not available: ' . $e->getMessage());
        }

        return $this->enabled;
    }

    public function refresh(): void
    {
        $this->enabled = null;
    }

    /** @return array{name:string,priority:string,match:string,stop:bool,is_enabled:bool,conditions:array,actions:array} values of the empty form */
    public function emptyValues(): array
    {
        $table = Connection::getQuotedTableName('checkout_rules');
        $next = (int) Connection::getInstance()->query("SELECT COALESCE(MAX(priority), 0) FROM {$table}")->fetchColumn() + self::DEFAULT_PRIORITY_STEP;

        return [
            'name' => '', 'names' => [], 'priority' => (string) min($next, self::PRIORITY_MAX), 'match' => Rule::ALL, 'stop' => false, 'is_enabled' => true,
            'conditions' => [], 'actions' => [['type' => Action::DISCOUNT_PERCENT, 'value' => '']],
        ];
    }

    /** A stored rule as form values (text the admin would type). */
    public function formValues(array $rule): array
    {
        return [
            'name' => $rule['name'], 'names' => $rule['names'], 'priority' => (string) $rule['priority'], 'match' => $rule['match'], 'stop' => $rule['stop'], 'is_enabled' => $rule['is_enabled'],
            'conditions' => array_map(fn (array $c): array => ['field' => $c['field'], 'op' => $c['op'], 'value' => in_array($c['field'], [Condition::COUNTRY, Condition::REGION], true) ? array_values((array) $c['value']) : $this->valueText($c['field'], $c['value'])], $rule['conditions']),
            'actions' => array_map(fn (array $a): array => ['type' => $a['type'], 'value' => $this->valueText($a['type'], $a['value'], Action::TYPES[$a['type']] ?? 'none')], $rule['actions']),
        ];
    }

    /**
     * Creates ($id = null) or updates a rule from what the form sent.
     *
     * @param array $input raw $_POST
     * @return array{saved: bool, id: ?int, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(?int $id, array $input): array
    {
        $errors = [];
        $params = [];
        $text = fn (mixed $v): string => trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', is_string($v) ? $v : '') ?? '');

        $values = [
            'name' => preg_replace('/\s+/u', ' ', $text($input['name'] ?? '')) ?? '',
            'names' => [],
            'priority' => $text($input['priority'] ?? ''),
            'match' => $text($input['match_mode'] ?? '') === Rule::ANY ? Rule::ANY : Rule::ALL,
            'stop' => !empty($input['stop_after']),
            'is_enabled' => !empty($input['is_enabled']),
            'conditions' => [],
            'actions' => [],
        ];

        if ($id !== null && $this->find($id) === null) {
            return ['saved' => false, 'id' => $id, 'errors' => ['name' => 'error_checkout_rule_not_found'], 'params' => [], 'values' => $values];
        }

        if ($values['name'] === '') {
            $errors['name'] = 'error_checkout_name_required';
        } elseif (mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = 'error_checkout_too_long';
            $params['name'] = ['max' => self::NAME_MAX];
        }

        $namesInput = is_array($input['name_i18n'] ?? null) ? $input['name_i18n'] : [];

        foreach ($this->locales() as $locale) {
            $one = preg_replace('/\s+/u', ' ', $text($namesInput[$locale] ?? '')) ?? '';

            if ($one === '') {
                continue;
            }

            $values['names'][$locale] = $one;

            if (mb_strlen($one) > self::NAME_MAX) {
                $errors['name_i18n.' . $locale] = 'error_checkout_too_long';
                $params['name_i18n.' . $locale] = ['max' => self::NAME_MAX];
            }
        }

        if (!preg_match('/^\d{1,4}$/', $values['priority']) || (int) $values['priority'] > self::PRIORITY_MAX) {
            $errors['priority'] = 'error_checkout_priority_invalid';
            $params['priority'] = ['max' => self::PRIORITY_MAX];
        }

        $conditions = [];
        $rows = is_array($input['conditions'] ?? null) ? array_values($input['conditions']) : [];

        if (count($rows) > self::MAX_CONDITIONS) {
            $errors['conditions'] = 'error_checkout_too_many';
            $params['conditions'] = ['max' => self::MAX_CONDITIONS];
            $rows = array_slice($rows, 0, self::MAX_CONDITIONS);
        }

        foreach ($rows as $i => $row) {
            $row = is_array($row) ? $row : [];
            $field = $text($row['field'] ?? '');
            $op = $text($row['op'] ?? '');
            // A country condition sends a list (a multiple select); every other one sends one text.
            $raw = in_array($field, [Condition::COUNTRY, Condition::REGION], true) && is_array($row['value'] ?? null)
                ? array_values(array_map(fn ($c): string => strtoupper($text($c)), $row['value']))
                : $text($row['value'] ?? '');
            $values['conditions'][$i] = ['field' => $field, 'op' => $op, 'value' => $raw];

            if (!isset(Condition::FIELDS[$field]) || !in_array($op, Condition::FIELDS[$field], true)) {
                $errors["c{$i}"] = 'error_checkout_row_invalid';
                continue;
            }

            [$clean, $error] = $this->parseConditionValue($field, $raw);

            if ($error !== null) {
                $errors["c{$i}"] = $error;
                continue;
            }

            $conditions[] = ['field' => $field, 'op' => $op, 'value' => $clean];
        }

        $actions = [];
        $rows = is_array($input['actions'] ?? null) ? array_values($input['actions']) : [];

        if (count($rows) > self::MAX_ACTIONS) {
            $errors['actions'] = 'error_checkout_too_many';
            $params['actions'] = ['max' => self::MAX_ACTIONS];
            $rows = array_slice($rows, 0, self::MAX_ACTIONS);
        } elseif ($rows === []) {
            $errors['actions'] = 'error_checkout_actions_required';
        }

        foreach ($rows as $i => $row) {
            $row = is_array($row) ? $row : [];
            $type = $text($row['type'] ?? '');
            $raw = $text($row['value'] ?? '');
            $values['actions'][$i] = ['type' => $type, 'value' => $raw];

            if (!isset(Action::TYPES[$type])) {
                $errors["a{$i}"] = 'error_checkout_row_invalid';
                continue;
            }

            [$clean, $error] = $this->parseActionValue($type, $raw);

            if ($error !== null) {
                $errors["a{$i}"] = $error;
                continue;
            }

            $actions[] = ['type' => $type, 'value' => $clean];
        }

        if ($errors !== []) {
            return ['saved' => false, 'id' => $id, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $table = Connection::getQuotedTableName('checkout_rules');
        $pdo = Connection::getInstance();
        $args = [$values['name'], $values['is_enabled'] ? 1 : 0, (int) $values['priority'], $values['match'], $values['stop'] ? 1 : 0, json_encode($conditions), json_encode($actions)];

        if ($this->hasNamesColumn()) {
            // Names of the languages that are not enabled any more stay in the column: they come back if the language is enabled again.
            $old = $id !== null ? ($this->find($id)['names'] ?? []) : [];
            $kept = array_diff_key($old, array_flip($this->locales()));
            $names = array_merge($kept, $values['names']);
            $args = [$values['name'], $names !== [] ? json_encode($names, JSON_UNESCAPED_UNICODE) : null, ...array_slice($args, 1)];

            if ($id === null) {
                $pdo->prepare("INSERT INTO {$table} (name, name_i18n, is_enabled, priority, match_mode, stop_after, conditions, actions) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")->execute($args);
                $id = (int) $pdo->lastInsertId();
            } else {
                $pdo->prepare("UPDATE {$table} SET name = ?, name_i18n = ?, is_enabled = ?, priority = ?, match_mode = ?, stop_after = ?, conditions = ?, actions = ? WHERE id = ?")->execute([...$args, $id]);
            }
        } elseif ($id === null) {
            $pdo->prepare("INSERT INTO {$table} (name, is_enabled, priority, match_mode, stop_after, conditions, actions) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute($args);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare("UPDATE {$table} SET name = ?, is_enabled = ?, priority = ?, match_mode = ?, stop_after = ?, conditions = ?, actions = ? WHERE id = ?")->execute([...$args, $id]);
        }

        $this->refresh();

        return ['saved' => true, 'id' => $id, 'errors' => [], 'params' => [], 'values' => $values];
    }

    public function delete(int $id): bool
    {
        $table = Connection::getQuotedTableName('checkout_rules');
        $stmt = Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $this->refresh();

        return $stmt->rowCount() > 0;
    }

    /**
     * The shop currency is being switched by $rate ("1 old = rate new", as CurrencySwitchService): the amounts inside the rules
     * (subtotal conditions, minimal order, fixed discounts and fees) follow, rounded to $digits decimals of the new currency.
     * Call inside the transaction of the switch.
     */
    public function convertAmounts(string $rate, int $digits): void
    {
        $table = Connection::getQuotedTableName('checkout_rules');
        $pdo = Connection::getInstance();
        $factor = (float) $rate;
        $digits = max(0, min(2, $digits));
        $convert = static function (mixed $cents) use ($factor, $digits): int {
            $major = round(((int) $cents) / 100 * $factor, $digits);

            return max((int) round(10 ** (2 - $digits)), min(Money::MAX_CENTS, (int) round($major * 100)));
        };

        foreach ($pdo->query("SELECT id, conditions, actions FROM {$table}")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $conditions = json_decode((string) $row['conditions'], true);
            $actions = json_decode((string) $row['actions'], true);

            if (!is_array($conditions) || !is_array($actions)) {
                continue;
            }

            foreach ($conditions as &$c) {
                if (($c['field'] ?? '') === Condition::SUBTOTAL) {
                    $c['value'] = $convert($c['value'] ?? 0);
                }
            }
            unset($c);

            foreach ($actions as &$a) {
                if (in_array($a['type'] ?? '', [Action::MIN_ORDER, Action::DISCOUNT_FIXED, Action::FEE_FIXED], true)) {
                    $a['value'] = $convert($a['value'] ?? 0);
                }
            }
            unset($a);

            $pdo->prepare("UPDATE {$table} SET conditions = ?, actions = ? WHERE id = ?")->execute([json_encode($conditions), json_encode($actions), (int) $row['id']]);
        }

        $this->refresh();
    }

    /** @return array{0: mixed, 1: ?string} clean value and an error key */
    private function parseConditionValue(string $field, string|array $raw): array
    {
        return match ($field) {
            Condition::SUBTOTAL => is_string($raw) ? $this->money($raw) : [null, 'error_checkout_amount_invalid'],
            Condition::QUANTITY => is_string($raw) && preg_match('/^\d{1,6}$/', $raw) && (int) $raw > 0 ? [(int) $raw, null] : [null, 'error_checkout_quantity_invalid'],
            Condition::COUNTRY => $this->countries($raw),
            Condition::REGION => $this->regions($raw),
            Condition::CUSTOMER => is_string($raw) && in_array($raw, ['guest', 'user'], true) ? [$raw, null] : [null, 'error_checkout_row_invalid'],
            Condition::DELIVERY => is_string($raw) ? $this->method($raw, $this->deliveryFinder()) : [null, 'error_checkout_method_invalid'],
            Condition::PAYMENT => is_string($raw) ? $this->method($raw, $this->paymentFinder()) : [null, 'error_checkout_method_invalid'],
            default => [null, 'error_checkout_row_invalid'],
        };
    }

    /** @return array{0: mixed, 1: ?string} */
    private function parseActionValue(string $type, string $raw): array
    {
        return match (Action::TYPES[$type]) {
            'money' => $this->money($raw),
            'percent' => $this->percent($raw),
            'method' => $this->method($raw, $type === Action::HIDE_DELIVERY ? $this->deliveryFinder() : $this->paymentFinder()),
            default => [null, null],
        };
    }

    /** @return array{0: ?int, 1: ?string} */
    private function money(string $raw): array
    {
        $digits = $this->currencies?->current()->decimals ?? 2;
        $raw = Money::clean($raw);

        if (!preg_match(Money::pattern($digits), $raw)) {
            return [null, 'error_checkout_amount_invalid'];
        }

        $cents = Money::cents($raw);

        return $cents > 0 && $cents <= Money::MAX_CENTS ? [$cents, null] : [null, 'error_checkout_amount_invalid'];
    }

    /** "10", "10,5", "7.25" -> basis points. @return array{0: ?int, 1: ?string} */
    private function percent(string $raw): array
    {
        if (!preg_match('/^(\d{1,3})(?:[.,](\d{1,2}))?$/', $raw, $m)) {
            return [null, 'error_checkout_percent_invalid'];
        }

        $bp = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $bp > 0 && $bp <= 10000 ? [$bp, null] : [null, 'error_checkout_percent_invalid'];
    }

    /** @param string|string[] $raw regions as "US-CA" @return array{0: ?string[], 1: ?string} */
    private function regions(string|array $raw): array
    {
        $list = is_array($raw) ? $raw : (preg_split('/[\s,;]+/', strtoupper($raw)) ?: []);
        $codes = array_values(array_unique(array_filter($list, fn (string $c): bool => $c !== '')));

        if ($codes === [] || count($codes) > 300) {
            return [null, 'error_checkout_region_invalid'];
        }

        foreach ($codes as $code) {
            if (!RegionCatalog::isQualified($code)) {
                return [null, 'error_checkout_region_invalid'];
            }
        }

        return [$codes, null];
    }

    /** @param string|string[] $raw a list (the drop-down) or text "UA, PL" @return array{0: ?string[], 1: ?string} */
    private function countries(string|array $raw): array
    {
        $list = is_array($raw) ? $raw : (preg_split('/[\s,;]+/', strtoupper($raw)) ?: []);
        $codes = array_values(array_unique(array_filter($list, fn (string $c): bool => $c !== '')));

        if ($codes === [] || count($codes) > self::MAX_COUNTRIES) {
            return [null, 'error_checkout_country_invalid'];
        }

        foreach ($codes as $code) {
            if (!preg_match('/^[A-Z]{2}$/', $code) || !IsoCountries::isValid($code)) {
                return [null, 'error_checkout_country_invalid'];
            }
        }

        return [$codes, null];
    }

    private function deliveryFinder(): ?\Closure
    {
        return $this->deliveries !== null ? $this->deliveries->find(...) : null;
    }

    private function paymentFinder(): ?\Closure
    {
        return $this->payments !== null ? $this->payments->find(...) : null;
    }

    /** @return array{0: ?int, 1: ?string} */
    private function method(string $raw, ?\Closure $find): array
    {
        if (!preg_match('/^\d{1,10}$/', $raw) || (int) $raw < 1) {
            return [null, 'error_checkout_method_invalid'];
        }

        return $find !== null && $find((int) $raw) === null ? [null, 'error_checkout_method_invalid'] : [(int) $raw, null];
    }

    /** A clean value as the admin would type it. */
    private function valueText(string $key, mixed $value, ?string $kind = null): string
    {
        $kind ??= match ($key) {
            Condition::SUBTOTAL => 'money', Condition::QUANTITY => 'int', Condition::COUNTRY => 'list', Condition::REGION => 'list',
            Condition::CUSTOMER => 'text', default => 'method',
        };
        $digits = $this->currencies?->current()->decimals ?? 2;

        return match ($kind) {
            'money' => number_format(((int) $value) / 100, $digits, '.', ''),
            'percent' => rtrim(rtrim(number_format(((int) $value) / 100, 2, '.', ''), '0'), '.'),
            'list' => implode(', ', (array) $value),
            'none' => '',
            default => (string) $value,
        };
    }

    private function hydrate(array $row): array
    {
        $conditions = json_decode((string) $row['conditions'], true);
        $actions = json_decode((string) $row['actions'], true);
        $broken = !is_array($conditions) || !is_array($actions);

        if ($broken) {
            error_log('Checkout rule #' . $row['id'] . ' is unreadable and is skipped.');
        }

        $cleanConditions = $broken ? [] : array_values(array_filter(array_map(
            fn ($c): ?array => is_array($c) && isset($c['field'], $c['op']) ? ['field' => (string) $c['field'], 'op' => (string) $c['op'], 'value' => $c['value'] ?? null] : null,
            $conditions
        )));
        $cleanActions = $broken ? [] : array_values(array_filter(array_map(
            fn ($a): ?array => is_array($a) && isset($a['type']) && isset(Action::TYPES[$a['type']]) ? ['type' => (string) $a['type'], 'value' => $a['value'] ?? null] : null,
            $actions
        )));

        // A rule that lost a row must not run: without a condition it would apply to everybody.
        // (An action of a type that does not exist any more — the old "tax" action — is simply dropped: taxes live in their own settings now.)
        $readableActions = $broken ? 0 : count(array_filter($actions, fn ($a): bool => is_array($a) && isset($a['type'])));

        if (!$broken && (count($cleanConditions) !== count($conditions) || $readableActions !== count($actions))) {
            $broken = true;
            error_log('Checkout rule #' . $row['id'] . ' has an unreadable row and is skipped.');
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'names' => $this->decodeNames($row['name_i18n'] ?? null),
            'is_enabled' => (int) $row['is_enabled'] === 1,
            'priority' => (int) $row['priority'],
            'match' => $row['match_mode'] === Rule::ANY ? Rule::ANY : Rule::ALL,
            'stop' => (int) $row['stop_after'] === 1,
            'broken' => $broken,
            'conditions' => $cleanConditions,
            'actions' => $cleanActions,
        ];
    }

    /** @return array<string,string> locale => name */
    private function decodeNames(mixed $json): array
    {
        $data = is_string($json) && $json !== '' ? json_decode($json, true, 4) : null;
        $names = [];

        foreach (is_array($data) ? $data : [] as $locale => $name) {
            if (is_string($locale) && is_string($name) && trim($name) !== '') {
                $names[$locale] = $name;
            }
        }

        return $names;
    }

    /** The name the buyer sees: the one of the current language, otherwise the base name. */
    private function nameFor(array $rule): string
    {
        $locale = $this->currentLocale !== null ? (string) ($this->currentLocale)() : '';

        return $rule['names'][$locale] ?? $rule['name'];
    }

    private function toRule(array $rule): Rule
    {
        return new Rule(
            $rule['id'],
            $this->nameFor($rule),
            $rule['priority'],
            $rule['match'],
            array_map(fn (array $c): Condition => new Condition($c['field'], $c['op'], $c['value']), $rule['conditions']),
            array_map(fn (array $a): Action => new Action($a['type'], is_numeric($a['value']) ? (int) $a['value'] : null), $rule['actions']),
            $rule['stop']
        );
    }
}
