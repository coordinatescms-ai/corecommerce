<?php

namespace App\Admin\Controllers;

use App\Delivery\CarrierRegistry;
use App\Services\CarrierSettingsService;
use App\Services\DeliveryMethodService;
use App\Services\DeliverySettingsService;
use App\Support\Queue\DatabaseQueue;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\TransactionManager;

/** Settings → Delivery. */
class DeliveryController extends BaseController
{
    public function index()
    {
        $this->page($this->settings()->formValues());
    }

    public function saveGeneral()
    {
        $result = $this->settings()->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_delivery_saved');
        $this->redirect('/admin/settings/delivery');
    }

    public function saveCarrier($code)
    {
        $code = (string) $code;
        $registry = $this->make(CarrierRegistry::class);
        $errors = [];
        $values = [];
        $methodValues = null;
        $saved = false;

        try {
            // Settings and the carrier's delivery method are saved together or not at all.
            TransactionManager::transaction(function () use ($code, $registry, &$errors, &$values, &$methodValues, &$saved) {
                $settings = $this->make(CarrierSettingsService::class)->save($code, $this->request()->post->all());
                $method = $registry->has($code) && !$registry->isBuiltin($code)
                    ? $this->methods()->saveForCarrier($code, $this->request()->post->all())
                    : ['saved' => true, 'errors' => [], 'values' => []];

                $errors = $settings['errors'] + $method['errors'];
                $values = $settings['values'];
                $methodValues = $method['values'] !== [] ? $method['values'] : null;
                $saved = $settings['saved'] && $method['saved'];

                if (!$saved) {
                    throw new \RuntimeException('rollback');
                }
            });
        } catch (\RuntimeException $e) {
            if ($saved || $errors === []) {
                throw $e;
            }
        }

        if (!$saved) {
            http_response_code(422);
            $this->page($this->settings()->formValues(), [], [], [$code => ['errors' => $errors, 'values' => $values, 'method_values' => $methodValues]]);

            return;
        }

        Flash::add('success', 'flash_delivery_carrier_saved');
        $this->redirect('/admin/settings/delivery#carrier-' . rawurlencode($code));
    }

    public function createMethod()
    {
        $this->methodPage(null, $this->methods()->emptyValues());
    }

    public function storeMethod()
    {
        $result = $this->methods()->save(null, $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->methodPage(null, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_delivery_method_created');
        $this->redirect('/admin/settings/delivery');
    }

    public function editMethod($id)
    {
        $method = $this->methods()->find((int) $id);

        if ($method === null) {
            $this->notFound();

            return;
        }

        $this->methodPage($method, $method);
    }

    public function updateMethod($id)
    {
        $method = $this->methods()->find((int) $id);

        if ($method === null) {
            $this->notFound();

            return;
        }

        $result = $this->methods()->save($method['id'], $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->methodPage($method, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_delivery_method_updated');
        $this->redirect('/admin/settings/delivery');
    }

    public function destroyMethod($id)
    {
        $deleted = $this->methods()->delete((int) $id);

        Flash::add($deleted ? 'success' : 'error', $deleted ? 'flash_delivery_method_deleted' : 'error_delivery_not_found');
        $this->redirect('/admin/settings/delivery');
    }

    private function page(array $values, array $errors = [], array $params = [], array $carrierFailures = []): void
    {
        $translator = $this->make('translator');
        $registry = $this->make(CarrierRegistry::class);
        $forms = $this->make(CarrierSettingsService::class)->forms();
        $queue = ['pending' => 0, 'failed' => 0];

        try {
            $queue = $this->make(DatabaseQueue::class)->stats();
        } catch (\Throwable $e) {
            error_log('Queue stats: ' . $e->getMessage());
        }

        foreach ($forms as $code => &$form) {
            $form['errors'] = $carrierFailures[$code]['errors'] ?? [];
            $existing = $form['method'];
            $form['method_values'] = $carrierFailures[$code]['method_values'] ?? [
                'method_name' => $existing['name'] ?? $translator->trans($form['carrier']->labelKey()),
                'method_description' => $existing['description'] ?? '',
                'method_price' => $existing['price'] ?? '0.00',
                'method_sort_order' => $existing['sort_order'] ?? $this->methods()->emptyValues()['sort_order'],
                'method_is_enabled' => $existing['is_enabled'] ?? false,
            ];

            foreach ($form['fields'] as &$row) {
                if (isset($carrierFailures[$code]['values'][$row['field']->key])) {
                    $row['value'] = $carrierFailures[$code]['values'][$row['field']->key];
                }
            }
            unset($row);
        }
        unset($form);

        $carrierNames = [];

        foreach ($registry->all() as $code => $carrier) {
            $carrierNames[$code] = $translator->trans($carrier->labelKey());
        }

        $this->view('admin/settings/delivery', [
            'user' => Auth::user(),
            'active_tab' => 'delivery',
            'values' => $values,
            'errors' => $errors,
            'params' => $params,
            'methods' => $this->methods()->all(),
            'carrier_names' => $carrierNames,
            'carrier_forms' => $forms,
            'queue' => $queue,
            'limits' => ['countries' => DeliverySettingsService::MAX_COUNTRIES],
        ]);
    }

    private function methodPage(?array $method, array $values, array $errors = [], array $params = []): void
    {
        $translations = $this->make(\App\Translation\TranslationForm::class);

        if ($method !== null && !isset($values['translations'])) {
            $values['translations'] = $translations->stored(\App\Translation\TranslationSchema::DELIVERY_METHOD, (int) $method['id']);
        }

        $translator = $this->make('translator');
        $carriers = [];

        foreach ($this->make(CarrierRegistry::class)->all() as $code => $carrier) {
            $carriers[] = ['value' => $code, 'label' => $translator->trans($carrier->labelKey())];
        }

        // A method whose plugin was switched off keeps showing its carrier, so that saving does not silently change it.
        if ($method !== null && !$method['carrier_available']) {
            $carriers[] = ['value' => $method['carrier'], 'label' => $method['carrier'] . ' — ' . $translator->trans('delivery_carrier_unavailable')];
        }

        $this->view('admin/settings/delivery_method', [
            'user' => Auth::user(),
            'active_tab' => 'delivery',
            'translation_languages' => $translations->languages(),
            'method' => $method,
            'values' => $values,
            'errors' => $errors,
            'params' => $params,
            'carriers' => $carriers,
            'limits' => [
                'name' => DeliveryMethodService::NAME_MAX,
                'description' => DeliveryMethodService::DESCRIPTION_MAX,
                'address' => DeliveryMethodService::ADDRESS_MAX,
                'sort' => DeliveryMethodService::SORT_MAX,
            ],
            'pickup_carrier' => DeliveryMethodService::PICKUP_CARRIER,
        ]);
    }

    private function settings(): DeliverySettingsService
    {
        return $this->make(DeliverySettingsService::class);
    }

    private function methods(): DeliveryMethodService
    {
        return $this->make(DeliveryMethodService::class);
    }
}
