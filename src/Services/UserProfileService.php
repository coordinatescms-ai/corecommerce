<?php

namespace App\Services;

use App\Orders\OrderStatus;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Security\Auth;

/**
 * What a logged-in buyer can do with their own account: edit the contacts, change the password, read their orders.
 * Every query is bound to the id of the logged-in user, so nobody can read or change another user's data by guessing an id.
 * Changing the e-mail or the password needs the current password, and those checks share the login throttle (guessing is slowed down).
 * Errors are translation keys indexed by field ('_form' for general ones).
 */
class UserProfileService
{
    public const ORDERS_PER_PAGE = 10;
    public const RECENT_ORDERS = 5;

    public function __construct(
        private UserAdminService $admin,
        private LoginThrottle $throttle,
        private RememberTokenService $remember,
    ) {
    }

    /** @return array<string,mixed>|null */
    public function find(int $userId): ?array
    {
        return $this->admin->find($userId);
    }

    /**
     * @return array{ok:bool,errors:array<string,string>,params:array<string,array<string,scalar>>,values:array<string,string>,status:int}
     */
    public function update(int $userId, array $input, string $ip): array
    {
        $current = $this->find($userId);
        $text = fn (string $key, int $max): string => is_string($input[$key] ?? null)
            ? mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $input[$key]) ?? ''), 0, $max + 1)
            : '';
        $values = [
            'name' => $text('name', UserService::NAME_MAX), 'email' => strtolower($text('email', UserService::EMAIL_MAX)),
            'phone' => $text('phone', UserAdminService::PHONE_MAX), 'address' => str_replace("\r\n", "\n", $text('address', UserAdminService::ADDRESS_MAX)),
            'marketing' => ($input['marketing'] ?? '') === '1' ? '1' : '',
            'current_password' => is_string($input['current_password'] ?? null) ? mb_substr($input['current_password'], 0, 1024) : '',
        ];

        if ($current === null) {
            return $this->fail(['_form' => 'error_generic'], [], $values, 404);
        }

        $errors = [];
        $params = [];
        $this->admin->validateIdentity($values, $errors, $params);

        if ($errors !== []) {
            return $this->fail($errors, $params, $values);
        }

        $emailChanged = $values['email'] !== $current['email'];

        $attempt = null;

        if ($emailChanged) {
            if ($values['current_password'] === '') {
                return $this->fail(['current_password' => 'error_password_required'], $params, $values);
            }

            $attempt = $this->throttle->hit((string) $current['email'], $ip);

            if (!$attempt['allowed']) {
                return $this->fail(['_form' => 'error_login_throttled'], $params, $values, 429);
            }

            if (!$this->passwordMatches($userId, $values['current_password'])) {
                return $this->fail(['current_password' => 'error_current_password_wrong'], $params, $values);
            }

            $this->throttle->succeed($attempt);
        }

        $table = Connection::getQuotedTableName('users');

        try {
            Connection::getInstance()->prepare("UPDATE {$table} SET name = ?, email = ?, phone = ?, address = ?, marketing_opt_in = ? WHERE id = ?")->execute([
                $values['name'], $values['email'], $values['phone'] !== '' ? $values['phone'] : null,
                $values['address'] !== '' ? $values['address'] : null, $values['marketing'] === '1' ? 1 : 0, $userId,
            ]);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return $this->fail(['email' => 'error_email_taken'], $params, $values);
            }

            throw $e;
        }

        $this->admin->log($userId, 'activity_profile_self', [], $userId);

        if ((bool) ($current['marketing'] ?? false) !== ($values['marketing'] === '1')) {
            \App\Users\UserEvents::marketingChanged($userId, $values['email'], $values['marketing'] === '1');
        }

        return ['ok' => true, 'errors' => [], 'params' => [], 'values' => $values, 'status' => 200];
    }

    /**
     * @return array{ok:bool,errors:array<string,string>,params:array<string,array<string,scalar>>,status:int}
     */
    public function changePassword(int $userId, array $input, string $ip): array
    {
        $string = fn (string $key): string => is_string($input[$key] ?? null) ? mb_substr($input[$key], 0, 1024) : '';
        $old = $string('current_password');
        $new = $string('password');
        $confirmation = $string('password_confirmation');
        $current = $this->find($userId);
        $errors = [];
        $params = [];

        if ($current === null) {
            return ['ok' => false, 'errors' => ['_form' => 'error_generic'], 'params' => [], 'status' => 404];
        }

        if ($old === '') {
            $errors['current_password'] = 'error_password_required';
        }

        $passwordError = UserService::passwordError($new);

        if ($passwordError !== null) {
            $errors['password'] = $passwordError;
            $params['password'] = ['min' => UserService::PASSWORD_MIN];
        } elseif (!hash_equals($new, $confirmation)) {
            $errors['password_confirmation'] = 'error_password_mismatch';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'params' => $params, 'status' => 422];
        }

        $attempt = $this->throttle->hit((string) $current['email'], $ip);

        if (!$attempt['allowed']) {
            return ['ok' => false, 'errors' => ['_form' => 'error_login_throttled'], 'params' => [], 'status' => 429];
        }

        if (!$this->passwordMatches($userId, $old)) {
            return ['ok' => false, 'errors' => ['current_password' => 'error_current_password_wrong'], 'params' => [], 'status' => 422];
        }

        $this->throttle->succeed($attempt);
        Connection::getInstance()->prepare('UPDATE ' . Connection::getQuotedTableName('users') . ' SET password = ? WHERE id = ?')->execute([Auth::hashPassword($new), $userId]);
        // "Remember me" on other devices stops working; this session stays.
        $this->remember->revokeAll($userId);
        $this->admin->log($userId, 'activity_password_self', [], $userId);

        return ['ok' => true, 'errors' => [], 'params' => [], 'status' => 200];
    }

    /** @return array{count:int,money:array<int,array{currency:string,ltv:float,average:float}>,last:?\DateTimeImmutable} */
    public function stats(int $userId): array
    {
        return $this->admin->stats($userId);
    }

    /**
     * @return array{rows:array<int,array<string,mixed>>,page:int,pages:int,total:int}
     */
    public function orders(int $userId, int $page): array
    {
        $table = Connection::getQuotedTableName('orders');
        $pdo = Connection::getInstance();
        $count = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id = ?");
        $count->execute([$userId]);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::ORDERS_PER_PAGE));
        $page = min(max(1, $page), $pages);
        $stmt = $pdo->prepare("SELECT id, status, total, currency, created_at FROM {$table} WHERE user_id = ? ORDER BY id DESC LIMIT " . self::ORDERS_PER_PAGE . ' OFFSET ' . (($page - 1) * self::ORDERS_PER_PAGE));
        $stmt->execute([$userId]);

        return ['rows' => $this->rows($stmt->fetchAll(\PDO::FETCH_ASSOC)), 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    /** @return array<int,array<string,mixed>> */
    public function recent(int $userId): array
    {
        $table = Connection::getQuotedTableName('orders');
        $stmt = Connection::getInstance()->prepare("SELECT id, status, total, currency, created_at FROM {$table} WHERE user_id = ? ORDER BY id DESC LIMIT " . self::RECENT_ORDERS);
        $stmt->execute([$userId]);

        return $this->rows($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * One order of the buyer, or null when it does not exist or is somebody else's (the same answer: ids cannot be probed).
     *
     * @return array<string,mixed>|null
     */
    public function order(int $userId, int $orderId): ?array
    {
        $table = Connection::getQuotedTableName('orders');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ? AND user_id = ?");
        $stmt->execute([$orderId, $userId]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$order) {
            return null;
        }

        $items = Connection::getInstance()->prepare('SELECT name, sku, options_json, quantity, price, line_total FROM ' . Connection::getQuotedTableName('order_items') . ' WHERE order_id = ? ORDER BY id');
        $items->execute([$orderId]);
        $lines = json_decode((string) $order['lines_json'], true);
        $tracking = Connection::getInstance()->prepare('SELECT method_name, tracking_number, label_url FROM ' . Connection::getQuotedTableName('order_shipments') . " WHERE order_id = ? AND tracking_number IS NOT NULL AND tracking_number <> '' ORDER BY id");
        $tracking->execute([$orderId]);

        return [
            'id' => (int) $order['id'], 'status' => OrderStatus::normalize((string) $order['status']), 'total' => (string) $order['total'], 'currency' => $order['currency'] !== null ? (string) $order['currency'] : null,
            'subtotal' => (string) $order['subtotal'], 'delivery_cost' => (string) $order['delivery_cost'], 'delivery_method' => (string) $order['delivery_method_name'], 'payment_method' => (string) $order['payment_method_name'],
            'customer_name' => (string) $order['customer_name'], 'customer_phone' => (string) $order['customer_phone'], 'address' => (string) $order['shipping_address'], 'comment' => (string) $order['comment'],
            'created_at' => new \DateTimeImmutable((string) $order['created_at']),
            'items' => array_map(function (array $row): array {
                $options = json_decode((string) $row['options_json'], true);

                return ['name' => (string) $row['name'], 'sku' => (string) $row['sku'], 'options' => is_array($options) ? $options : [], 'quantity' => (int) $row['quantity'], 'price' => (string) $row['price'], 'line_total' => (string) $row['line_total']];
            }, $items->fetchAll(\PDO::FETCH_ASSOC)),
            'lines' => is_array($lines) ? $lines : [],
            'tracking' => $tracking->fetchAll(\PDO::FETCH_ASSOC),
        ];
    }

    // ---------------------------------------------------------------- inside

    /** @param array<int,array<string,mixed>> $rows @return array<int,array<string,mixed>> */
    private function rows(array $rows): array
    {
        return array_map(fn (array $r): array => [
            'id' => (int) $r['id'], 'status' => OrderStatus::normalize((string) $r['status']), 'total' => (string) $r['total'],
            'currency' => $r['currency'] !== null ? (string) $r['currency'] : null, 'created_at' => new \DateTimeImmutable((string) $r['created_at']),
        ], $rows);
    }

    private function passwordMatches(int $userId, string $password): bool
    {
        $stmt = Connection::getInstance()->prepare('SELECT password FROM ' . Connection::getQuotedTableName('users') . ' WHERE id = ?');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();

        return is_string($hash) && password_verify($password, $hash);
    }

    /** @param array<string,string> $errors @param array<string,array<string,scalar>> $params @param array<string,string> $values */
    private function fail(array $errors, array $params, array $values, int $status = 422): array
    {
        return ['ok' => false, 'errors' => $errors, 'params' => $params, 'values' => $values, 'status' => $status];
    }
}
