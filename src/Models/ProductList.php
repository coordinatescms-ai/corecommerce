<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class ProductList extends Model
{
    protected static string $table = 'product_lists';
    protected static string $primaryKey = 'id';
}
