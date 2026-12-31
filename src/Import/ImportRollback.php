<?php

declare(strict_types=1);

namespace App\Import;

/** Thrown to undo the transaction of a group of rows that must not be written (a check, or a row with a mistake). */
final class ImportRollback extends \RuntimeException
{
}
