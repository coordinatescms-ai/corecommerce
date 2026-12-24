<?php

declare(strict_types=1);

namespace App\Controllers;

use CoreCommerce\Controllers\BaseController;
use App\Models\Product;
use App\Services\CategoryCatalog;
use App\Services\SeoService;
use App\Services\StorefrontProductService;
use App\Services\ProductReviewService;
use App\Translation\CatalogTranslator;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Security\Auth;

class ProductController extends BaseController
{
    public function show($slug)
    {
        $slug = (string) $slug;
        $product = $slug !== '' ? Product::where('slug', '=', $slug)->first() : null;

        if (!$product) {
            $this->notFound();
        }

        if ($product->slug !== $slug) {
            $this->redirect('/products/' . rawurlencode($product->slug), 301);
        }

        // the texts of the page in the language of the visitor (the model is only shown, never saved)
        $this->make(CatalogTranslator::class)->model(TranslationSchema::PRODUCT, $product);
        $catalog = $this->make(CategoryCatalog::class);
        $category = $product->category_id ? $catalog->find((int) $product->category_id) : null;
        $similarProducts = $category
            ? Product::where('category_id', '=', (int) $category->id)
                ->where('id', '!=', (int) $product->id)
                ->where('stock', '>', 0)
                ->orderBy('id', 'desc')
                ->limit(6)
                ->get()
            : [];

        $this->view('product', [
            'product' => $product,
            'description_html' => \App\Services\ProductDescription::toHtml($product->description),
            'category' => $category,
            'category_url' => $category ? $catalog->url($category) : null,
            'breadcrumbs' => $category ? $catalog->ancestors($category) : [],
            'sidebar' => $catalog->sidebar($category),
            'page' => $this->make(StorefrontProductService::class)->page($product),
            'similar_products' => $this->make(StorefrontProductService::class)->cards($similarProducts),
            'seo' => $this->make(SeoService::class)->forProduct($product),
            'canonical' => '/products/' . rawurlencode((string) $product->slug),
            'reviews' => $this->make(ProductReviewService::class)->page((int) $product->id),
            'review_summary' => $this->make(ProductReviewService::class)->summary((int) $product->id),
            'current_user' => Auth::user(),
        ]);
    }
}
