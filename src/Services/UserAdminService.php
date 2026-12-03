<?php

namespace App\Services;

use App\Cart\CartLineFactory;
use App\Cart\CartRepository;
use App\Orders\OrderStatus;
use App\Support\PhoneMask;
use App\Support\StoreInfo;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * The users of the admin panel: list, the "CRM card" of a user (statistics, orders, live cart, activity log),
 * editing, role / blocking and deletion.
 *
 * Rules that protect the shop: an administrator cannot change their own role, block or delete themselves,
 * and the last active administrator can never be demoted, blocked or deleted (checked under a row lock, so two
 * simultaneous requests cannot remove the last two administrators together).
 * Errors are translation keys indexed by field ('_form' for general ones).
 */
class UserAdminService
{
    public const PER_PAGE = 20;
    public const SEARCH_MAX = 100;
    public const PHONE_MAX = 40;
    public const ADDRESS_MAX = 500;
    public const REASON_MIN = 3;
    public const REASON_MAX = 255;
    public const ACTIVITY_LIMIT = 50;
    public const ORDERS_LIMIT = 10;
    public const ROLES = [UserService::ROLE_CUSTOMER, UserService::ROLE_ADMIN];

    public function __construct(
        private StoreInfo $store,
        private RememberTokenService $remember,
        private CartRepository $carts,
        private CartLineFactory $cartLines,
        private \App\Wishlist\WishlistRepository $wishlist,
    ) {
    }

    // ------------------------------------------------------------------ list

