<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Attributes\AttributeType;
use App\Models\Attribute;
use App\Services\AttributeService;
use App\Services\CategoryService;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

class AttributeController extends BaseController
{
    public function index()
    {
        $this->view('admin/attributes/index', [
            'user' => Auth::user(),
            'rows' => $this->attributes()->rows(),
        ]);
    }

    public function create()
    {
        $this->form(null, $this->emptyValues());
    }

    public function store()
    {
        $result = $this->attributes()->save($this->request()->post->all());

        if ($result['attribute'] === null) {
            http_response_code(422);
            $this->form(null, $result['values'], $result['errors']);

            return;
        }

        Flash::add('success', 'flash_attribute_created');
        $this->redirect('/admin/attributes/' . (int) $result['attribute']->id . '/edit');
    }

    public function edit($id)
    {
        $attribute = $this->findOrFail($id);

        $this->form($attribute, $this->valuesOf($attribute));
    }

    public function update($id)
    {
        $attribute = $this->findOrFail($id);
        $result = $this->attributes()->save($this->request()->post->all(), $attribute);

        if ($result['attribute'] === null) {
            http_response_code(422);
            $this->form($attribute, $result['values'], $result['errors']);

            return;
        }

        Flash::add('success', 'flash_attribute_updated');
        $this->redirect('/admin/attributes/' . (int) $attribute->id . '/edit');
    }

    public function destroy($id)
    {
        $attribute = $this->findOrFail($id);
        $error = $this->attributes()->delete($attribute);

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_attribute_deleted');
        $this->redirect('/admin/attributes');
    }

    private function form(?Attribute $attribute, array $values, array $errors = []): void
    {
        $service = $this->attributes();
        $translator = $this->make('translator');
        $types = [];

        foreach (AttributeType::cases() as $type) {
            $types[] = ['value' => $type->value, 'label' => $translator->trans($type->labelKey())];
        }

        $groups = [['value' => '', 'label' => $translator->trans('attribute_no_group')]];

        foreach ($service->groupOptions() as $option) {
            $groups[] = $option;
        }

        $groups[] = ['value' => AttributeService::NEW_GROUP, 'label' => $translator->trans('attribute_group_new_option')];

        $hasValueTypes = array_values(array_map(fn (AttributeType $t) => $t->value, array_filter(AttributeType::cases(), fn (AttributeType $t) => $t->hasValues())));

        $this->view('admin/attributes/form', [
            'user' => Auth::user(),
            'attribute' => $attribute,
            'values' => $values,
            'errors' => $errors,
            'type_options' => $types,
            'group_options' => $groups,
            'translation_languages' => $this->make(TranslationForm::class)->languages(),
            'category_options' => $this->categoryOptions(),
            'value_types' => $hasValueTypes,
            'type_locked' => $attribute !== null && $service->isUsed((int) $attribute->id),
            'rules' => [
                'group_name_min' => \App\Services\AttributeGroupService::NAME_MIN,
                'group_name_max' => \App\Services\AttributeGroupService::NAME_MAX,
                'name_min' => AttributeService::NAME_MIN,
                'name_max' => AttributeService::NAME_MAX,
                'code_max' => AttributeService::CODE_MAX,
                'unit_max' => AttributeService::UNIT_MAX,
                'scale_max' => AttributeService::SCALE_MAX,
                'label_max' => AttributeService::LABEL_MAX,
                'new_values_max' => AttributeService::NEW_VALUES_MAX,
            ],
        ]);
    }

    /**
     * @return array<int, array{id: int, label: string}> categories in tree order, indented
     */
    private function categoryOptions(): array
    {
        $options = [];

        foreach ($this->make(CategoryService::class)->parentOptions(null) as $option) {
            $options[] = ['id' => $option['id'], 'label' => str_repeat('— ', $option['depth']) . $option['name']];
        }

        return $options;
    }

    private function emptyValues(): array
    {
        return [
            'name' => '', 'code' => '', 'type' => AttributeType::Select->value, 'unit' => '', 'number_scale' => '0',
            'group_raw' => '', 'new_group' => '', 'group_id' => null, 'is_filterable' => true, 'sort_order' => '0',
            'category_ids' => [], 'value_rows' => [], 'new_values' => '',
            'translations' => [], 'value_translations' => [],
        ];
    }

    private function valuesOf(Attribute $attribute): array
    {
        $id = (int) $attribute->id;
        $valueRows = $this->attributes()->valueRows($id);
        $translations = $this->make(TranslationForm::class);

        return [
            'name' => (string) $attribute->name,
            'code' => (string) $attribute->code,
            'type' => (string) $attribute->type,
            'unit' => (string) ($attribute->unit ?? ''),
            'number_scale' => (string) (int) $attribute->number_scale,
            'group_raw' => (string) $attribute->group_id,
            'new_group' => '',
            'group_id' => $attribute->group_id !== null ? (int) $attribute->group_id : null,
            'is_filterable' => (int) $attribute->is_filterable === 1,
            'sort_order' => (string) (int) $attribute->sort_order,
            'category_ids' => $this->attributes()->categoryIds($id),
            'value_rows' => $valueRows,
            'new_values' => '',
            'translations' => $translations->stored(TranslationSchema::ATTRIBUTE, $id),
            'value_translations' => $translations->storedMany(TranslationSchema::ATTRIBUTE_VALUE, array_column($valueRows, 'id')),
        ];
    }

    private function findOrFail(mixed $id): Attribute
    {
        $id = (string) $id;
        $attribute = ctype_digit($id) && strlen($id) <= 18 && (int) $id > 0 ? Attribute::find((int) $id) : null;

        if ($attribute === null) {
            $this->notFound();
        }

        return $attribute;
    }

    private function attributes(): AttributeService
    {
        return $this->make(AttributeService::class);
    }
}
