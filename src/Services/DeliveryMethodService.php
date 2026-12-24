<?php

declare(strict_types=1);

namespace App\Services;

use App\Delivery\CarrierRegistry;
use App\Support\Money;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/** Delivery methods the shop offers (table delivery_methods). A method = a name for the buyer + a carrier (strategy) + a flat price. */
class DeliveryMethodService
{
    public const NAME_MAX = 150;
    public const DESCRIPTION_MAX = 500;
    public const ADDRESS_MAX = 500;
    public const SORT_MAX = 9999;
    public const PICKUP_CARRIER = 'pickup';

    public function __construct(private CarrierRegistry $carriers, private ?CurrencyService $currencies = null, private ?TranslationForm $translations = null)
    {
    }

    /** @return array<int,array<string,mixed>> all methods in the buyer's order; `carrier_available` tells whether the carrier plugin is active */
    public function all(): array
    {
        $table = Connection::getQuotedTableName('delivery_methods');
        $rows = Connection::getInstance()->query("SELECT * FROM {$table} ORDER BY sort_order, id")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => $this->hydrate($row), $rows);
    }

    /** Enabled methods whose carrier is available (and delivers to $country, when given). */
    public function available(?string $country = null): array
    {
        return array_values(array_filter($this->all(), function (array $m) use ($country): bool {
            if (!$m['is_enabled'] || !$m['carrier_available']) {
                return false;
            }

            $countries = $this->carriers->get($m['carrier'])->countries();

            return $country === null || $countries === [] || in_array($country, $countries, true);
        }));
    }

    public function find(int $id): ?array
    {
        $table = Connection::getQuotedTableName('delivery_methods');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /** @return array{name:string,description:string,carrier:string,pickup_address:string,price:string,sort_order:string,is_enabled:bool} */
    public function emptyValues(): array
    {
        $table = Connection::getQuotedTableName('delivery_methods');
        $next = (int) Connection::getInstance()->query("SELECT COALESCE(MAX(sort_order), 0) FROM {$table}")->fetchColumn() + 1;

        return ['name' => '', 'description' => '', 'carrier' => self::PICKUP_CARRIER, 'pickup_address' => '', 'price' => '0.00', 'sort_order' => (string) min($next, self::SORT_MAX), 'is_enabled' => true];
    }

    /**
     * Creates ($id = null) or updates a method.
     *
     * @return array{saved: bool, id: ?int, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(?int $id, array $input): array
    {
        $errors = [];
        $params = [];
        $text = fn (string $key): string => trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', is_string($input[$key] ?? null) ? $input[$key] : '') ?? '');
        $values = [
            'name' => $text('name'),
            'description' => $text('description'),
            'carrier' => $text('carrier'),
            'pickup_address' => $text('pickup_address'),
            'price' => Money::clean(is_string($input['price'] ?? null) ? $input['price'] : ''),
            'sort_order' => trim(is_string($input['sort_order'] ?? null) ? $input['sort_order'] : ''),
            'is_enabled' => !empty($input['is_enabled']),
        ];

        if ($values['name'] === '') {
            $errors['name'] = 'error_delivery_name_required';
        } elseif (mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = 'error_delivery_too_long';
            $params['name'] = ['max' => self::NAME_MAX];
        }

        if (mb_strlen($values['description']) > self::DESCRIPTION_MAX) {
            $errors['description'] = 'error_delivery_too_long';
            $params['description'] = ['max' => self::DESCRIPTION_MAX];
        }

        $current = $id !== null ? $this->find($id) : null;

        if ($id !== null && $current === null) {
            return ['saved' => false, 'id' => $id, 'errors' => ['name' => 'error_delivery_not_found'], 'params' => [], 'values' => $values];
        }

        // An unavailable carrier (its plugin is off) can be kept as it is, but cannot be chosen for another method.
        $keepsCarrier = $current !== null && $current['carrier'] === $values['carrier'];

        if (!$this->carriers->has($values['carrier']) && !$keepsCarrier) {
            $errors['carrier'] = 'error_delivery_carrier_invalid';
        }

        if (mb_strlen($values['pickup_address']) > self::ADDRESS_MAX) {
            $errors['pickup_address'] = 'error_delivery_too_long';
            $params['pickup_address'] = ['max' => self::ADDRESS_MAX];
        } elseif ($values['carrier'] === self::PICKUP_CARRIER && $values['pickup_address'] === '') {
            $errors['pickup_address'] = 'error_delivery_pickup_address_required';
        }

        $cents = 0;

        if (!preg_match(Money::pattern($this->currencies?->current()->decimals ?? 2), $values['price'])) {
            $errors['price'] = 'error_delivery_price_invalid';
        } else {
            $cents = Money::cents($values['price']);
            $values['price'] = Money::format($cents);
        }

        if (!preg_match('/^\d{1,4}$/', $values['sort_order']) || (int) $values['sort_order'] > self::SORT_MAX) {
            $errors['sort_order'] = 'error_delivery_sort_invalid';
            $params['sort_order'] = ['max' => self::SORT_MAX];
        }

        $translations = $this->translations?->clean(TranslationSchema::DELIVERY_METHOD, $input['translations'] ?? null) ?? ['rows' => [], 'errors' => []];
        $values['translations'] = $translations['rows'];

        if ($translations['errors'] !== []) {
            $errors['translations'] = $translations['errors'];
        }

        if ($errors !== []) {
            return ['saved' => false, 'id' => $id, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $table = Connection::getQuotedTableName('delivery_methods');
        $pdo = Connection::getInstance();
        $args = [
            $values['name'], $values['description'] !== '' ? $values['description'] : null, $values['carrier'],
            $values['pickup_address'] !== '' ? $values['pickup_address'] : null, $values['price'], (int) $values['sort_order'], $values['is_enabled'] ? 1 : 0,
        ];

        TransactionManager::transaction(function () use ($pdo, $table, $args, $translations, &$id): void {
            if ($id === null) {
                $pdo->prepare("INSERT INTO {$table} (name, description, carrier, pickup_address, price, sort_order, is_enabled) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute($args);
                $id = (int) $pdo->lastInsertId();
            } else {
                $pdo->prepare("UPDATE {$table} SET name = ?, description = ?, carrier = ?, pickup_address = ?, price = ?, sort_order = ?, is_enabled = ? WHERE id = ?")->execute([...$args, $id]);
            }

            if ($translations['rows'] !== []) {
                $this->translations?->save(TranslationSchema::DELIVERY_METHOD, $id, $translations['rows']);
            }
        });

        return ['saved' => true, 'id' => $id, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /** The delivery method that represents a plugin's carrier on its card (the first one of that carrier), or null when none exists yet. */
    public function forCarrier(string $code): ?array
    {
        foreach ($this->all() as $method) {
            if ($method['carrier'] === $code) {
                return $method;
            }
        }

        return null;
    }

    /**
     * Saves the method of a plugin carrier's card: creates it on the first save, updates it afterwards.
     * $input keys: method_name, method_description, method_price, method_sort_order, method_is_enabled.
     *
     * @return array{saved: bool, id: ?int, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function saveForCarrier(string $code, array $input): array
    {
        $existing = $this->forCarrier($code);
        $result = $this->save($existing['id'] ?? null, [
            'name' => $input['method_name'] ?? '',
            'description' => $input['method_description'] ?? '',
            'carrier' => $code,
            'pickup_address' => $existing['pickup_address'] ?? '',
            'price' => $input['method_price'] ?? '',
            'sort_order' => $input['method_sort_order'] ?? '',
            'is_enabled' => $input['method_is_enabled'] ?? '',
        ]);

        // the card's field names carry the "method_" prefix
        $prefix = static function (array $map): array {
            $out = [];

            foreach ($map as $key => $value) {
                $out['method_' . $key] = $value;
            }

            return $out;
        };
        $result['errors'] = $prefix($result['errors']);
        $result['params'] = $prefix($result['params']);
        $result['values'] = $prefix($result['values']);

        return $result;
    }

    /** Orders keep their own copy of the method name, so deleting a method never damages an order. */
    public function delete(int $id): bool
    {
        $table = Connection::getQuotedTableName('delivery_methods');
        $stmt = Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    private function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) ($row['description'] ?? ''),
            'carrier' => (string) $row['carrier'],
            'carrier_available' => $this->carriers->has((string) $row['carrier']),
            'pickup_address' => (string) ($row['pickup_address'] ?? ''),
            'price' => (string) $row['price'],
            'price_cents' => Money::cents((string) $row['price']),
            'sort_order' => (string) (int) $row['sort_order'],
            'is_enabled' => (int) $row['is_enabled'] === 1,
        ];
    }
}
