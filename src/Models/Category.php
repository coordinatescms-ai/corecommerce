<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class Category extends Model
{
    protected static string $table = 'categories';
    protected static string $primaryKey = 'id';
}
