<?php

namespace App\Services;

use App\Support\CurrencyFormat;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Switching the shop to another currency, in two steps: prepare() checks the input and shows what would happen,
 * apply() does it (one transaction).
 *
 * Modes: relabel = prices keep their numbers, only the currency changes; manual / api = every price is multiplied
 * by the rate ("1 old currency = rate new currency") and rounded to the decimals of the new currency (a currency switched to without conversion is rounded only when it has fewer decimals).
 * Prices are converted where they are entered (products.base_price / base_old_price, the option adjustments);
 * SKU prices and the cached product prices are rebuilt from them, so a SKU is always base + adjustments.
 * Orders keep their own amounts and currency. Errors are translation keys.
 */
class CurrencySwitchService
{
    public const MODES = ['relabel', 'manual', 'api'];
    public const RATE_MIN = 0.000001;
    public const RATE_MAX = 100000000;
    /** Largest price DECIMAL(12, 2) holds, with a margin. */
    private const PRICE_LIMIT = '9999999999';

    public function __construct(private CurrencyService $currencies, private SettingsService $settings, private ExchangeRateClient $client, private ?CheckoutRuleService $rules = null)
    {
    }

    /** Form values (what the page shows again after an error). @return array<string,mixed> */
    public function formValues(): array
    {
        return [
            'to' => '',
            'no_convert' => true,
            'source' => 'manual',
            'rate' => '',
            'api_url' => (string) $this->settings->get('currency.api_url', ''),
            'api_path' => (string) $this->settings->get('currency.api_path', ''),
            'api_invert' => $this->settings->get('currency.api_invert') === '1',
        ];
    }

    /**
     * @param array $input raw $_POST
     * @return array{ok: bool, errors: array<string,string>, values: array<string,mixed>, plan: ?array<string,mixed>}
     */
    public function prepare(array $input): array
    {
        $text = fn (string $name): string => is_string($input[$name] ?? null) ? trim(str_replace("\0", '', $input[$name])) : '';
        $values = [
            'to' => strtoupper($text('to')),
            'no_convert' => ($input['no_convert'] ?? '') === '1',
            'source' => $text('source') === 'api' ? 'api' : 'manual',
            'rate' => $text('rate'),
            'api_url' => $text('api_url'),
            'api_path' => $text('api_path'),
            'api_invert' => ($input['api_invert'] ?? '') === '1',
        ];
        $errors = [];
        $from = $this->currencies->current();
        $to = $values['to'] !== '' ? ($this->currencies->active()[$values['to']] ?? null) : null;

        if ($values['to'] === '') {
            $errors['to'] = 'error_currency_to_required';
        } elseif ($to === null) {
            $errors['to'] = 'error_currency_to_invalid';
        } elseif ($to->code === $from->code) {
            $errors['to'] = 'error_currency_same';
        }

        $mode = $values['no_convert'] ? 'relabel' : $values['source'];
        $rate = null;
        $sourceUrl = null;

        if ($errors === [] && $mode === 'manual') {
            $rate = self::cleanRate($values['rate']);

            if ($rate === null) {
                $errors['rate'] = 'error_currency_rate_invalid';
            }
        }

        if ($errors === [] && $mode === 'api') {
            $sourceUrl = ExchangeRateClient::buildUrl($values['api_url'], $from->code, $to->code);

            if ($sourceUrl === null) {
                $errors['api_url'] = 'error_currency_url_invalid';
            } else {
                try {
                    $rate = $this->client->fetchRate($values['api_url'], $from->code, $to->code, $values['api_path'], $values['api_invert']);
                    $rate = self::cleanRate($rate);
                    $this->settings->setMany([
                        'currency.api_url' => $values['api_url'],
                        'currency.api_path' => $values['api_path'] !== '' ? $values['api_path'] : null,
                        'currency.api_invert' => $values['api_invert'] ? '1' : '0',
                    ]);
                } catch (\RuntimeException $e) {
                    $errors['api_url'] = str_starts_with($e->getMessage(), 'error_') ? $e->getMessage() : 'error_currency_api_failed';
                }

                if ($errors === [] && $rate === null) {
                    $errors['api_url'] = 'error_currency_rate_range';
                }
            }
        }

        if ($errors === [] && $rate !== null) {
            $problem = $this->guard($rate, $to->decimals);

            if ($problem !== null) {
                $errors[$mode === 'api' ? 'api_url' : 'rate'] = $problem;
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'values' => $values, 'plan' => null];
        }

        // A currency with fewer decimals than the one left rounds the prices even when nothing is converted.
        $effective = $rate ?? ($to->decimals < $from->decimals ? '1' : null);

        return [
            'ok' => true,
            'errors' => [],
            'values' => $values,
            'plan' => [
                'from' => $from,
                'to' => $to,
                'mode' => $mode,
                'rate' => $rate,
                'source_url' => $sourceUrl,
                'samples' => $effective !== null ? $this->samples($effective, $to->decimals) : [],
                'counts' => $this->counts(),
            ],
        ];
    }

