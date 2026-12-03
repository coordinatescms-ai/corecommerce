<?php

declare(strict_types=1);

namespace App\Feed;

use CoreCommerce\Core\Database\Connection;

/** One build of a feed at a time (a cron run and a button of the admin must not write the same file together). */
final class FeedLock
{
    /**
     * Runs $work under the named lock of the database.
     *
     * @template T
     * @param callable():T $work
     * @param callable():void $busy called (and expected to throw) when another build holds the lock
     * @return T
     */
    public static function run(string $name, callable $work, callable $busy): mixed
    {
        $pdo = Connection::getInstance();
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);

        if ((int) $lock->fetchColumn() !== 1) {
            $busy();
        }

        try {
            return $work();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }
}
