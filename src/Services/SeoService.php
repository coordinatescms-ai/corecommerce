<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Seo\SeoTemplate;
use App\Support\CurrencyContext;
use App\Support\StoreInfo;
use App\Translation\CatalogTranslator;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\I18n\Translator;

/**
 * Title and meta description of storefront pages.
 *
 * Priority: the Meta Title / Meta Description entered for the page itself (used exactly as entered),
 * then the SEO template of this kind of page from Settings → General, then the built-in default template.
 */
class SeoService
{
    public const DESCRIPTION_EXCERPT = 160;
    public const DESCRIPTION_MAX = 320;

    public function __construct(
        private SeoSettingsService $templates,
        private StoreInfo $store,
        private CurrencyContext $currency,
        private Translator $translator,
        private CatalogTranslator $catalog
    ) {
    }

    /** @return array{title: string, description: string} */
    public function forHome(): array
    {
        return $this->build('home', []);
    }

    /** @return array{title: string, description: string} */
    public function forCategories(): array
    {
        return $this->build('categories', ['section' => $this->translator->trans('categories')]);
    }

    /**
     * @param int $page page number of the paginated product list; {page} is empty on the first page
     * @return array{title: string, description: string}
     */
    public function forCategory(Category $category, int $page = 1): array
    {
        $parent = $category->parent_id ? $this->catalog->model(TranslationSchema::CATEGORY, Category::find((int) $category->parent_id)) : null;

        return $this->build('category', [
            'name' => (string) $category->name,
            'category' => (string) $category->name,
            'parent' => $parent ? (string) $parent->name : '',
            'slug' => (string) $category->slug,
            'description' => $this->excerpt((string) $category->description),
            'page' => $page > 1 ? $this->translator->trans('seo_page_number', ['page' => $page]) : '',
        ], (string) $category->meta_title, (string) $category->meta_description);
    }

    /** @return array{title: string, description: string} */
    public function forProduct(Product $product): array
    {
        $category = $product->category_id ? $this->catalog->model(TranslationSchema::CATEGORY, Category::find((int) $product->category_id)) : null;
        $brand = $product->brand_id ? $this->catalog->model(TranslationSchema::BRAND, Brand::find((int) $product->brand_id)) : null;

        return $this->build('product', [
            'name' => (string) $product->name,
            'price' => $product->price !== null ? $this->currency->format($product->price) : '',
            'category' => $category ? (string) $category->name : '',
            'brand' => $brand ? (string) $brand->name : '',
            'slug' => (string) $product->slug,
            'description' => $this->excerpt((string) $product->description),
        ], (string) $product->meta_title, (string) $product->meta_description);
    }

    /** Pages of the future "Content" section (articles, information pages). */
    public function forContent(string $name, string $slug, string $description = '', string $metaTitle = '', string $metaDescription = ''): array
    {
        return $this->build('content', ['name' => $name, 'slug' => $slug, 'description' => $this->excerpt($description)], $metaTitle, $metaDescription);
    }

    /**
     * @param array<string,string> $values masks of the page
     * @return array{title: string, description: string}
     */
    private function build(string $page, array $values, string $manualTitle = '', string $manualDescription = ''): array
    {
        $values += ['shop_name' => $this->store->getName(), 'slogan' => (string) $this->store->getSlogan()];
        $title = SeoTemplate::plain($manualTitle);
        $description = SeoTemplate::plain($manualDescription);

        if ($title === '') {
            $title = SeoTemplate::render($this->templates->template($page, 'title', (string) $this->translator->getLocale()), $values);
        }

        if ($description === '') {
            $description = SeoTemplate::render($this->templates->template($page, 'description', (string) $this->translator->getLocale()), $values);
        }

        return [
            'title' => $title !== '' ? $title : $this->store->getName(),
            'description' => $this->shorten($description, self::DESCRIPTION_MAX),
        ];
    }

    private function excerpt(string $text): string
    {
        return $this->shorten(SeoTemplate::plain($text), self::DESCRIPTION_EXCERPT);
    }

    private function shorten(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }
}
