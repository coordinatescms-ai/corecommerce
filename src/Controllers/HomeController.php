<?php

namespace App\Controllers;

use CoreCommerce\Controllers\BaseController;
use App\Services\BestsellerService;
use App\Services\CategoryCarouselService;
use App\Services\HomeBannerService;
use App\Services\HomeTopSettingsService;
use App\Services\PopularCategoryService;
use App\Services\ProductListService;
use App\Services\PromoProductService;
use App\Services\SeoService;
use App\Services\StorefrontProductService;

class HomeController extends BaseController
{
    public function index()
    {
        $promo = $this->make(PromoProductService::class);
        // "Featured products": flagged "Recommended" first, then the newest in stock, up to 12
        $products = $promo->featured();
        $cards = $this->make(StorefrontProductService::class);
        // flagged "Hit" products first, then the automatic best sellers
        $bestsellers = $promo->hits($this->make(BestsellerService::class)->products());
        $locale = (string) $this->make('translator')->getLocale();
        $lists = [];

        foreach ($this->make(ProductListService::class)->active($locale) as $list) {
            $lists[] = ['title' => $list['title'], 'cards' => $cards->cards($list['products'])];
        }

        $this->view('home', [
            'canonical' => '/',
            'seo' => $this->make(SeoService::class)->forHome(),
            'category_carousel' => $this->make(CategoryCarouselService::class)->cards(),
            'home_banners' => $this->make(HomeBannerService::class)->active($this->make('translator')->getLocale()),
            'home_top' => $this->make(HomeTopSettingsService::class)->forLocale($this->make('translator')->getLocale(), $this->make('translator')),
            'popular_categories' => $this->make(PopularCategoryService::class)->cards(),
            'products' => $products,
            'product_cards' => $this->make(StorefrontProductService::class)->cards($products),
            'promo_cards' => [
                'sale' => $cards->cards($promo->products('sale')),
                'new' => $cards->cards($promo->products('new')),
            ],
            'product_lists' => $lists,
            'bestseller_cards' => $this->make(StorefrontProductService::class)->cards($bestsellers),
        ]);
    }
}
