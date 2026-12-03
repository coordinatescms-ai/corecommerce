<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class Brand extends Model
{
    protected static string $table = 'brands';
    protected static string $primaryKey = 'id';
}
