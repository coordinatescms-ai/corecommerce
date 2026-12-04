<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Database;

/** The database server cannot be reached or refuses the login (wrong host, port, name, user or password). */
class DatabaseConnectionException extends \RuntimeException
{
}
