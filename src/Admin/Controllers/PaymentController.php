<?php

namespace App\Admin\Controllers;

use App\Payment\GatewayRegistry;
use App\Payment\GatewaySettingsService;
use App\Services\PaymentMethodService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Settings → Payment. */
class PaymentController extends BaseController
{
    public function index()
    {
        $this->page([]);
    }

    /** Settings a gateway plugin declares (keys, test mode). */
    public function saveGateway($code)
    {
        $code = (string) $code;
        $result = $this->make(GatewaySettingsService::class)->save($code, $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->page([$code => ['errors' => $result['errors'], 'values' => $result['values']]]);

            return;
        }

        Flash::add('success', 'flash_payment_gateway_saved');
        $this->redirect('/admin/settings/payment#gateway-' . rawurlencode($code));
    }

    /** @param array<string,array{errors:array,values:array}> $failed gateway code => what was refused (shown again instead of the saved values) */
    private function page(array $failed): void
    {
        $forms = $this->make(GatewaySettingsService::class)->forms();

        foreach ($failed as $code => $state) {
            if (!isset($forms[$code])) {
                continue;
            }

            foreach ($forms[$code]['fields'] as $i => $row) {
                if (array_key_exists($row['field']->key, $state['values'])) {
                    $forms[$code]['fields'][$i]['value'] = $state['values'][$row['field']->key];
                }
            }
        }

        $this->view('admin/settings/payment', [
            'user' => Auth::user(),
            'active_tab' => 'payment',
            'methods' => $this->methods()->all(),
            'gateway_names' => $this->gatewayNames(),
            'gateway_forms' => $forms,
            'gateway_errors' => array_map(fn (array $s): array => $s['errors'], $failed),
        ]);
    }

    public function create()
    {
        $this->form(null, $this->methods()->emptyValues());
    }

    public function store()
    {
        $result = $this->methods()->save(null, $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->form(null, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_payment_method_created');
        $this->redirect('/admin/settings/payment');
    }

    public function edit($id)
    {
        $method = $this->methods()->find((int) $id);

        if ($method === null) {
            $this->notFound();

            return;
        }

        $this->form($method, $method);
    }

    public function update($id)
    {
        $method = $this->methods()->find((int) $id);

        if ($method === null) {
            $this->notFound();

            return;
        }

        $result = $this->methods()->save($method['id'], $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->form($method, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_payment_method_updated');
        $this->redirect('/admin/settings/payment');
    }

    public function destroy($id)
    {
        $deleted = $this->methods()->delete((int) $id);

        Flash::add($deleted ? 'success' : 'error', $deleted ? 'flash_payment_method_deleted' : 'error_payment_not_found');
        $this->redirect('/admin/settings/payment');
    }

    private function form(?array $method, array $values, array $errors = [], array $params = []): void
    {
        $translations = $this->make(\App\Translation\TranslationForm::class);

        if ($method !== null && !isset($values['translations'])) {
            $values['translations'] = $translations->stored(\App\Translation\TranslationSchema::PAYMENT_METHOD, (int) $method['id']);
        }

        $gateways = [];

        foreach ($this->gatewayNames() as $code => $name) {
            $gateways[] = ['value' => $code, 'label' => $name];
        }

        // A method whose gateway is not installed keeps showing it, so that saving does not silently change it.
        if ($method !== null && !$method['gateway_available']) {
            $gateways[] = ['value' => $method['gateway'], 'label' => $method['gateway'] . ' — ' . $this->make('translator')->trans('payment_gateway_unavailable')];
        }

        $this->view('admin/settings/payment_method', [
            'user' => Auth::user(),
            'active_tab' => 'payment',
            'translation_languages' => $translations->languages(),
            'method' => $method,
            'values' => $values,
            'errors' => $errors,
            'params' => $params,
            'gateways' => $gateways,
            'limits' => ['name' => PaymentMethodService::NAME_MAX, 'description' => PaymentMethodService::DESCRIPTION_MAX, 'sort' => PaymentMethodService::SORT_MAX],
        ]);
    }

    /** @return array<string,string> gateway code => translated name */
    private function gatewayNames(): array
    {
        $translator = $this->make('translator');
        $names = [];

        foreach ($this->make(GatewayRegistry::class)->all() as $code => $gateway) {
            $names[$code] = $translator->trans($gateway->labelKey());
        }

        return $names;
    }

    private function methods(): PaymentMethodService
    {
        return $this->make(PaymentMethodService::class);
    }
}
