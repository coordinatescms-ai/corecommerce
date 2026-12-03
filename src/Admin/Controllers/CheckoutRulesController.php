<?php

namespace App\Admin\Controllers;

use App\Checkout\Action;
use App\Checkout\Condition;
use App\Checkout\Rule;
use App\Checkout\RuleContext;
use App\Checkout\RuleEngine;
use App\Services\CheckoutRuleService;
use App\Services\CountryOptionsService;
use App\Services\CurrencyService;
use App\Services\DeliveryMethodService;
use App\Services\PaymentMethodService;
use App\Services\TaxClassService;
use App\Services\TaxRateService;
use App\Services\TaxSettingsService;
use App\Tax\TaxProviderRegistry;
use App\Support\Money;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Settings → Checkout: the rules of the Rules Engine and a place to try them. */
class CheckoutRulesController extends BaseController
{
    public function index()
    {
        $this->page();
    }

    /** "What would happen to an order like this?" — runs the enabled rules on typed values; nothing is saved. */
    public function test()
    {
        $input = [];

        foreach (['subtotal', 'quantity', 'country', 'region', 'customer', 'delivery', 'payment'] as $key) {
            $input[$key] = trim($this->request()->post->string($key));
            if ($key === 'subtotal') {
                $input[$key] = Money::clean($input[$key]);
            }
        }

        $digits = $this->currency()->current()->decimals;
        $errors = [];

        if (!preg_match(Money::pattern($digits), $input['subtotal'])) {
            $errors['subtotal'] = 'error_checkout_amount_invalid';
        }

        if (!preg_match('/^\d{1,6}$/', $input['quantity'])) {
            $errors['quantity'] = 'error_checkout_quantity_invalid';
        }

        $country = strtoupper($input['country']);

        if ($country !== '' && !\App\Delivery\IsoCountries::isValid($country)) {
            $errors['country'] = 'error_checkout_country_invalid';
        }

        $region = strtoupper($input['region']);

        if ($region !== '' && !\App\Tax\RegionCatalog::isQualified($region)) {
            $errors['region'] = 'error_checkout_region_invalid';
        } elseif ($region !== '' && $country === '') {
            $errors['region'] = 'error_checkout_region_needs_country';
        } elseif ($region !== '' && !str_starts_with($region, $country . '-')) {
            $errors['region'] = 'error_checkout_region_other_country';
        }

        if ($errors !== []) {
            http_response_code(422);
            $this->page(['values' => $input, 'errors' => $errors, 'outcome' => null]);

            return;
        }

        $context = new RuleContext(
            Money::cents($input['subtotal']),
            (int) $input['quantity'],
            $country !== '' ? $country : null,
            $input['customer'] === 'user',
            ctype_digit($input['delivery']) && $input['delivery'] !== '' ? (int) $input['delivery'] : null,
            ctype_digit($input['payment']) && $input['payment'] !== '' ? (int) $input['payment'] : null,
            $region !== '' ? $region : null,
        );
        $outcome = (new RuleEngine())->evaluate($this->rules()->enabledRules(), $context);

        $this->page(['values' => $input, 'errors' => [], 'outcome' => $outcome]);
    }

    public function create()
    {
        $this->form(null, $this->rules()->emptyValues());
    }

