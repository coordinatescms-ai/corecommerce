<?php

declare(strict_types=1);

namespace App\Feed;

use CoreCommerce\Core\Database\Connection;

/**
 * The common part of the journal tables of the integrations (hotline_logs, gmc_logs, prom_logs): the table name and the clean-up.
 * Writing and reading a record differ per plugin (each journal keeps its own columns), so they stay in the plugin.
 * Dates are UTC and come from PHP.
 */
abstract class JournalRepository
{
    /** How long a record is kept; a plugin overrides it. */
    public const KEEP_DAYS = 14;

    /** Name of the table without the prefix, e.g. 'gmc_logs'. */
    abstract protected function tableName(): string;

    /** Deletes the records older than $days (the plugin's KEEP_DAYS when empty); returns how many. */
    public function purge(?int $days = null): int
    {
        $days ??= static::KEEP_DAYS;
        $stmt = Connection::getInstance()->prepare('DELETE FROM ' . $this->table() . ' WHERE created_at < ?');
        $stmt->execute([gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400)]);

        return $stmt->rowCount();
    }

    protected function table(): string
    {
        return Connection::getQuotedTableName($this->tableName());
    }
}
