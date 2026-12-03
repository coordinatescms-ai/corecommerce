<?php

namespace App\Catalog;

use CoreCommerce\Core\Application;

/**
 * How many product cards stand in a row of a catalog page, and the page size that follows from it:
 * 3 in a row -> 9 products per portion, 4 in a row -> 12 (always three full rows, so the last row is never half empty).
 * One setting (CATALOG_COLUMNS in .env -> config catalog.columns); the grid classes and the page size cannot disagree.
 */
final class CatalogLayout
{
    public const ROWS = 3;
    public const ALLOWED = [3, 4];
    public const DEFAULT = 3;

    public static function columns(): int
    {
        $value = (int) (Application::getInstance()->getConfig('catalog.columns') ?? self::DEFAULT);

        return in_array($value, self::ALLOWED, true) ? $value : self::DEFAULT;
    }

    public static function perPage(): int
    {
        return self::columns() * self::ROWS;
    }
}
