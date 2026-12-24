<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Models\Brand;
use App\Services\BrandService;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

class BrandController extends BaseController
{
    public function index()
    {
        $this->page();
    }

    public function store()
    {
        $result = $this->brands()->save($this->request()->post->all());

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page(['target' => 'new', 'message' => $result['error'], 'values' => $result['values'], 'translation_errors' => $result['translation_errors']]);

            return;
        }

        Flash::add('success', 'flash_brand_created');
        $this->redirect('/admin/brands');
    }

    public function update($id)
    {
        $brand = $this->findOrFail($id);
        $result = $this->brands()->save($this->request()->post->all(), $brand);

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page(['target' => (string) (int) $brand->id, 'message' => $result['error'], 'values' => $result['values'], 'translation_errors' => $result['translation_errors']]);

            return;
        }

        Flash::add('success', 'flash_brand_updated');
        $this->redirect('/admin/brands');
    }

    public function destroy($id)
    {
        $error = $this->brands()->delete($this->findOrFail($id));

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_brand_deleted');
        $this->redirect('/admin/brands');
    }

    /** @param array{target: string, message: string, values: array, translation_errors: array}|null $failure the form that failed (shown with its input) */
    private function page(?array $failure = null): void
    {
        $rows = $this->brands()->all();
        $translations = $this->make(TranslationForm::class);

        $this->view('admin/brands/index', [
            'user' => Auth::user(),
            'rows' => $rows,
            'translation_languages' => $translations->languages(),
            'translations' => $translations->storedMany(TranslationSchema::BRAND, array_map(static fn (array $row): int => (int) $row['brand']->id, $rows)),
            'failure' => $failure,
            'rules' => ['name_min' => BrandService::NAME_MIN, 'name_max' => BrandService::NAME_MAX],
        ]);
    }

    private function findOrFail(mixed $id): Brand
    {
        $id = (string) $id;
        $brand = ctype_digit($id) && strlen($id) <= 18 && (int) $id > 0 ? Brand::find((int) $id) : null;

        if ($brand === null) {
            $this->notFound();
        }

        return $brand;
    }

    private function brands(): BrandService
    {
        return $this->make(BrandService::class);
    }
}
