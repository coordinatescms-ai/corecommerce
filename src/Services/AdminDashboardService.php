<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use CoreCommerce\Core\Database\Connection;

/**
 * Numbers for the admin dashboard. Aggregations that the ORM does not cover use prepared SQL here,
 * so controllers stay free of SQL.
 */
class AdminDashboardService
{
    // Orders with these statuses do not count as sales.
    private const NOT_SALES = ['cancelled', 'returned'];
    private const RECENT_ORDERS = 10;

    public function __construct(private CurrencyService $currencies)
    {
    }

    /**
     * Sales are the sum in the shop currency only: orders placed in another currency are never added to it.
     *
     * @return array{users: int, orders: int, products: int, sales: float}
     */
    public function totals(): array
    {
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');

        $shop = $this->currencies->currentCode();
        $statement = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(CASE WHEN status NOT IN (?, ?) AND COALESCE(NULLIF(currency, ''), ?) = ? THEN total ELSE 0 END), 0) FROM {$orders}");
        $statement->execute([...self::NOT_SALES, $shop, $shop]);
        [$orderCount, $sales] = $statement->fetch(\PDO::FETCH_NUM);

        return [
            'users' => User::where('id', '>', 0)->count(),
            'orders' => (int) $orderCount,
            'products' => Product::where('id', '>', 0)->count(),
            'sales' => (float) $sales,
        ];
    }

    /**
     * Sales per day for the last $days days, oldest first (days without orders are 0).
     * The day boundaries come from the database clock, the same one that stamps created_at.
     *
     * @return array<int, array{date: \DateTimeImmutable, total: float}>
     */
    public function dailySales(int $days = 7): array
    {
        $days = max(1, min(60, $days));
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');

        $today = new \DateTimeImmutable((string) $pdo->query('SELECT CURDATE()')->fetchColumn());

        $statement = $pdo->prepare(
            "SELECT DATE(created_at) AS day, SUM(total) AS total FROM {$orders}
             WHERE status NOT IN (?, ?) AND COALESCE(NULLIF(currency, ''), ?) = ? AND created_at >= (CURDATE() - INTERVAL " . ($days - 1) . " DAY)
             GROUP BY DATE(created_at)"
        );
        $shop = $this->currencies->currentCode();
        $statement->execute([...self::NOT_SALES, $shop, $shop]);

        $totals = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $totals[$row['day']] = (float) $row['total'];
        }

        $result = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $date = $today->modify("-{$i} day");
            $result[] = ['date' => $date, 'total' => $totals[$date->format('Y-m-d')] ?? 0.0];
        }

        return $result;
    }

    /**
     * @return array<int, array{id: int, client: ?string, status: string, total: float, currency: string, created_at: \DateTimeImmutable}>
     */
    public function recentOrders(): array
    {
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        $users = Connection::getQuotedTableName('users');
        $limit = (int) self::RECENT_ORDERS;
        $shop = $this->currencies->currentCode();

        $rows = $pdo->query(
            "SELECT o.id, o.status, o.total, o.currency, o.created_at, u.name AS client
             FROM {$orders} o LEFT JOIN {$users} u ON u.id = o.user_id
             ORDER BY o.id DESC LIMIT {$limit}"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $row) => [
            'id' => (int) $row['id'],
            'client' => $row['client'] !== null ? (string) $row['client'] : null,
            'status' => (string) $row['status'],
            'total' => (float) $row['total'],
            'currency' => $row['currency'] !== null && $row['currency'] !== '' ? (string) $row['currency'] : $shop,
            'created_at' => new \DateTimeImmutable((string) $row['created_at']),
        ], $rows);
    }
}
