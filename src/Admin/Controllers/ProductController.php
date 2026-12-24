<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Models\Product;
use App\Services\BrandService;
use App\Services\CategoryService;
use App\Services\ProductAttributeService;
use App\Services\ProductImageProcessor;
use App\Services\ProductOptionService;
use App\Services\ProductImageService;
use App\Services\ProductService;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

class ProductController extends BaseController
{
    public function index()
    {
        $search = mb_substr(trim($this->request()->query->string('q')), 0, 100);
        $page = $this->request()->query->digits('page');

        // the page size is remembered for the signed-in person, the category filter lives in the address
        $perPage = (int) $this->request()->query->digits('per_page');

        if (in_array($perPage, ProductService::PER_PAGE_CHOICES, true)) {
            $_SESSION['admin_products_per_page'] = $perPage;
        }

        $perPage = (int) ($_SESSION['admin_products_per_page'] ?? ProductService::PER_PAGE);
        $category = $this->request()->query->string('category');
        $categoryIds = null;

        if ($category === 'none') {
            $categoryIds = [];
        } elseif (ctype_digit($category) && (int) $category > 0) {
            $categoryIds = array_keys($this->make(CategoryService::class)->descendantIds((int) $category));
        } else {
            $category = '';
        }

        $list = $this->products()->list($search, (int) $page, $perPage, $categoryIds);
        $thumbs = [];

        foreach ($this->images()->mainImages(array_map(fn ($row) => (int) $row['id'], $list['rows'])) as $productId => $name) {
            $thumbs[$productId] = ProductImageProcessor::url($name, 'thumb');
        }

        $this->view('admin/products/index', [
            'user' => Auth::user(),
            'rows' => $list['rows'],
            'thumbs' => $thumbs,
            'total' => $list['total'],
            'page' => $list['page'],
            'pages' => $list['pages'],
            'search' => $search,
            'category' => $category,
            'per_page' => $list['per_page'],
            'per_page_choices' => ProductService::PER_PAGE_CHOICES,
            'bulk_categories' => $this->make(CategoryService::class)->parentOptions(),
            'bulk_brands' => $this->brands()->options(),
        ]);
    }

    public function create()
    {
        $this->form(null, $this->products()->emptyValues(), [], ['active' => [], 'values' => []], ['state' => [], 'rows' => [], 'row_errors' => []]);
    }

    public function store()
    {
        $result = $this->products()->save($this->request()->post->all());

        if ($result['product'] === null) {
            http_response_code(422);
            $this->form(null, $result['values'], $result['errors'], $result['attributes'], $result['options'], $this->hasNewPhotos());

            return;
        }

        $problems = $this->applyPhotos($result['product']);

        Flash::add('success', 'flash_product_created');
        $this->flashPhotoProblems($problems);
        $this->redirect($problems === [] ? '/admin/products' : '/admin/products/' . (int) $result['product']->id . '/edit');
    }

    public function edit($id)
    {
        $product = $this->findOrFail($id);
        $definitions = $this->attributeService()->definitions();
        $stored = $this->attributeService()->valuesOf((int) $product->id, $definitions);

        $values = $this->products()->valuesOf($product);
        $values['translations'] = $this->make(TranslationForm::class)->stored(TranslationSchema::PRODUCT, (int) $product->id);

        $this->form($product, $values, [], ['active' => array_fill_keys(array_keys($stored), true), 'values' => $stored], $this->products()->optionsOf($product));
    }

    public function update($id)
    {
        $product = $this->findOrFail($id);
        $result = $this->products()->save($this->request()->post->all(), $product);

        if ($result['product'] === null) {
            http_response_code(422);
            $this->form($product, $result['values'], $result['errors'], $result['attributes'], $result['options'], $this->hasNewPhotos());

            return;
        }

        $problems = $this->applyPhotos($result['product']);

        Flash::add('success', 'flash_product_updated');
        $this->flashPhotoProblems($problems);
        $this->redirect($problems === [] ? '/admin/products' : '/admin/products/' . (int) $product->id . '/edit');
    }

    public function destroy($id)
    {
        $error = $this->products()->delete($this->findOrFail($id), $this->images());

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_product_deleted');
        $this->redirect('/admin/products');
    }

    /**
     * Photos of the form: delete the marked ones, add the new ones (in the order they were picked), set the main one.
     *
     * @return string[] translation keys of the problems (distinct)
     */
    private function applyPhotos(Product $product): array
    {
        $productId = (int) $product->id;
        $images = $this->images();
        $problems = [];

        $delete = $this->request()->post->array('delete_images');

        foreach ($delete as $imageId) {
            if (is_string($imageId) && ctype_digit($imageId) && strlen($imageId) <= 18) {
                $images->delete($productId, (int) $imageId);
            }
        }

        $files = ProductImageService::normalizeFiles($this->request()->files->get('images'));
        $added = ['ids' => []];

        if ($files !== []) {
            $added = $images->add($productId, $files);

            foreach ($added['errors'] as $error) {
                $problems[$error['error']] = $error['error'];
            }
        }

        // "e:<id>" = an existing photo, "n:<position>" = the n-th picked file.
        $main = $this->request()->post->string('main_image');

        if (preg_match('/^([en]):(\d{1,18})$/', $main, $m)) {
            $imageId = $m[1] === 'e' ? (int) $m[2] : ($added['ids'][(int) $m[2]] ?? 0);

            if ($imageId > 0) {
                $images->setMain($productId, $imageId);
            }
        }

        return array_values($problems);
    }

