<?php

namespace App\Services;

use App\Support\StoreMode;

/** Saves the status of the shop (the "Store status" card of System). */
class StoreStatusService
{
    public function __construct(private SettingsService $settings)
    {
    }

    public function current(): string
    {
        return StoreMode::normalize($this->settings->get(GeneralSettingsService::PREFIX . 'status'));
    }

    /** @return string|null a translation key of the error */
    public function save(mixed $status): ?string
    {
        if (!is_string($status) || !in_array($status, StoreMode::ALL, true)) {
            return 'error_store_status_invalid';
        }

        $this->settings->setMany([GeneralSettingsService::PREFIX . 'status' => $status]);

        return null;
    }
}
