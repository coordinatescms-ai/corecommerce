<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class ProductImage extends Model
{
    protected static string $table = 'product_images';
    protected static string $primaryKey = 'id';
}