    /** @param string[] $problems */
    private function flashPhotoProblems(array $problems): void
    {
        foreach ($problems as $key) {
            Flash::add('error', $key);
        }
    }

    private function hasNewPhotos(): bool
    {
        return ProductImageService::normalizeFiles($this->request()->files->get('images')) !== [];
    }

    /**
     * @param array<string,string> $errors
     * @param array{active: array<int,true>, values: array<int,mixed>} $attributes
     * @param array{state: array<int,mixed>, rows: array<string,mixed>, row_errors: array<string,array<string,string>>} $options
     */
    private function form(?Product $product, array $values, array $errors, array $attributes, array $options, bool $photosLost = false): void
    {
        $definitions = $this->attributeService()->definitions();
        $photos = [];

        if ($product !== null) {
            foreach ($this->images()->list((int) $product->id) as $image) {
                $photos[] = [
                    'id' => (int) $image->id,
                    'url' => ProductImageProcessor::url((string) $image->filename, 'thumb'),
                    'main' => (int) $image->is_main === 1,
                ];
            }
        }

        $translator = $this->make('translator');
        $variantErrors = [];

        foreach ($options['row_errors'] as $key => $fields) {
            foreach ($fields as $field => $translationKey) {
                $variantErrors[(string) $key][$field] = $translator->trans($translationKey, ['max' => ProductService::SKU_MAX]);
            }
        }

        $categoryMap = $this->attributeService()->categoryMap();
        $categoryId = $values['category_id'] !== '' && ctype_digit((string) $values['category_id']) ? (int) $values['category_id'] : 0;

        // A new product / a product without values shows the attributes of its category (empty) right away.
        if ($errors === [] || $product === null) {
            foreach ($categoryMap[$categoryId] ?? [] as $attributeId) {
                $attributes['active'][$attributeId] = true;
            }
        }

        $this->view('admin/products/form', [
            'user' => Auth::user(),
            'product' => $product,
            'values' => $values,
            'errors' => $errors,
            'photos' => $photos,
            'photos_lost' => $photosLost,
            'translation_languages' => $this->make(TranslationForm::class)->languages(),
            'brand_options' => $this->brandOptions(),
            'origin_options' => $this->originOptions(),
            'tax_class_options' => $this->make(\App\Services\TaxClassService::class)->options($this->make('translator')->trans('tax_class_product_default')),
            'category_options' => $this->categoryOptions(),
            'definitions' => array_values($definitions),
            'attr_active' => $attributes['active'],
            'attr_values' => $attributes['values'],
            'category_map' => $categoryMap,
            'option_definitions' => array_values(array_filter($definitions, fn (array $d) => in_array($d['type'], ['select', 'multiselect'], true))),
            'option_state' => $options['state'],
            'variant_rows' => $options['rows'],
            'variant_errors' => $variantErrors,
            'variants_max' => ProductOptionService::MAX_COMBINATIONS,
            'rules' => [
                'name_min' => ProductService::NAME_MIN,
                'name_max' => ProductService::NAME_MAX,
                'slug_max' => ProductService::SLUG_MAX,
                'description_max' => ProductService::DESCRIPTION_MAX,
                'meta_title_max' => ProductService::META_TITLE_MAX,
                'meta_description_max' => ProductService::META_DESCRIPTION_MAX,
                'sku_max' => ProductService::SKU_MAX,
                'photos_max' => ProductImageService::MAX_PER_PRODUCT,
                'photo_max_bytes' => ProductImageProcessor::MAX_BYTES,
                'photo_max_mb' => ProductImageProcessor::MAX_BYTES / 1048576,
            ],
        ]);
    }

    /** @return array<int, array{value: int|string, label: string}> */
    private function brandOptions(): array
    {
        $options = [['value' => '', 'label' => $this->make('translator')->trans('product_brand_choose')]];

        foreach ($this->brands()->options() as $option) {
            $options[] = $option;
        }

        return $options;
    }

    /** @return array<int, array{value: string, label: string}> countries for the "country of origin" select, sorted by name in the page language */
    private function originOptions(): array
    {
        $translator = $this->make('translator');
        $locale = (string) $translator->getLocale();
        $list = [];

        foreach (\App\Delivery\IsoCountries::CODES as $code) {
            $list[] = ['value' => $code, 'label' => \App\Support\CountryNames::name($code, $locale)];
        }

        usort($list, fn (array $a, array $b): int => strcoll($a['label'], $b['label']));

        return array_merge([['value' => '', 'label' => $translator->trans('product_origin_choose')]], $list);
    }

    /** @return array<int, array{value: int|string, label: string}> */
    private function categoryOptions(): array
    {
        $options = [['value' => '', 'label' => $this->make('translator')->trans('product_no_category')]];

        foreach ($this->make(CategoryService::class)->parentOptions(null) as $option) {
            $options[] = ['value' => $option['id'], 'label' => str_repeat('— ', $option['depth']) . $option['name']];
        }

        return $options;
    }

    private function findOrFail(mixed $id): Product
    {
        $id = (string) $id;
        $product = ctype_digit($id) && strlen($id) <= 18 && (int) $id > 0 ? Product::find((int) $id) : null;

        if ($product === null) {
            $this->notFound();
        }

        return $product;
    }

    private function products(): ProductService
    {
        return $this->make(ProductService::class);
    }

    private function brands(): BrandService
    {
        return $this->make(BrandService::class);
    }

    private function attributeService(): ProductAttributeService
    {
        return $this->make(ProductAttributeService::class);
    }

    private function images(): ProductImageService
    {
        return $this->make(ProductImageService::class);
    }
}
