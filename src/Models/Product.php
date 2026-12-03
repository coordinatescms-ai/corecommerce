<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class Product extends Model
{
    protected static string $table = 'products';
    protected static string $primaryKey = 'id';
}