    /**
     * Does the switch. $input: to, from (the currency when the plan was shown), mode, rate, source_url, confirm.
     *
     * @param array $input raw $_POST
     * @throws \RuntimeException message = translation key
     */
    public function apply(array $input, ?int $userId): void
    {
        $text = fn (string $name): string => is_string($input[$name] ?? null) ? trim(str_replace("\0", '', $input[$name])) : '';
        $mode = $text('mode');
        $toCode = strtoupper($text('to'));
        $to = $this->currencies->active()[$toCode] ?? null;
        $from = $this->currencies->current();

        if (!in_array($mode, self::MODES, true) || $to === null || $to->code === $from->code) {
            throw new \RuntimeException('error_currency_to_invalid');
        }

        if (strtoupper($text('from')) !== $from->code) {
            throw new \RuntimeException('error_currency_stale');
        }

        if (($input['confirm'] ?? '') !== '1') {
            throw new \RuntimeException('error_currency_confirm_required');
        }

        $rate = null;

        if ($mode !== 'relabel') {
            $rate = self::cleanRate($text('rate'));

            if ($rate === null || $this->guard($rate, $to->decimals) !== null) {
                throw new \RuntimeException('error_currency_rate_invalid');
            }
        }

        $sourceUrl = $mode === 'api' && $text('source_url') !== '' ? mb_substr($text('source_url'), 0, 500) : null;

        TransactionManager::transaction(function () use ($from, $to, $mode, $rate, $sourceUrl, $userId) {
            $pdo = Connection::getInstance();
            $counts = $this->counts();

            $effective = $rate ?? ($to->decimals < $from->decimals ? '1' : null);

            if ($effective !== null) {
                $this->convertPrices($effective, $to->decimals);
                // Amounts inside the rules of checkout (minimal order, fixed discounts...) follow the prices.
                $this->rules?->convertAmounts($effective, $to->decimals);
            }

            // Orders placed before the currency was recorded were placed in the currency being left.
            $orders = Connection::getQuotedTableName('orders');
            $pdo->prepare("UPDATE {$orders} SET currency = ? WHERE currency IS NULL")->execute([$from->code]);

            $this->settings->setMany([
                CurrencyService::SETTING => $to->code,
                'general.price_epoch' => date('YmdHis') . bin2hex(random_bytes(3)),
            ]);

            $log = Connection::getQuotedTableName('currency_switches');
            $pdo->prepare("INSERT INTO {$log} (from_code, to_code, mode, rate, source_url, products_updated, variants_updated, options_updated, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$from->code, $to->code, $mode, $rate, $sourceUrl, $effective !== null ? $counts['products'] : 0, $effective !== null ? $counts['variants'] : 0, $effective !== null ? $counts['options'] : 0, $userId]);
        });
    }

    /** "41,5" / "41.50" -> "41.5"; null when it is not a number in the allowed range with at most 8 decimals. */
    public static function cleanRate(string $raw): ?string
    {
        $raw = str_replace(',', '.', trim($raw));

        if (!preg_match('/^\d{1,12}(\.\d{1,8})?$/', $raw)) {
            return null;
        }

        $value = (float) $raw;

        if ($value < self::RATE_MIN || $value > self::RATE_MAX) {
            return null;
        }

        return str_contains($raw, '.') ? rtrim(rtrim($raw, '0'), '.') : $raw;
    }

    /** SQL literal of a rate that cleanRate() accepted. */
    private function literal(string $rate): string
    {
        if (!preg_match('/^\d{1,12}(\.\d{1,8})?$/', $rate)) {
            throw new \InvalidArgumentException('Invalid rate.');
        }

        return "CAST('{$rate}' AS DECIMAL(24,8))";
    }

    /** Would the rate break prices? An error key, or null. */
    private function guard(string $rate, int $digits = 2): ?string
    {
        $r = $this->literal($rate);
        $products = Connection::getQuotedTableName('products');
        $variants = Connection::getQuotedTableName('product_variants');
        $options = Connection::getQuotedTableName('product_option_values');
        $pdo = Connection::getInstance();
        $limit = self::PRICE_LIMIT;

        $tooLarge = (int) $pdo->query(
            "SELECT (SELECT COUNT(*) FROM {$products} WHERE GREATEST(price, base_price, COALESCE(old_price, 0), COALESCE(base_old_price, 0)) * {$r} > {$limit})
                  + (SELECT COUNT(*) FROM {$variants} WHERE GREATEST(price, COALESCE(old_price, 0)) * {$r} > {$limit})
                  + (SELECT COUNT(*) FROM {$options} WHERE ABS(price_delta) * {$r} > {$limit})"
        )->fetchColumn();

        if ($tooLarge > 0) {
            return 'error_currency_price_too_large';
        }

        $toZero = (int) $pdo->query(
            "SELECT (SELECT COUNT(*) FROM {$products} WHERE (base_price > 0 AND ROUND(base_price * {$r}, {$digits}) = 0) OR (base_old_price > 0 AND ROUND(base_old_price * {$r}, {$digits}) = 0))
                  + (SELECT COUNT(*) FROM {$options} WHERE price_delta <> 0 AND ROUND(price_delta * {$r}, {$digits}) = 0)"
        )->fetchColumn();

        return $toZero > 0 ? 'error_currency_price_zero' : null;
    }

    /** @return array{products: int, variants: int, options: int} */
    private function counts(): array
    {
        $pdo = Connection::getInstance();
        $count = fn (string $table): int => (int) $pdo->query('SELECT COUNT(*) FROM ' . Connection::getQuotedTableName($table))->fetchColumn();

        return ['products' => $count('products'), 'variants' => $count('product_variants'), 'options' => $count('product_option_values')];
    }

    /**
     * A few products with the price now and after the switch.
     *
     * @return array<int,array{name: string, price: string, new_price: string}>
     */
    private function samples(string $rate, int $digits = 2): array
    {
        $r = $this->literal($rate);
        $products = Connection::getQuotedTableName('products');

        return Connection::getInstance()->query(
            "SELECT name, price, ROUND(price * {$r}, {$digits}) AS new_price FROM {$products} WHERE price > 0 ORDER BY id DESC LIMIT 4"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function convertPrices(string $rate, int $digits = 2): void
    {
        $r = $this->literal($rate);
        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        $variants = Connection::getQuotedTableName('product_variants');
        $options = Connection::getQuotedTableName('product_option_values');
        $optionRows = Connection::getQuotedTableName('variant_option_values');

        // Where the prices are entered.
        $pdo->exec("UPDATE {$products} SET base_price = ROUND(base_price * {$r}, {$digits}), base_old_price = ROUND(base_old_price * {$r}, {$digits})");
        $pdo->exec("UPDATE {$options} SET price_delta = ROUND(price_delta * {$r}, {$digits})");

        // SKU price = base price + the adjustments of its options (as VariantService builds it).
        $adjustment = "COALESCE((SELECT SUM(pov.price_delta) FROM {$optionRows} vov
                                  JOIN {$options} pov ON pov.product_id = vov.product_id AND pov.attribute_id = vov.attribute_id AND pov.value_id = vov.value_id
                                 WHERE vov.variant_id = v.id), 0)";
        $pdo->exec("UPDATE {$variants} v JOIN {$products} p ON p.id = v.product_id
                       SET v.price = p.base_price + {$adjustment},
                           v.old_price = IF(p.base_old_price IS NULL, NULL, p.base_old_price + {$adjustment})");

        // products.price / old_price = the cheapest active SKU (VariantService::refreshAggregates).
        $cheapest = fn (string $column): string => "(SELECT x.{$column} FROM {$variants} x WHERE x.product_id = p.id AND x.is_active = 1 ORDER BY x.price ASC, x.id ASC LIMIT 1)";
        $pdo->exec("UPDATE {$products} p
                       SET p.price = COALESCE({$cheapest('price')}, p.base_price),
                           p.old_price = IF(EXISTS (SELECT 1 FROM {$variants} y WHERE y.product_id = p.id AND y.is_active = 1), {$cheapest('old_price')}, p.base_old_price)");
    }
}
