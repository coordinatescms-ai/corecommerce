<?php

namespace App\Analytics;

use App\Orders\OrderStatus;
use App\Services\CurrencyService;
use App\Support\Cache\CacheInterface;
use CoreCommerce\Core\Database\Connection;

/**
 * Numbers of the Analytics page. Prepared SQL only; money is summed from the COPIES kept on orders and order_items,
 * so history does not change when prices, methods or rules change.
 *
 * - A SALE is an order that is not cancelled or returned (like on the dashboard).
 * - Money is never mixed across currencies: the whole report is for one currency (orders without a currency count as the shop currency).
 * - A NEW BUYER is a person whose first sale falls into the period. A person is the e-mail of the order (a guest and
 *   a registered buyer with the same e-mail are one person); orders with no e-mail count by the user id.
 * - The report is cached for a short time: it is read often and is heavy on big shops.
 */
class AnalyticsService
{
    public const LOW_STOCK = 5;
    public const TOP = 10;
    public const LOW_STOCK_LIST = 20;
    public const CACHE_SECONDS = 120;

    private const NOT_SALES = ['cancelled', 'returned'];

    public function __construct(private CacheInterface $cache, private CurrencyService $currencies)
    {
    }

    /** Today by the database calendar. */
    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) Connection::getInstance()->query('SELECT CURDATE()')->fetchColumn());
    }

    /**
     * Which currency the report is for and which ones the periods contain.
     *
     * @return array{current:string,available:string[]}
     */
    public function currencyChoice(AnalyticsPeriod $period, bool $compare, ?string $requested): array
    {
        $shop = strtoupper($this->currencies->currentCode());
        $start = $compare ? $period->previous()->start() : $period->start();
        $stmt = Connection::getInstance()->prepare('SELECT DISTINCT COALESCE(currency, ?) FROM ' . $this->orders() . ' WHERE created_at >= ? AND created_at < ? ORDER BY 1');
        $stmt->execute([$shop, $start, $period->end()]);
        $available = array_map('strtoupper', array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));

        if (!in_array($shop, $available, true)) {
            $available[] = $shop;
        }

        sort($available);
        $requested = is_string($requested) ? strtoupper($requested) : '';

        return ['current' => in_array($requested, $available, true) ? $requested : $shop, 'available' => $available];
    }

    /**
     * Everything the page and the exports need, for one period and one currency.
     *
     * @return array<string,mixed> JSON-safe (it goes to the cache)
     */
    public function report(AnalyticsPeriod $period, bool $compare, string $currency): array
    {
        $key = 'analytics:' . md5(json_encode([$period->start(), $period->end(), $compare, $currency]));

        return $this->cache->remember($key, self::CACHE_SECONDS, fn (): array => $this->build($period, $compare, $currency));
    }

    /** @return array<string,mixed> */
    private function build(AnalyticsPeriod $period, bool $compare, string $currency): array
    {
        $previous = $compare ? $period->previous() : null;
        $summary = $this->summary($period, $currency);
        $report = [
            'generated_at' => date('Y-m-d H:i:s'),
            'summary' => $summary,
            'previous_summary' => $previous ? $this->summary($previous, $currency) : null,
            'days' => $this->daily($period, $currency),
            'previous_days' => $previous ? $this->daily($previous, $currency) : null,
            'statuses' => $this->statuses($period, $currency),
            'products_revenue' => $this->products($period, $currency, 'revenue'),
            'products_quantity' => $this->products($period, $currency, 'quantity'),
            'categories' => $this->grouped($period, $currency, 'c.id', 'c.name', 'LEFT JOIN ' . $this->t('products') . ' p ON p.id = oi.product_id LEFT JOIN ' . $this->t('categories') . ' c ON c.id = p.category_id'),
            'brands' => $this->grouped($period, $currency, 'b.id', 'b.name', 'LEFT JOIN ' . $this->t('products') . ' p ON p.id = oi.product_id LEFT JOIN ' . $this->t('brands') . ' b ON b.id = p.brand_id'),
            'countries' => $this->orderBreakdown($period, $currency, 'o.country', $summary),
            'delivery' => $this->orderBreakdown($period, $currency, 'o.delivery_method_name', $summary),
            'payment' => $this->orderBreakdown($period, $currency, 'o.payment_method_name', $summary),
        ];

        return $report;
    }

    /** @return array{revenue:float,orders:int,average:float,buyers:int} */
    public function summary(AnalyticsPeriod $period, string $currency): array
    {
        [$where, $params] = $this->salesWhere($period, $currency);
        $stmt = Connection::getInstance()->prepare('SELECT COUNT(*), COALESCE(SUM(o.total), 0) FROM ' . $this->orders() . " o WHERE {$where}");
        $stmt->execute($params);
        [$orders, $revenue] = $stmt->fetch(\PDO::FETCH_NUM);
        $orders = (int) $orders;
        $revenue = round((float) $revenue, 2);

        return ['revenue' => $revenue, 'orders' => $orders, 'average' => $orders > 0 ? round($revenue / $orders, 2) : 0.0, 'buyers' => $this->newBuyers($period)];
    }

    /**
     * Buyers whose first sale (any currency) is in the period. Only the buyers of the period are looked up, and each one
     * by an index (e-mail or user id), so it stays fast on a big table. E-mails compare without regard to case (the column collation).
     */
    private function newBuyers(AnalyticsPeriod $period): int
    {
        $pdo = Connection::getInstance();
        $o = $this->orders();
        $none = "(x.customer_email IS NULL OR TRIM(x.customer_email) = '')";

        // a buyer is the e-mail of the order ...
        $byEmail = $pdo->prepare(
            "SELECT COUNT(*) FROM (SELECT DISTINCT TRIM(o.customer_email) e FROM {$o} o WHERE o.status NOT IN (?, ?) AND o.created_at >= ? AND o.created_at < ? AND o.customer_email IS NOT NULL AND TRIM(o.customer_email) <> '') cur
             WHERE NOT EXISTS (SELECT 1 FROM {$o} p WHERE p.customer_email = cur.e AND p.status NOT IN (?, ?) AND p.created_at < ?)"
        );
        $byEmail->execute([...self::NOT_SALES, $period->start(), $period->end(), ...self::NOT_SALES, $period->start()]);

        // ... and for an order without an e-mail, the user
        $byUser = $pdo->prepare(
            'SELECT COUNT(*) FROM (SELECT DISTINCT x.user_id u FROM ' . $o . " x WHERE x.status NOT IN (?, ?) AND x.created_at >= ? AND x.created_at < ? AND x.user_id IS NOT NULL AND {$none}) cur
             WHERE NOT EXISTS (SELECT 1 FROM {$o} x WHERE x.user_id = cur.u AND {$none} AND x.status NOT IN (?, ?) AND x.created_at < ?)"
        );
        $byUser->execute([...self::NOT_SALES, $period->start(), $period->end(), ...self::NOT_SALES, $period->start()]);

        return (int) $byEmail->fetchColumn() + (int) $byUser->fetchColumn();
    }

    /** @return array<int,array{date:string,revenue:float,orders:int}> one row per day, empty days are zero */
    public function daily(AnalyticsPeriod $period, string $currency): array
    {
        [$where, $params] = $this->salesWhere($period, $currency);
        $stmt = Connection::getInstance()->prepare('SELECT DATE(o.created_at) d, SUM(o.total) r, COUNT(*) n FROM ' . $this->orders() . " o WHERE {$where} GROUP BY DATE(o.created_at)");
        $stmt->execute($params);
        $by = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $by[(string) $row['d']] = ['revenue' => round((float) $row['r'], 2), 'orders' => (int) $row['n']];
        }

        $days = [];

        for ($i = 0, $n = $period->days(); $i < $n; $i++) {
            $date = $period->from->modify("+{$i} days")->format('Y-m-d');
            $days[] = ['date' => $date] + ($by[$date] ?? ['revenue' => 0.0, 'orders' => 0]);
        }

        return $days;
    }

    /**
     * Orders of every status (cancelled and returned too), in the order the statuses are shown.
     *
     * @return array<int,array{status:string,orders:int}>
     */
    public function statuses(AnalyticsPeriod $period, string $currency): array
    {
        $stmt = Connection::getInstance()->prepare('SELECT o.status, COUNT(*) FROM ' . $this->orders() . ' o WHERE o.created_at >= ? AND o.created_at < ? AND COALESCE(o.currency, ?) = ? GROUP BY o.status');
        $stmt->execute([$period->start(), $period->end(), $this->shop(), $currency]);
        $counts = array_fill_keys(OrderStatus::ALL, 0);

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$status, $count]) {
            $status = OrderStatus::normalize((string) $status);
            $counts[$status] = ($counts[$status] ?? 0) + (int) $count;
        }

        $rows = [];

        foreach ($counts as $status => $count) {
            $rows[] = ['status' => (string) $status, 'orders' => $count];
        }

        return $rows;
    }

    /**
     * Best-selling SKUs. "revenue" is the sum of the order lines (before discounts, delivery and taxes of the whole order).
     *
     * @return array<int,array{name:string,sku:string,quantity:int,revenue:float}>
     */
    public function products(AnalyticsPeriod $period, string $currency, string $by): array
    {
        [$where, $params] = $this->salesWhere($period, $currency);
        $order = $by === 'quantity' ? 'qty DESC, rev DESC' : 'rev DESC, qty DESC';
        $stmt = Connection::getInstance()->prepare(
            'SELECT MAX(oi.name) name, MAX(oi.sku) sku, SUM(oi.quantity) qty, SUM(' . self::lineTotal() . ') rev FROM ' . $this->t('order_items') . ' oi JOIN ' . $this->orders() . " o ON o.id = oi.order_id WHERE {$where}"
            . " GROUP BY COALESCE(NULLIF(oi.sku, ''), CONCAT('p', oi.product_id), oi.name) ORDER BY {$order}, name LIMIT " . self::TOP
        );
        $stmt->execute($params);

        return array_map(fn (array $r): array => ['name' => (string) $r['name'], 'sku' => (string) ($r['sku'] ?? ''), 'quantity' => (int) $r['qty'], 'revenue' => round((float) $r['rev'], 2)], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Lines grouped by a joined table (category, brand). A line whose product is gone or has no such value goes to the row with name null.
     *
     * @return array<int,array{name:?string,quantity:int,revenue:float}>
     */
    private function grouped(AnalyticsPeriod $period, string $currency, string $idColumn, string $nameColumn, string $joins): array
    {
        [$where, $params] = $this->salesWhere($period, $currency);
        $stmt = Connection::getInstance()->prepare(
            "SELECT {$idColumn} gid, MAX({$nameColumn}) gname, SUM(oi.quantity) qty, SUM(" . self::lineTotal() . ') rev FROM ' . $this->t('order_items') . ' oi JOIN ' . $this->orders() . " o ON o.id = oi.order_id {$joins} WHERE {$where}"
            . " GROUP BY {$idColumn} ORDER BY rev DESC, qty DESC LIMIT " . self::TOP
        );
        $stmt->execute($params);

        return array_map(fn (array $r): array => ['name' => $r['gname'] !== null ? (string) $r['gname'] : null, 'quantity' => (int) $r['qty'], 'revenue' => round((float) $r['rev'], 2)], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Orders and money by a column of the order (country, delivery method, payment method). Values beyond the top are one "other" row.
     *
     * @param array{revenue:float,orders:int} $summary
     * @return array<int,array{key:?string,orders:int,revenue:float,other:bool}>
     */
    private function orderBreakdown(AnalyticsPeriod $period, string $currency, string $column, array $summary): array
    {
        [$where, $params] = $this->salesWhere($period, $currency);
        $stmt = Connection::getInstance()->prepare("SELECT NULLIF(TRIM({$column}), '') k, COUNT(*) n, SUM(o.total) r FROM " . $this->orders() . " o WHERE {$where} GROUP BY k ORDER BY n DESC, r DESC, k LIMIT " . (self::TOP + 1));
        $stmt->execute($params);
        $rows = array_map(fn (array $r): array => ['key' => $r['k'] !== null ? (string) $r['k'] : null, 'orders' => (int) $r['n'], 'revenue' => round((float) $r['r'], 2), 'other' => false], $stmt->fetchAll(\PDO::FETCH_ASSOC));

        if (count($rows) > self::TOP) {
            array_pop($rows);
            $rows[] = ['key' => null, 'orders' => max(0, $summary['orders'] - array_sum(array_column($rows, 'orders'))), 'revenue' => round(max(0.0, $summary['revenue'] - array_sum(array_column($rows, 'revenue'))), 2), 'other' => true];
        }

        return $rows;
    }

    /**
     * SKUs that are almost out of stock (available = on hand - reserved <= LOW_STOCK). Not tied to the period.
     *
     * @return array{total:int,rows:array<int,array{name:string,sku:string,available:int,on_hand:int,reserved:int}>}
     */
    public function lowStock(): array
    {
        return $this->cache->remember('analytics:low_stock', self::CACHE_SECONDS, function (): array {
            $pdo = Connection::getInstance();
            $from = ' FROM ' . $this->t('product_variants') . ' v JOIN ' . $this->t('products') . ' p ON p.id = v.product_id JOIN ' . $this->t('stock_items') . ' s ON s.variant_id = v.id WHERE v.is_active = 1 AND (s.on_hand - s.reserved) <= ' . (int) self::LOW_STOCK;
            $total = (int) $pdo->query('SELECT COUNT(*)' . $from)->fetchColumn();
            $rows = $pdo->query('SELECT p.name, v.sku, s.on_hand, s.reserved, (s.on_hand - s.reserved) available' . $from . ' ORDER BY available, p.name, v.sku LIMIT ' . self::LOW_STOCK_LIST)->fetchAll(\PDO::FETCH_ASSOC);

            return ['total' => $total, 'rows' => array_map(fn (array $r): array => ['name' => (string) $r['name'], 'sku' => (string) $r['sku'], 'available' => (int) $r['available'], 'on_hand' => (int) $r['on_hand'], 'reserved' => (int) $r['reserved']], $rows)];
        });
    }

    /**
     * Change against the previous period.
     *
     * @return array{percent:?float,direction:string} percent is null when there is nothing to compare with
     */
    public static function delta(float|int $current, float|int $previous): array
    {
        if ($previous == 0) {
            return ['percent' => null, 'direction' => $current > 0 ? 'up' : 'flat'];
        }

        $percent = round(($current - $previous) / $previous * 100, 1);

        return ['percent' => $percent, 'direction' => $percent > 0 ? 'up' : ($percent < 0 ? 'down' : 'flat')];
    }

    /** @return array{0:string,1:array<int,string>} the WHERE of the sales of the period in the currency (alias o) */
    private function salesWhere(AnalyticsPeriod $period, string $currency): array
    {
        return ['o.status NOT IN (?, ?) AND o.created_at >= ? AND o.created_at < ? AND COALESCE(o.currency, ?) = ?', [...self::NOT_SALES, $period->start(), $period->end(), $this->shop(), $currency]];
    }

    private static function lineTotal(): string
    {
        return 'COALESCE(oi.line_total, oi.quantity * oi.price)';
    }

    private function shop(): string
    {
        return strtoupper($this->currencies->currentCode());
    }

    private function orders(): string
    {
        return $this->t('orders');
    }

    private function t(string $table): string
    {
        return Connection::getQuotedTableName($table);
    }
}
