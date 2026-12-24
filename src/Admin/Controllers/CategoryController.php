<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Models\Category;
use App\Services\CategoryService;
use App\Services\ImageUploader;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

class CategoryController extends BaseController
{
    public function index()
    {
        $this->view('admin/categories/index', [
            'user' => Auth::user(),
            'rows' => $this->categories()->tree(),
        ]);
    }

    public function create()
    {
        $this->form(null, $this->emptyValues());
    }

    public function store()
    {
        $result = $this->categories()->save($this->request()->post->all(), $this->request()->files->get('image'), null, $this->request()->files->get('carousel_icon'));

        if ($result['category'] === null) {
            http_response_code(422);
            $values = $result['values'];
            $values['image'] = null;
            $values['carousel_icon'] = null;
            $this->form(null, $values, $result['errors']);

            return;
        }

        Flash::add('success', 'flash_category_created');
        $this->redirect('/admin/categories');
    }

    public function edit($id)
    {
        $category = $this->findOrFail($id);

        $this->form($category, $this->valuesOf($category));
    }

    public function update($id)
    {
        $category = $this->findOrFail($id);
        $result = $this->categories()->save($this->request()->post->all(), $this->request()->files->get('image'), $category, $this->request()->files->get('carousel_icon'));

        if ($result['category'] === null) {
            http_response_code(422);
            // The stored image is still the current one: it is not part of the submitted values.
            $values = $result['values'];
            $values['image'] = $category->image;
            $values['carousel_icon'] = $category->carousel_icon;
            $this->form($category, $values, $result['errors']);

            return;
        }

        Flash::add('success', 'flash_category_updated');
        $this->redirect('/admin/categories');
    }

    public function destroy($id)
    {
        $category = $this->findOrFail($id);
        $error = $this->categories()->delete($category);

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_category_deleted');
        $this->redirect('/admin/categories');
    }

    private function form(?Category $category, array $values, array $errors = []): void
    {
        $this->view('admin/categories/form', [
            'user' => Auth::user(),
            'category' => $category,
            'values' => $values,
            'errors' => $errors,
            'translation_languages' => $this->make(TranslationForm::class)->languages(),
            'parent_options' => $this->parentOptions($category !== null ? (int) $category->id : null),
            'rules' => [
                'name_min' => CategoryService::NAME_MIN,
                'name_max' => CategoryService::NAME_MAX,
                'slug_max' => CategoryService::SLUG_MAX,
                'description_max' => CategoryService::DESCRIPTION_MAX,
                'meta_title_max' => CategoryService::META_TITLE_MAX,
                'meta_description_max' => CategoryService::META_DESCRIPTION_MAX,
                'image_max_bytes' => ImageUploader::MAX_BYTES,
                'image_max_mb' => ImageUploader::MAX_BYTES / 1048576,
                'popularity_max' => CategoryService::POPULARITY_MAX,
            ],
        ]);
    }

    /**
     * Options of the "parent category" select: "no parent" first, then the tree with indentation.
     *
     * @return array<int, array{value: int|string, label: string}>
     */
    private function parentOptions(?int $excludeId): array
    {
        $options = [['value' => '', 'label' => $this->make('translator')->trans('category_no_parent')]];

        foreach ($this->categories()->parentOptions($excludeId) as $option) {
            $options[] = [
                'value' => $option['id'],
                'label' => str_repeat('— ', $option['depth']) . $option['name'],
            ];
        }

        return $options;
    }

    private function emptyValues(): array
    {
        return [
            'name' => '', 'slug' => '', 'parent_id' => null, 'parent_raw' => '', 'description' => null,
            'meta_title' => null, 'meta_description' => null, 'image' => null,
            'carousel_icon' => null, 'show_in_carousel' => false, 'carousel_popularity' => 0, 'popularity_raw' => '',
            'translations' => [],
        ];
    }

    private function valuesOf(Category $category): array
    {
        return [
            'name' => (string) $category->name,
            'slug' => (string) $category->slug,
            'parent_id' => $category->parent_id !== null ? (int) $category->parent_id : null,
            'parent_raw' => (string) $category->parent_id,
            'description' => $category->description,
            'meta_title' => $category->meta_title,
            'meta_description' => $category->meta_description,
            'image' => $category->image,
            'carousel_icon' => $category->carousel_icon,
            'show_in_carousel' => (int) $category->show_in_carousel === 1,
            'carousel_popularity' => (int) $category->carousel_popularity,
            'popularity_raw' => (string) (int) $category->carousel_popularity,
            'translations' => $this->make(TranslationForm::class)->stored(TranslationSchema::CATEGORY, (int) $category->id),
        ];
    }

    private function findOrFail(mixed $id): Category
    {
        $id = (string) $id;
        $category = ctype_digit($id) && strlen($id) <= 18 && (int) $id > 0 ? Category::find((int) $id) : null;

        if ($category === null) {
            $this->notFound();
        }

        return $category;
    }

    private function categories(): CategoryService
    {
        return $this->make(CategoryService::class);
    }
}
