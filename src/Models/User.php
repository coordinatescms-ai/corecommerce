<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class User extends Model
{
    protected static string $table = 'users';
    protected static string $primaryKey = 'id';
}
