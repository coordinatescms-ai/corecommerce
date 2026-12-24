<?php

declare(strict_types=1);

namespace App\Services;

use App\Payment\GatewayRegistry;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/** Payment methods the shop offers (table payment_methods): a name for the buyer + a payment gateway. */
class PaymentMethodService
{
    public const NAME_MAX = 150;
    public const DESCRIPTION_MAX = 500;
    public const SORT_MAX = 9999;
    public const DEFAULT_GATEWAY = 'offline';

    public function __construct(private GatewayRegistry $gateways, private ?TranslationForm $translations = null)
    {
    }

    /** @return array<int,array<string,mixed>> all methods in the buyer's order; `gateway_available` tells whether the gateway is installed */
    public function all(): array
    {
        $table = Connection::getQuotedTableName('payment_methods');
        $rows = Connection::getInstance()->query("SELECT * FROM {$table} ORDER BY sort_order, id")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => $this->hydrate($row), $rows);
    }

    /** Enabled methods whose gateway is available (and, when the currency is given, can take it): what checkout may offer. */
    public function available(?string $currency = null): array
    {
        return array_values(array_filter($this->all(), fn (array $m): bool => $m['is_enabled'] && $this->usable($m, $currency)));
    }

    /** Is the gateway of the method installed and, for an online one, set up and able to take this currency? */
    public function usable(array $method, ?string $currency = null): bool
    {
        if (!$method['gateway_available']) {
            return false;
        }

        return $currency === null || $this->gateways->get($method['gateway'])->isAvailable($currency);
    }

    public function find(int $id): ?array
    {
        $table = Connection::getQuotedTableName('payment_methods');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /** @return array{name:string,description:string,gateway:string,sort_order:string,is_enabled:bool} */
    public function emptyValues(): array
    {
        $table = Connection::getQuotedTableName('payment_methods');
        $next = (int) Connection::getInstance()->query("SELECT COALESCE(MAX(sort_order), 0) FROM {$table}")->fetchColumn() + 1;

        return ['name' => '', 'description' => '', 'gateway' => self::DEFAULT_GATEWAY, 'sort_order' => (string) min($next, self::SORT_MAX), 'is_enabled' => true];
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
            'gateway' => $text('gateway'),
            'sort_order' => trim(is_string($input['sort_order'] ?? null) ? $input['sort_order'] : ''),
            'is_enabled' => !empty($input['is_enabled']),
        ];

        $current = $id !== null ? $this->find($id) : null;

        if ($id !== null && $current === null) {
            return ['saved' => false, 'id' => $id, 'errors' => ['name' => 'error_payment_not_found'], 'params' => [], 'values' => $values];
        }

        if ($values['name'] === '') {
            $errors['name'] = 'error_payment_name_required';
        } elseif (mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = 'error_payment_too_long';
            $params['name'] = ['max' => self::NAME_MAX];
        }

        if (mb_strlen($values['description']) > self::DESCRIPTION_MAX) {
            $errors['description'] = 'error_payment_too_long';
            $params['description'] = ['max' => self::DESCRIPTION_MAX];
        }

        // A gateway that is not installed any more can stay on a method that already has it, but cannot be chosen anew.
        if (!$this->gateways->has($values['gateway']) && !($current !== null && $current['gateway'] === $values['gateway'])) {
            $errors['gateway'] = 'error_payment_gateway_invalid';
        }

        if (!preg_match('/^\d{1,4}$/', $values['sort_order']) || (int) $values['sort_order'] > self::SORT_MAX) {
            $errors['sort_order'] = 'error_payment_sort_invalid';
            $params['sort_order'] = ['max' => self::SORT_MAX];
        }

        $translations = $this->translations?->clean(TranslationSchema::PAYMENT_METHOD, $input['translations'] ?? null) ?? ['rows' => [], 'errors' => []];
        $values['translations'] = $translations['rows'];

        if ($translations['errors'] !== []) {
            $errors['translations'] = $translations['errors'];
        }

        if ($errors !== []) {
            return ['saved' => false, 'id' => $id, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $table = Connection::getQuotedTableName('payment_methods');
        $pdo = Connection::getInstance();
        $args = [$values['name'], $values['description'] !== '' ? $values['description'] : null, $values['gateway'], (int) $values['sort_order'], $values['is_enabled'] ? 1 : 0];

        TransactionManager::transaction(function () use ($pdo, $table, $args, $translations, &$id): void {
            if ($id === null) {
                $pdo->prepare("INSERT INTO {$table} (name, description, gateway, sort_order, is_enabled) VALUES (?, ?, ?, ?, ?)")->execute($args);
                $id = (int) $pdo->lastInsertId();
            } else {
                $pdo->prepare("UPDATE {$table} SET name = ?, description = ?, gateway = ?, sort_order = ?, is_enabled = ? WHERE id = ?")->execute([...$args, $id]);
            }

            if ($translations['rows'] !== []) {
                $this->translations?->save(TranslationSchema::PAYMENT_METHOD, $id, $translations['rows']);
            }
        });

        return ['saved' => true, 'id' => $id, 'errors' => [], 'params' => [], 'values' => $values];
    }

    public function delete(int $id): bool
    {
        $table = Connection::getQuotedTableName('payment_methods');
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
            'gateway' => (string) $row['gateway'],
            'gateway_available' => $this->gateways->has((string) $row['gateway']),
            'sort_order' => (string) (int) $row['sort_order'],
            'is_enabled' => (int) $row['is_enabled'] === 1,
        ];
    }
}