    public function store()
    {
        $result = $this->rules()->save(null, $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->form(null, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_checkout_rule_created');
        $this->redirect('/admin/settings/checkout');
    }

    public function edit($id)
    {
        $rule = $this->rules()->find((int) $id);

        if ($rule === null) {
            $this->notFound();

            return;
        }

        $this->form($rule, $this->rules()->formValues($rule));
    }

    public function update($id)
    {
        $rule = $this->rules()->find((int) $id);

        if ($rule === null) {
            $this->notFound();

            return;
        }

        $result = $this->rules()->save($rule['id'], $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->form($rule, $result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_checkout_rule_updated');
        $this->redirect('/admin/settings/checkout');
    }

    public function destroy($id)
    {
        $deleted = $this->rules()->delete((int) $id);

        Flash::add($deleted ? 'success' : 'error', $deleted ? 'flash_checkout_rule_deleted' : 'error_checkout_rule_not_found');
        $this->redirect('/admin/settings/checkout');
    }

    /** @param array{values?: array, errors?: array, outcome?: mixed} $test */
    private function page(array $test = []): void
    {
        $translator = $this->make('translator');
        $rules = [];

        foreach ($this->rules()->all() as $rule) {
            $rule['conditions_text'] = array_map(fn (array $c): string => $this->describeCondition($c), $rule['conditions']);
            $rule['actions_text'] = array_map(fn (array $a): string => $this->describeAction($a), $rule['actions']);
            $rules[] = $rule;
        }

        $current = $this->currency()->current();
        $options = $this->methodOptions();

        $this->view('admin/settings/checkout', [
            'user' => Auth::user(),
            'active_tab' => 'checkout',
            'rules' => $rules,
            'test_values' => $test['values'] ?? ['subtotal' => number_format(0, $current->decimals, '.', ''), 'quantity' => '1', 'country' => '', 'region' => '', 'customer' => 'guest', 'delivery' => '', 'payment' => ''],
            'test_errors' => $test['errors'] ?? [],
            'outcome' => $test['outcome'] ?? null,
            'delivery_options' => $options['delivery'],
            'payment_options' => $options['payment'],
            'delivery_names' => array_column($options['delivery'], 'label', 'value'),
            'payment_names' => array_column($options['payment'], 'label', 'value'),
            'customer_options' => [['value' => 'guest', 'label' => $translator->trans('checkout_customer_guest')], ['value' => 'user', 'label' => $translator->trans('checkout_customer_user')]],
            'country_options' => $this->countryOptions([(string) ($test['values']['country'] ?? '')]),
            'region_list' => $this->make(CountryOptionsService::class)->regionOptions(strtoupper((string) ($test['values']['country'] ?? '')), $this->make('locale')->getLocale()),
        ] + $this->taxData());
    }

    /** The "Taxes" block of the page: switches, rates by zone, classes. */
    private function taxData(): array
    {
        $locale = $this->make('locale')->getLocale();
        $translator = $this->make('translator');
        $countries = $this->make(CountryOptionsService::class);
        $rates = [];

        foreach ($this->make(TaxRateService::class)->all() as $rate) {
            $rate['country_label'] = $countries->label($rate['country'], $locale);
            $rate['region_label'] = $rate['region'] !== '' ? $countries->regionLabel($rate['country'] . '-' . $rate['region'], $locale) : '';
            $rate['percent'] = rtrim(rtrim(number_format($rate['rate_bp'] / 100, 2, '.', ''), '0'), '.') ?: '0';
            $rates[] = $rate;
        }

        $providers = [];

        foreach ($this->make(TaxProviderRegistry::class)->all() as $code => $provider) {
            $providers[] = ['value' => $code, 'label' => $translator->trans($provider->labelKey())];
        }

        // No API provider installed: show the option anyway (disabled), so it is clear where such services will appear.
        if (count($providers) <= 1) {
            $providers[] = ['value' => 'api', 'label' => $translator->trans('tax_provider_api'), 'disabled' => true];
        }

        $classes = [];

        foreach ($this->make(TaxClassService::class)->all() as $class) {
            $class['zone_rates'] = array_values(array_filter($rates, fn (array $r): bool => $r['tax_class_id'] === $class['id']));
            $classes[] = $class;
        }

        return [
            'tax' => $this->make(TaxSettingsService::class)->formValues(),
            'tax_providers' => $providers,
            'tax_rates' => $rates,
            'tax_classes' => $classes,
        ];
    }

    private function form(?array $rule, array $values, array $errors = [], array $params = []): void
    {
        $translator = $this->make('translator');
        $options = $this->methodOptions();
        $current = $this->currency()->current();

        $fields = [];

        foreach (Condition::FIELDS as $field => $ops) {
            $fields[] = ['value' => $field, 'label' => $translator->trans('checkout_cond_' . $field)];
        }

        $types = [];

        foreach (Action::TYPES as $type => $kind) {
            $types[] = ['value' => $type, 'label' => $translator->trans('checkout_act_' . $type)];
        }

        $opLabels = [];

        foreach (array_unique(array_merge(...array_values(Condition::FIELDS))) as $op) {
            $opLabels[$op] = $translator->trans('checkout_op_' . $op);
        }

        $locales = $this->make('locale');
        $nameLocales = [];

        foreach ($this->rules()->locales() as $code) {
            $nameLocales[$code] = $locales->getLocaleFlag($code) . ' ' . $locales->getLocaleNativeName($code);
        }

        $this->view('admin/settings/checkout_rule', [
            'name_locales' => $nameLocales,
            'user' => Auth::user(),
            'active_tab' => 'checkout',
            'rule' => $rule,
            'values' => $values,
            'errors' => $errors,
            'params' => $params,
            'field_options' => $fields,
            'type_options' => $types,
            'field_ops' => Condition::FIELDS,
            'op_labels' => $opLabels,
            'condition_kinds' => [
                Condition::SUBTOTAL => 'text', Condition::QUANTITY => 'text', Condition::COUNTRY => 'countries', Condition::REGION => 'regions',
                Condition::CUSTOMER => 'customer', Condition::DELIVERY => 'delivery', Condition::PAYMENT => 'payment',
            ],
            'action_kinds' => [
                Action::MIN_ORDER => 'text', Action::DISCOUNT_PERCENT => 'text', Action::DISCOUNT_FIXED => 'text',
                Action::FEE_PERCENT => 'text', Action::FEE_FIXED => 'text',
                Action::FREE_DELIVERY => 'none', Action::HIDE_DELIVERY => 'delivery', Action::HIDE_PAYMENT => 'payment',
            ],
            'placeholders' => [
                'subtotal' => number_format(0, $current->decimals, '.', '') . ' ' . $current->symbol,
                'quantity' => '1',
                'min_order' => number_format(0, $current->decimals, '.', '') . ' ' . $current->symbol,
                'discount_fixed' => number_format(0, $current->decimals, '.', '') . ' ' . $current->symbol,
                'fee_fixed' => number_format(0, $current->decimals, '.', '') . ' ' . $current->symbol,
                'discount_percent' => '10 %', 'fee_percent' => '2.5 %',
            ],
            'delivery_options' => $options['delivery'],
            'payment_options' => $options['payment'],
            'customer_options' => [['value' => 'guest', 'label' => $translator->trans('checkout_customer_guest')], ['value' => 'user', 'label' => $translator->trans('checkout_customer_user')]],
            'country_options' => $this->countryOptions($this->selectedValues($values, Condition::COUNTRY)),
            'region_country_options' => $this->make(CountryOptionsService::class)->regionCountryOptions($this->make('locale')->getLocale(), $this->selectedValues($values, Condition::REGION)),
            'region_options' => $this->make(CountryOptionsService::class)->regionGroups($this->make('locale')->getLocale(), $this->selectedValues($values, Condition::REGION)),
            'limits' => ['name' => CheckoutRuleService::NAME_MAX, 'priority' => CheckoutRuleService::PRIORITY_MAX, 'conditions' => CheckoutRuleService::MAX_CONDITIONS, 'actions' => CheckoutRuleService::MAX_ACTIONS],
        ]);
    }

    /** @return array{delivery: array<int,array{value:string,label:string}>, payment: array<int,array{value:string,label:string}>} */
    private function methodOptions(): array
    {
        $pick = fn (array $methods): array => array_map(fn (array $m): array => ['value' => (string) $m['id'], 'label' => $m['name']], $methods);

        return ['delivery' => $pick($this->make(DeliveryMethodService::class)->all()), 'payment' => $pick($this->make(PaymentMethodService::class)->all())];
    }

    private function describeCondition(array $c): string
    {
        $t = $this->make('translator');
        $label = $t->trans('checkout_cond_' . $c['field']);
        $op = $t->trans('checkout_op_' . $c['op']);
        $value = match ($c['field']) {
            Condition::SUBTOTAL => $this->money((int) $c['value']),
            Condition::COUNTRY => implode(', ', array_map(fn (string $code): string => $this->make(CountryOptionsService::class)->label($code, $this->make('locale')->getLocale()), (array) $c['value'])),
            Condition::REGION => implode(', ', array_map(fn (string $v): string => $this->make(CountryOptionsService::class)->regionLabel($v, $this->make('locale')->getLocale()), (array) $c['value'])),
            Condition::CUSTOMER => $t->trans('checkout_customer_' . $c['value']),
            Condition::DELIVERY => $this->methodName('delivery', (int) $c['value']),
            Condition::PAYMENT => $this->methodName('payment', (int) $c['value']),
            default => (string) $c['value'],
        };

        return trim($label . ' ' . $op . ' ' . $value);
    }

    private function describeAction(array $a): string
    {
        $t = $this->make('translator');
        $label = $t->trans('checkout_act_' . $a['type']);
        $kind = Action::TYPES[$a['type']] ?? 'none';
        $value = match ($kind) {
            'money' => $this->money((int) $a['value']),
            'percent' => rtrim(rtrim(number_format(((int) $a['value']) / 100, 2, '.', ''), '0'), '.') . ' %',
            'method' => $this->methodName($a['type'] === Action::HIDE_DELIVERY ? 'delivery' : 'payment', (int) $a['value']),
            default => '',
        };

        return trim($label . ' ' . $value);
    }

    /** @return array<int,array{value:string,label:string}> */
    protected function countryOptions(array $keep = []): array
    {
        return $this->make(CountryOptionsService::class)->options($this->make('locale')->getLocale(), $keep);
    }

    /** @return string[] values already chosen in the conditions of a rule form for one field (countries or regions) */
    private function selectedValues(array $values, string $field): array
    {
        $codes = [];

        foreach ($values['conditions'] ?? [] as $row) {
            if (($row['field'] ?? '') === $field && is_array($row['value'] ?? null)) {
                $codes = array_merge($codes, $row['value']);
            }
        }

        return $codes;
    }

    private function money(int $cents): string
    {
        return $this->currency()->current()->format($cents / 100);
    }

    private function methodName(string $kind, int $id): string
    {
        foreach ($this->methodOptions()[$kind] as $option) {
            if ((int) $option['value'] === $id) {
                return $option['label'];
            }
        }

        return '#' . $id;
    }

    private function rules(): CheckoutRuleService
    {
        return $this->make(CheckoutRuleService::class);
    }

    private function currency(): CurrencyService
    {
        return $this->make(CurrencyService::class);
    }
}
