<?php

namespace App\Models;

use CoreCommerce\Core\ORM\Model;

class UserRole extends Model
{
    protected static string $table = 'user_roles';
    protected static string $primaryKey = 'id';
}
