<?php

namespace App\Update;

use App\Plugins\CoreVersion;

/** "A newer version is waiting": what the badge on the «Updates» tab of the settings shows. Reads the result of the last check only (no network). */
class UpdateNotice
{
    public function __construct(private UpdateSettings $settings)
    {
    }

    /** The newer version found by the last check, null when there is none. A failure here must never break a page. */
    public function version(): ?string
    {
        try {
            $version = $this->settings->lastCheck()['available']['version'] ?? null;

            return is_string($version) && version_compare($version, CoreVersion::current(), '>') ? $version : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
