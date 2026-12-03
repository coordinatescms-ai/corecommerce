<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class ProductVariant extends Model
{
    protected static string $table = 'product_variants';
    protected static string $primaryKey = 'id';
}
