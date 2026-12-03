<?php

namespace App\Admin\Controllers;

use App\Services\CountryOptionsService;
use App\Services\TaxClassService;
use App\Services\TaxRateService;
use App\Services\TaxSettingsService;
use App\Tax\RegionCatalog;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Settings → Checkout → Taxes: the switches, the rates by zone and the tax classes. The lists themselves are shown by CheckoutRulesController. */
class TaxController extends BaseController
{
    private const BACK = '/admin/settings/checkout#taxes';

    public function saveSettings()
    {
        $result = $this->make(TaxSettingsService::class)->save($this->request()->post->all());

        Flash::add($result['saved'] ? 'success' : 'error', $result['saved'] ? 'flash_tax_settings_saved' : (string) reset($result['errors']));
        $this->redirect(self::BACK);
    }

    // ---- classes ----

    public function classCreate()
    {
        $this->classForm(null, $this->classes()->emptyValues());
    }

    public function classStore()
    {
        $result = $this->classes()->save(null, $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->classForm(null, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_tax_class_created');
        $this->redirect(self::BACK);
    }

    public function classEdit($id)
    {
        $class = $this->classes()->find((int) $id);

        if ($class === null) {
            $this->notFound();

            return;
        }

        $this->classForm($class, ['name' => $class['name'], 'is_default' => $class['is_default']]);
    }

    public function classUpdate($id)
    {
        $class = $this->classes()->find((int) $id);

        if ($class === null) {
            $this->notFound();

            return;
        }

        $result = $this->classes()->save($class['id'], $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->classForm($class, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_tax_class_updated');
        $this->redirect(self::BACK);
    }

    public function classDestroy($id)
    {
        $error = $this->classes()->delete((int) $id);

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_tax_class_deleted');
        $this->redirect(self::BACK);
    }

    // ---- rates ----

    public function rateCreate()
    {
        $values = $this->rates()->emptyValues();
        $class = $this->classes()->find($this->request()->query->toInt('class'));

        if ($class !== null) {
            $values['tax_class_id'] = (string) $class['id'];
        }

        $this->rateForm(null, $values);
    }

    public function rateStore()
    {
        $result = $this->rates()->save(null, $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->rateForm(null, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_tax_rate_created');
        $this->redirect(self::BACK);
    }

    public function rateEdit($id)
    {
        $rate = $this->rates()->find((int) $id);

        if ($rate === null) {
            $this->notFound();

            return;
        }

        $this->rateForm($rate, $this->rates()->formValues($rate));
    }

    public function rateUpdate($id)
    {
        $rate = $this->rates()->find((int) $id);

        if ($rate === null) {
            $this->notFound();

            return;
        }

        $result = $this->rates()->save($rate['id'], $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->rateForm($rate, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_tax_rate_updated');
        $this->redirect(self::BACK);
    }

    public function rateDestroy($id)
    {
        $deleted = $this->rates()->delete((int) $id);

        Flash::add($deleted ? 'success' : 'error', $deleted ? 'flash_tax_rate_deleted' : 'error_tax_rate_not_found');
        $this->redirect(self::BACK);
    }

    private function classForm(?array $class, array $values, array $errors = [], array $params = []): void
    {
        $this->view('admin/settings/tax_class', [
            'user' => Auth::user(), 'active_tab' => 'checkout', 'class' => $class, 'values' => $values, 'errors' => $errors, 'params' => $params,
            'limit' => TaxClassService::NAME_MAX,
        ]);
    }

    private function rateForm(?array $rate, array $values, array $errors = [], array $params = []): void
    {
        $locale = $this->make('locale')->getLocale();
        $countries = $this->make(CountryOptionsService::class);
        $country = (string) ($values['country'] ?? '');
        $regions = [];

        foreach (RegionCatalog::regions($country, $locale) as $code => $name) {
            $regions[] = ['value' => (string) $code, 'label' => $name];
        }

        $this->view('admin/settings/tax_rate', [
            'user' => Auth::user(), 'active_tab' => 'checkout', 'rate' => $rate, 'values' => $values, 'errors' => $errors, 'params' => $params,
            'country_options' => array_merge([['value' => '', 'label' => $this->make('translator')->trans('geo_country_choose')]], $countries->options($locale, [(string) ($values['country'] ?? '')])),
            'region_list' => $regions,
            'class_options' => array_map(fn (array $c): array => ['value' => (string) $c['id'], 'label' => $c['name']], $this->classes()->all()),
            'limit' => TaxRateService::NAME_MAX,
        ]);
    }

    private function classes(): TaxClassService
    {
        return $this->make(TaxClassService::class);
    }

    private function rates(): TaxRateService
    {
        return $this->make(TaxRateService::class);
    }
}
