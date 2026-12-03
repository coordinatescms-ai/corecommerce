<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;

/**
 * Keeps the session cart in step with the prices of the shop. A cart remembers the price of each SKU; when the shop
 * currency is switched (general.price_epoch changes) those prices are no longer right and are read again.
 */
class CartPriceService
{
    public const NONE = '0';

    public function __construct(private SettingsService $settings)
    {
    }

    /** Marker of the current prices; changes whenever the shop currency is switched. */
    public function epoch(): string
    {
        return (string) $this->settings->get('general.price_epoch', self::NONE);
    }

    /**
     * Current prices of SKUs that can still be sold.
     *
     * @param int[] $variantIds
     * @return array<int,string> variant id => price
     */
    public function prices(array $variantIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $variantIds), fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT id, price FROM {$table} WHERE is_active = 1 AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $prices = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$id, $price]) {
            $prices[(int) $id] = (string) $price;
        }

        return $prices;
    }
}
