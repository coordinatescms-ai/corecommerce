<?php

namespace App\Admin\Controllers;

use App\Models\ProductList;
use App\Services\AppearanceLayout;
use App\Services\LocalizationSettingsService;
use App\Services\ProductListService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Settings → Appearance → Home page → Manual product lists: create, edit, enable, order and delete lists. */
class ProductListController extends BaseController
{
    private function backUrl(): string
    {
        return '/admin/settings/appearance#appearance-block-home-' . AppearanceLayout::position('home.lists');
    }

    public function create()
    {
        $this->form(null, $this->lists()->blankValues());
    }

    public function store()
    {
        $result = $this->lists()->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->form(null, $result['values'], $result['errors'], $result['params']);

            return;
        }

        $this->done('flash_list_created', $result['warnings']);
    }

    public function edit($id)
    {
        $list = $this->findOrFail($id);
        $this->form($list, $this->lists()->valuesOf($list));
    }

    public function update($id)
    {
        $list = $this->findOrFail($id);
        $result = $this->lists()->save($this->request()->post->all(), $list);

        if (!$result['saved']) {
            http_response_code(422);
            $this->form($list, $result['values'], $result['errors'], $result['params']);

            return;
        }

        $this->done('flash_list_updated', $result['warnings']);
    }

    public function toggle($id)
    {
        $this->lists()->toggle($this->findOrFail($id));
        Flash::add('success', 'flash_list_toggled');
        $this->redirect($this->backUrl());
    }

    public function destroy($id)
    {
        $this->lists()->delete($this->findOrFail($id));
        Flash::add('success', 'flash_list_deleted');
        $this->redirect($this->backUrl());
    }

    public function order()
    {
        if ($this->lists()->reorder($this->request()->post->get('order'))) {
            Flash::add('success', 'flash_list_order_saved');
        } else {
            Flash::add('error', 'error_banner_order_invalid_list');
        }

        $this->redirect($this->backUrl());
    }

    /** JSON for the search box of the form: SKUs and names that contain the typed text. */
    public function search()
    {
        $this->json(['items' => $this->lists()->search($this->request()->query->string('q'))]);
    }

    private function done(string $flash, array $warnings): void
    {
        Flash::add('success', $flash);

        foreach ($warnings as $warning) {
            Flash::add('warning', $warning);
        }

        $this->redirect($this->backUrl());
    }

    private function form(?ProductList $list, array $values, array $errors = [], array $params = []): void
    {
        $locales = $this->make('locale');
        $labels = [];

        foreach ($this->make(LocalizationSettingsService::class)->formValues()['locales'] as $code) {
            $labels[$code] = $locales->getLocaleFlag($code) . ' ' . $locales->getLocaleNativeName($code);
        }

        $this->view('admin/settings/list_form', [
            'user' => Auth::user(),
            'active_tab' => 'appearance',
            'back_url' => $this->backUrl(),
            'list' => $list,
            'values' => $values,
            'errors' => $errors,
            'params' => $params,
            'locales' => $labels,
            'title_max' => ProductListService::TITLE_MAX,
            'max_items' => ProductListService::MAX_ITEMS,
        ]);
    }

    private function findOrFail(mixed $id): ProductList
    {
        $id = (string) $id;
        $list = ctype_digit($id) && strlen($id) <= 9 && (int) $id > 0 ? $this->lists()->find((int) $id) : null;

        if ($list === null) {
            $this->notFound();
        }

        return $list;
    }

    private function lists(): ProductListService
    {
        return $this->make(ProductListService::class);
    }
}
