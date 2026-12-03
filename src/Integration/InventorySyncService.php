<?php

declare(strict_types=1);

namespace App\Integration;

use App\Inventory\InventoryProviderInterface;
use App\Inventory\StockException;
use App\Services\StockLocationService;
use CoreCommerce\Core\Database\Connection;

/**
 * The way a WMS / ERP adapter writes what the OUTSIDE system says into the shop (a webhook or a scheduled import):
 * "SKU X has N pieces in location Y". Setting an absolute number is idempotent: the same message twice changes nothing the second time.
 * The movement gets the reference "<driver>:<ref>", so EventRelay does not send it back to the same system.
 */
class InventorySyncService
{
    public function __construct(private InventoryProviderInterface $inventory, private StockLocationService $locations)
    {
    }

    /**
     * @param string $driver code of the adapter (becomes the prefix of the reference)
     * @param string|null $locationCode null = the total of the SKU
     * @param bool $createLocation create the location when it does not exist yet (its name is the code)
     * @return bool false when the SKU is not in the shop (the caller decides whether that matters)
     * @throws StockException
     */
    public function setLevel(string $driver, string $sku, int $onHand, ?string $locationCode = null, ?string $ref = null, bool $createLocation = false): bool
    {
        $stmt = Connection::getInstance()->prepare('SELECT id FROM ' . Connection::getQuotedTableName('product_variants') . ' WHERE sku = ?');
        $stmt->execute([$sku]);
        $variantId = $stmt->fetchColumn();

        if ($variantId === false) {
            return false;
        }

        $locationId = null;

        if ($locationCode !== null) {
            $location = $this->locations->findByCode(strtolower($locationCode));

            if ($location === null && $createLocation) {
                $location = $this->locations->ensure($locationCode, $locationCode);
            }

            if ($location === null) {
                throw new StockException('error_stock_location_unknown');
            }

            $locationId = $location['id'];
        }

        $reference = $driver . ':' . ($ref ?? 'sync');
        $this->inventory->correct((int) $variantId, max(0, $onHand), null, null, $reference, $locationId);

        return true;
    }
}
