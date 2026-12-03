<?php

namespace App\Services;

use App\Support\StoreInfo;

/** The short "System" facts of the admin home page. The detailed "System info" block of System → is built on the same service later. */
class SystemSummaryService
{
    public function __construct(private StoreInfo $store)
    {
    }

    /** @return array{php_version:string,server:string,store_mode:string} store_mode: development|release|maintenance */
    public function summary(): array
    {
        $server = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');
        $server = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $server) ?? '');

        return [
            'php_version' => PHP_VERSION,
            'server' => $server !== '' ? mb_substr($server, 0, 80) : PHP_SAPI,
            'store_mode' => $this->store->mode(),
        ];
    }
}
