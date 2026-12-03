<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class AttributeValue extends Model
{
    protected static string $table = 'attribute_values';
    protected static string $primaryKey = 'id';
}
