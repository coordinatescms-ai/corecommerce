<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class Attribute extends Model
{
    protected static string $table = 'attributes';
    protected static string $primaryKey = 'id';
}