    /**
     * @param array{q?:string,role?:string} $filters
     * @return array{rows:array<int,array<string,mixed>>,page:int,pages:int,total:int,q:string,role:string}
     */
    public function list(array $filters, int $page): array
    {
        $q = mb_substr(trim((string) ($filters['q'] ?? '')), 0, self::SEARCH_MAX);
        $role = in_array($filters['role'] ?? '', self::ROLES, true) ? (string) $filters['role'] : '';
        $users = Connection::getQuotedTableName('users');
        $roles = Connection::getQuotedTableName('user_roles');
        $where = [];
        $params = [];

        if ($q !== '') {
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $parts = ['u.email LIKE ?', 'u.name LIKE ?'];
            $params[] = $like;
            $params[] = $like;
            $digits = preg_replace('/\D+/', '', $q) ?? '';

            // Only something that looks like a phone number is looked up among phones ("bulk3" must not match every number containing 3).
            if (strlen($digits) >= 3 && preg_match('/^[\d\s+().\-]+$/', $q)) {
                $parts[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(u.phone, ' ', ''), '(', ''), ')', ''), '-', ''), '+', '') LIKE ?";
                $params[] = '%' . $digits . '%';
            }

            if (ctype_digit($q) && strlen($q) <= 18) {
                $parts[] = 'u.id = ?';
                $params[] = (int) $q;
            }

            $where[] = '(' . implode(' OR ', $parts) . ')';
        }

        if ($role !== '') {
            $where[] = "EXISTS (SELECT 1 FROM {$roles} r WHERE r.user_id = u.id AND r.role = ?)";
            $params[] = $role;
        }

        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $pdo = Connection::getInstance();
        $count = $pdo->prepare("SELECT COUNT(*) FROM {$users} u{$clause}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        $stmt = $pdo->prepare(
            "SELECT u.id, u.name, u.email, u.phone, u.is_blocked, u.created_at,
                    (SELECT GROUP_CONCAT(r.role) FROM {$roles} r WHERE r.user_id = u.id) AS roles
               FROM {$users} u{$clause} ORDER BY u.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)
        );
        $stmt->execute($params);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int) $row['id'], 'name' => (string) $row['name'], 'email' => (string) $row['email'], 'phone' => (string) ($row['phone'] ?? ''),
                'blocked' => (bool) $row['is_blocked'], 'role' => $this->primaryRole((string) $row['roles']),
                'created_at' => new \DateTimeImmutable((string) $row['created_at']),
            ];
        }

        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total, 'q' => $q, 'role' => $role];
    }

    // ------------------------------------------------------------------ card

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $users = Connection::getQuotedTableName('users');
        $roles = Connection::getQuotedTableName('user_roles');
        $stmt = Connection::getInstance()->prepare(
            "SELECT u.id, u.name, u.email, u.phone, u.address, u.is_blocked, u.marketing_opt_in, u.created_at,
                    (SELECT GROUP_CONCAT(r.role) FROM {$roles} r WHERE r.user_id = u.id) AS roles
               FROM {$users} u WHERE u.id = ?"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'email' => (string) $row['email'], 'phone' => (string) ($row['phone'] ?? ''),
            'address' => (string) ($row['address'] ?? ''), 'blocked' => (bool) $row['is_blocked'], 'marketing' => (bool) $row['marketing_opt_in'],
            'role' => $this->primaryRole((string) $row['roles']), 'created_at' => new \DateTimeImmutable((string) $row['created_at']),
        ];
    }

    /**
     * Orders count (all statuses) and, per currency, what the buyer has paid for: cancelled and returned orders are not counted.
     *
     * @return array{count:int,money:array<int,array{currency:string,ltv:float,average:float}>,last:?\DateTimeImmutable}
     */
    public function stats(int $id): array
    {
        $orders = Connection::getQuotedTableName('orders');
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare("SELECT COUNT(*), MAX(created_at) FROM {$orders} WHERE user_id = ?");
        $stmt->execute([$id]);
        [$count, $last] = $stmt->fetch(\PDO::FETCH_NUM);

        $stmt = $pdo->prepare(
            "SELECT COALESCE(currency, '') AS currency, SUM(total) AS ltv, COUNT(*) AS n FROM {$orders}
              WHERE user_id = ? AND status NOT IN ('cancelled', 'returned') GROUP BY currency ORDER BY currency"
        );
        $stmt->execute([$id]);
        $money = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $money[] = ['currency' => (string) $row['currency'], 'ltv' => (float) $row['ltv'], 'average' => (float) $row['ltv'] / max(1, (int) $row['n'])];
        }

        return ['count' => (int) $count, 'money' => $money, 'last' => $last !== null ? new \DateTimeImmutable((string) $last) : null];
    }

    /** @return array<int,array<string,mixed>> the latest orders of the user */
    public function orders(int $id): array
    {
        $orders = Connection::getQuotedTableName('orders');
        $stmt = Connection::getInstance()->prepare("SELECT id, status, total, currency, created_at FROM {$orders} WHERE user_id = ? ORDER BY id DESC LIMIT " . self::ORDERS_LIMIT);
        $stmt->execute([$id]);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int) $row['id'], 'status' => OrderStatus::normalize((string) $row['status']), 'total' => (string) $row['total'],
                'currency' => $row['currency'] !== null ? (string) $row['currency'] : null, 'created_at' => new \DateTimeImmutable((string) $row['created_at']),
            ];
        }

        return $rows;
    }

    /**
     * The buyer's wishlist for the CRM card: the newest products first.
     *
     * @return array{total:int,items:array<int,array{id:int,name:string,slug:string}>}
     */
    public function wishlist(int $id, int $limit = 10): array
    {
        try {
            $items = Connection::getQuotedTableName('wishlist_items');
            $products = Connection::getQuotedTableName('products');
            $stmt = Connection::getInstance()->prepare(
                "SELECT p.id, p.name, p.slug FROM {$items} w JOIN {$products} p ON p.id = w.product_id WHERE w.user_id = ? ORDER BY w.created_at DESC, w.product_id DESC LIMIT " . max(1, $limit)
            );
            $stmt->execute([$id]);

            return ['total' => $this->wishlist->count($id), 'items' => array_map(
                static fn (array $r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'slug' => (string) $r['slug']],
                $stmt->fetchAll(\PDO::FETCH_ASSOC)
            )];
        } catch (\Throwable $e) {
            error_log('The wishlist of a user could not be read: ' . $e->getMessage());

            return ['total' => 0, 'items' => []];
        }
    }

    /**
     * The saved cart as it is right now (the page asks for it again every few seconds).
     *
     * @return array{version:int,lines:array<int,array<string,mixed>>,count:int,total:float}
     */
    public function cart(int $id): array
    {
        $cart = $this->carts->find($id);
        $lines = [];
        $total = 0.0;
        $count = 0;

        foreach ($this->cartLines->lines($cart['items']) as $line) {
            $lines[] = ['name' => $line['product']['name'], 'sku' => $line['sku'], 'options' => $line['options'], 'quantity' => $line['quantity'], 'total' => (float) $line['total']];
            $total += (float) $line['total'];
            $count += $line['quantity'];
        }

        return ['version' => $cart['version'], 'lines' => $lines, 'count' => $count, 'total' => $total];
    }

    /** @return array<int,array{message:string,params:array<string,scalar>,created_at:\DateTimeImmutable}> */
    public function activity(int $id): array
    {
        $table = Connection::getQuotedTableName('user_activity');
        $stmt = Connection::getInstance()->prepare("SELECT message, params, created_at FROM {$table} WHERE user_id = ? ORDER BY id DESC LIMIT " . self::ACTIVITY_LIMIT);
        $stmt->execute([$id]);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $params = json_decode((string) $row['params'], true);
            $rows[] = ['message' => (string) $row['message'], 'params' => is_array($params) ? $params : [], 'created_at' => new \DateTimeImmutable((string) $row['created_at'])];
        }

        return $rows;
    }

    /** Writes a line of the activity log; $message is a translation key. Never throws: the log must not break the action it describes. */
    public function log(int $userId, string $message, array $params = [], ?int $actorId = null): void
    {
        try {
            $table = Connection::getQuotedTableName('user_activity');
            Connection::getInstance()->prepare("INSERT INTO {$table} (user_id, actor_id, message, params) VALUES (?, ?, ?, ?)")
                ->execute([$userId, $actorId, mb_substr($message, 0, 100), json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        } catch (\Throwable $e) {
            error_log('User activity log failed: ' . $e->getMessage());
        }
    }

    public function clearActivity(int $id, ?int $actorId): void
    {
        $table = Connection::getQuotedTableName('user_activity');
        Connection::getInstance()->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$id]);
        $this->log($id, 'activity_log_cleared', [], $actorId);
    }

    // ------------------------------------------------------------------ changes

    /**
     * @return array{ok:bool,errors:array<string,string>,params:array<string,array<string,scalar>>,values:array<string,string>}
     */
    public function update(int $id, array $input, int $actorId): array
    {
        $user = $this->find($id);
        $values = $this->clean($input, $user['role'] ?? UserService::ROLE_CUSTOMER);
        $errors = [];
        $params = [];

        if ($user === null) {
            return ['ok' => false, 'errors' => ['_form' => 'error_user_not_found'], 'params' => [], 'values' => $values];
        }

        $this->validateIdentity($values, $errors, $params);

        if ($values['role'] !== $user['role']) {
            if ($id === $actorId) {
                $errors['role'] = 'error_user_role_self';
            }

            $reasonLength = mb_strlen($values['reason']);

            if ($reasonLength < self::REASON_MIN) {
                $errors['reason'] = 'error_user_reason_required';
                $params['reason'] = ['min' => self::REASON_MIN];
            } elseif ($reasonLength > self::REASON_MAX) {
                $errors['reason'] = 'error_user_reason_long';
                $params['reason'] = ['max' => self::REASON_MAX];
            }
        }

        if ($values['password'] !== '') {
            $passwordError = UserService::passwordError($values['password']);

            if ($passwordError !== null) {
                $errors['password'] = $passwordError;
                $params['password'] = ['min' => UserService::PASSWORD_MIN];
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        try {
            $result = TransactionManager::transaction(function () use ($id, $values, $user, $actorId): ?string {
                $this->lockAdmins();

                if ($this->find($id) === null) {
                    return 'error_user_not_found';
                }

                $taken = Connection::getInstance()->prepare('SELECT id FROM ' . Connection::getQuotedTableName('users') . ' WHERE email = ? AND id <> ? LIMIT 1');
                $taken->execute([$values['email'], $id]);

                if ($taken->fetchColumn() !== false) {
                    return 'error_email_taken';
                }

                if ($values['role'] !== $user['role'] && $user['role'] === UserService::ROLE_ADMIN && $this->activeAdmins($id) === 0) {
                    return 'error_user_last_admin';
                }

                $set = 'name = ?, email = ?, phone = ?, address = ?';
                $bind = [$values['name'], $values['email'], $values['phone'] !== '' ? $values['phone'] : null, $values['address'] !== '' ? $values['address'] : null];

                if ($values['password'] !== '') {
                    $set .= ', password = ?';
                    $bind[] = \CoreCommerce\Core\Security\Auth::hashPassword($values['password']);
                }

                $bind[] = $id;
                Connection::getInstance()->prepare('UPDATE ' . Connection::getQuotedTableName('users') . " SET {$set} WHERE id = ?")->execute($bind);

                if ($values['role'] !== $user['role']) {
                    $this->setRole($id, $values['role']);
                }

                return null;
            });
        } catch (\RuntimeException $e) {
            if ($this->isDuplicate($e)) {
                return ['ok' => false, 'errors' => ['email' => 'error_email_taken'], 'params' => [], 'values' => $values];
            }

            throw $e;
        }

        if ($result !== null) {
            $field = $result === 'error_email_taken' ? 'email' : '_form';

            return ['ok' => false, 'errors' => [$field => $result], 'params' => [], 'values' => $values];
        }

        $changed = array_keys(array_filter(['name' => $values['name'] !== $user['name'], 'email' => $values['email'] !== $user['email'],
            'phone' => $values['phone'] !== $user['phone'], 'address' => $values['address'] !== $user['address']]));

        if ($changed !== []) {
            $this->log($id, 'activity_profile_updated', ['fields' => implode(', ', $changed)], $actorId);
        }

        if ($values['role'] !== $user['role']) {
            $this->log($id, 'activity_role_changed', ['from' => $user['role'], 'to' => $values['role'], 'reason' => $values['reason']], $actorId);
        }

        if ($values['password'] !== '') {
            $this->remember->revokeAll($id);
            $this->log($id, 'activity_password_changed', [], $actorId);
        }

        return ['ok' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /**
     * "Block the user" and "Marketing e-mails" of the card.
     *
     * @return array{ok:bool,error:?string}
     */
    public function setStatus(int $id, bool $blocked, bool $marketing, int $actorId): array
    {
        $result = TransactionManager::transaction(function () use ($id, $blocked, $marketing, $actorId): array {
            $this->lockAdmins();
            $user = $this->find($id);

            if ($user === null) {
                return ['error' => 'error_user_not_found', 'before' => null];
            }

            if ($blocked && !$user['blocked']) {
                if ($id === $actorId) {
                    return ['error' => 'error_user_block_self', 'before' => null];
                }

                if ($user['role'] === UserService::ROLE_ADMIN && $this->activeAdmins($id) === 0) {
                    return ['error' => 'error_user_last_admin', 'before' => null];
                }
            }

            Connection::getInstance()->prepare('UPDATE ' . Connection::getQuotedTableName('users') . ' SET is_blocked = ?, marketing_opt_in = ? WHERE id = ?')
                ->execute([$blocked ? 1 : 0, $marketing ? 1 : 0, $id]);

            return ['error' => null, 'before' => $user];
        });

        if ($result['error'] !== null) {
            return ['ok' => false, 'error' => $result['error']];
        }

        $before = $result['before'];

        if ($blocked !== $before['blocked']) {
            $this->log($id, $blocked ? 'activity_blocked' : 'activity_unblocked', [], $actorId);

            if ($blocked) {
                $this->remember->revokeAll($id);
            }
        }

        if ($marketing !== $before['marketing']) {
            $this->log($id, $marketing ? 'activity_marketing_on' : 'activity_marketing_off', [], $actorId);
        }

        return ['ok' => true, 'error' => null];
    }

    /** @return array{ok:bool,error:?string} */
    public function delete(int $id, int $actorId): array
    {
        if ($id === $actorId) {
            return ['ok' => false, 'error' => 'error_user_delete_self'];
        }

        $error = TransactionManager::transaction(function () use ($id): ?string {
            $this->lockAdmins();
            $user = $this->find($id);

            if ($user === null) {
                return 'error_user_not_found';
            }

            if ($user['role'] === UserService::ROLE_ADMIN && $this->activeAdmins($id) === 0) {
                return 'error_user_last_admin';
            }

            // Orders stay (user_id becomes NULL), the cart, roles, tokens and the activity log go with the user.
            Connection::getInstance()->prepare('DELETE FROM ' . Connection::getQuotedTableName('users') . ' WHERE id = ?')->execute([$id]);

            return null;
        });

        return ['ok' => $error === null, 'error' => $error];
    }

    // ------------------------------------------------------------------ inside

    /**
     * @return array<string,string>
     */
    private function clean(array $input, string $currentRole): array
    {
        $text = fn (string $key, int $max): string => is_string($input[$key] ?? null)
            ? mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $input[$key]) ?? ''), 0, $max + 1)
            : '';
        $role = is_string($input['role'] ?? null) ? $input['role'] : $currentRole;

        return [
            'name' => $text('name', UserService::NAME_MAX), 'email' => strtolower($text('email', UserService::EMAIL_MAX)),
            'phone' => $text('phone', self::PHONE_MAX), 'address' => str_replace("\r\n", "\n", $text('address', self::ADDRESS_MAX)),
            'role' => in_array($role, self::ROLES, true) ? $role : '', 'reason' => $text('reason', self::REASON_MAX),
            'password' => is_string($input['password'] ?? null) ? mb_substr($input['password'], 0, 1024) : '',
        ];
    }

    /**
     * Name, e-mail, phone and address: the same rules for the admin form and the buyer's own profile.
     *
     * @param array<string,string> $values cleaned values ('phone' is replaced by its normalised form)
     * @param array<string,string> $errors
     * @param array<string,array<string,scalar>> $params
     */
    public function validateIdentity(array &$values, array &$errors, array &$params): void
    {
        $name = $values['name'];

        if ($name === '') {
            $errors['name'] = 'error_name_required';
        } elseif (!mb_check_encoding($name, 'UTF-8')) {
            $errors['name'] = 'error_name_invalid';
        } elseif (mb_strlen($name) < UserService::NAME_MIN) {
            $errors['name'] = 'error_name_short';
            $params['name'] = ['min' => UserService::NAME_MIN];
        } elseif (mb_strlen($name) > UserService::NAME_MAX) {
            $errors['name'] = 'error_name_too_long';
            $params['name'] = ['max' => UserService::NAME_MAX];
        }

        $emailError = UserService::emailError($values['email']);

        if ($emailError !== null) {
            $errors['email'] = $emailError;
        }

        if ($values['phone'] !== '') {
            $phone = $this->normalizePhone($values['phone']);

            if ($phone === null) {
                $errors['phone'] = 'error_checkout_phone_invalid';
            } else {
                $values['phone'] = $phone;
            }
        }

        if (mb_strlen($values['address']) > self::ADDRESS_MAX) {
            $errors['address'] = 'error_user_address_long';
            $params['address'] = ['max' => self::ADDRESS_MAX];
        }
    }

    /** The user has no country of their own: a number is valid when it fits any mask of the shop (or the loose rule when no mask is set). */
    public function normalizePhone(string $raw): ?string
    {
        $masks = array_values(array_unique(array_filter([$this->store->getPhoneMask(), ...array_values($this->store->getPhoneMasks())])));

        if ($masks === []) {
            return PhoneMask::normalize($raw, null);
        }

        foreach ($masks as $mask) {
            $phone = PhoneMask::normalize($raw, $mask);

            if ($phone !== null) {
                return $phone;
            }
        }

        return null;
    }

    private function primaryRole(string $roles): string
    {
        return in_array(UserService::ROLE_ADMIN, explode(',', $roles), true) ? UserService::ROLE_ADMIN : UserService::ROLE_CUSTOMER;
    }

    /** Replaces admin/customer of the user by $role (other roles added by plugins stay). */
    private function setRole(int $id, string $role): void
    {
        $table = Connection::getQuotedTableName('user_roles');
        $pdo = Connection::getInstance();
        $pdo->prepare("DELETE FROM {$table} WHERE user_id = ? AND role IN ('admin', 'customer')")->execute([$id]);
        $pdo->prepare("INSERT INTO {$table} (user_id, role) VALUES (?, ?)")->execute([$id, $role]);
    }

    /** Serialises everything that can change who is an administrator. */
    private function lockAdmins(): void
    {
        Connection::getInstance()->query('SELECT user_id FROM ' . Connection::getQuotedTableName('user_roles') . " WHERE role = 'admin' ORDER BY id FOR UPDATE")->fetchAll();
    }

    /** Active (not blocked) administrators other than $exceptId. */
    private function activeAdmins(int $exceptId): int
    {
        $users = Connection::getQuotedTableName('users');
        $roles = Connection::getQuotedTableName('user_roles');
        $stmt = Connection::getInstance()->prepare("SELECT COUNT(*) FROM {$roles} r JOIN {$users} u ON u.id = r.user_id WHERE r.role = 'admin' AND u.is_blocked = 0 AND u.id <> ?");
        $stmt->execute([$exceptId]);

        return (int) $stmt->fetchColumn();
    }

    private function isDuplicate(\RuntimeException $e): bool
    {
        for ($p = $e->getPrevious(); $p !== null; $p = $p->getPrevious()) {
            if ($p instanceof \PDOException && (int) ($p->errorInfo[1] ?? 0) === 1062) {
                return true;
            }
        }

        return false;
    }
}
