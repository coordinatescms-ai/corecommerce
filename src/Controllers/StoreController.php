<?php

namespace App\Controllers;

use App\Support\StoreInfo;
use CoreCommerce\Controllers\BaseController;

class StoreController extends BaseController
{
    /** Web App Manifest (Android icons). 404 when no Android icon is set. */
    public function manifest()
    {
        $store = $this->make(StoreInfo::class);
        $icons = [];

        foreach ([[$store->getAndroidIcon192Url(), '192x192'], [$store->getAndroidIcon512Url(), '512x512']] as [$url, $sizes]) {
            if ($url !== null) {
                $icons[] = ['src' => $url, 'sizes' => $sizes, 'type' => 'image/png'];
            }
        }

        if ($icons === []) {
            http_response_code(404);

            return;
        }

        header('Content-Type: application/manifest+json; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo json_encode([
            'name' => $store->getName(),
            'short_name' => mb_substr($store->getName(), 0, 12),
            'start_url' => '/',
            'display' => 'standalone',
            'icons' => $icons,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
