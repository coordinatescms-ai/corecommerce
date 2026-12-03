<?php

namespace App\Controllers;

use App\Delivery\IsoCountries;
use App\Support\StoreInfo;
use App\Tax\RegionCatalog;
use CoreCommerce\Controllers\BaseController;

/** Reference data for address forms: the regions of a country, in the language of the page. Read-only, the same for everybody. */
class GeoController extends BaseController
{
    public function regions($country)
    {
        $country = strtoupper((string) $country);
        $list = [];

        if (IsoCountries::isValid($country)) {
            foreach (RegionCatalog::regions($country, $this->make('locale')->getLocale()) as $code => $name) {
                $list[] = ['code' => (string) $code, 'name' => $name];
            }
        }

        header('Cache-Control: private, max-age=3600');
        $this->json(['country' => $country, 'regions' => $list]);
    }

    /** The phone mask of a country from the shop's settings (General → phone masks); null = none is set, the field stays free. */
    public function phone($country)
    {
        $country = strtoupper((string) $country);
        $mask = IsoCountries::isValid($country) ? $this->make(StoreInfo::class)->phoneMaskFor($country) : null;

        header('Cache-Control: private, max-age=300');
        $this->json(['country' => $country, 'mask' => $mask]);
    }
}
