<?php

use CoreCommerce\Core\RouteLoader;

RouteLoader::get('/', 'App\Controllers\HomeController@index');
RouteLoader::get('/products/{slug}', 'App\Controllers\ProductController@show');
RouteLoader::get('/products/{id}/reviews', 'App\Controllers\ProductReviewController@page');
RouteLoader::post('/products/{id}/reviews', 'App\Controllers\ProductReviewController@store');
RouteLoader::get('/wishlist', 'App\Controllers\WishlistController@index');
RouteLoader::post('/wishlist/add/{id}', 'App\Controllers\WishlistController@add');
RouteLoader::post('/wishlist/remove/{id}', 'App\Controllers\WishlistController@remove');
RouteLoader::get('/compare', 'App\Controllers\CompareController@index');
RouteLoader::post('/compare/add/{id}', 'App\Controllers\CompareController@add');
RouteLoader::post('/compare/remove/{id}', 'App\Controllers\CompareController@remove');
RouteLoader::post('/compare/clear', 'App\Controllers\CompareController@clear');
RouteLoader::get('/pages/{slug}', 'App\Controllers\ContentPageController@show');
RouteLoader::get('/plugin-assets/{slug}/{path*}', 'App\Controllers\PluginAssetController@serve');
RouteLoader::get('/search', 'App\Controllers\SearchController@index');
RouteLoader::get('/search/suggest', 'App\Controllers\SearchController@suggest');
RouteLoader::get('/opensearch.xml', 'App\Controllers\SearchController@opensearch');
RouteLoader::get('/categories', 'App\Controllers\CategoryController@index');
RouteLoader::get('/categories/{path*}', 'App\Controllers\CategoryController@show');
RouteLoader::post('/cart/add/{id}', 'App\Controllers\CartController@add');
RouteLoader::get('/manifest.webmanifest', 'App\Controllers\StoreController@manifest');
RouteLoader::get('/cart', 'App\Controllers\CartController@index');
RouteLoader::post('/cart/update/{id}', 'App\Controllers\CartController@update');
RouteLoader::post('/cart/remove/{id}', 'App\Controllers\CartController@remove');
RouteLoader::get('/checkout', 'App\Controllers\CheckoutController@index');
RouteLoader::post('/checkout', 'App\Controllers\CheckoutController@place');
RouteLoader::post('/checkout/summary', 'App\Controllers\CheckoutController@summary');
RouteLoader::get('/checkout/success', 'App\Controllers\CheckoutController@success');
RouteLoader::get('/checkout/pay', 'App\Controllers\PaymentController@start');
RouteLoader::post('/payment/pay/{id}', 'App\Controllers\PaymentController@pay');
RouteLoader::get('/payment/return/{token}', 'App\Controllers\PaymentController@returned');
RouteLoader::post('/payment/return/{token}', 'App\Controllers\PaymentController@returned');
RouteLoader::post('/payment/webhook/{gateway}', 'App\Controllers\PaymentController@webhook');
RouteLoader::post('/integrations/webhook/{channel}', 'App\Controllers\IntegrationWebhookController@receive');
RouteLoader::group(['middleware' => ['guest']], function () {
    RouteLoader::get('/login', 'App\Controllers\AuthController@showLogin');
    RouteLoader::post('/login', 'App\Controllers\AuthController@login');
    RouteLoader::get('/register', 'App\Controllers\AuthController@showRegister');
    RouteLoader::post('/register', 'App\Controllers\AuthController@register');
    RouteLoader::get('/auth/{provider}', 'App\Controllers\SocialAuthController@start');
    RouteLoader::get('/auth/{provider}/callback', 'App\Controllers\SocialAuthController@callback');
    RouteLoader::get('/forgot-password', 'App\Controllers\AuthController@showForgotPassword');
    RouteLoader::post('/forgot-password', 'App\Controllers\AuthController@sendResetLink');
    RouteLoader::get('/reset-password/{token}', 'App\Controllers\AuthController@showResetPassword');
    RouteLoader::post('/reset-password/{token}', 'App\Controllers\AuthController@resetPassword');
});
RouteLoader::post('/logout', 'App\Controllers\AuthController@logout');
RouteLoader::group(['middleware' => ['auth']], function () {
    RouteLoader::get('/profile', 'App\Controllers\ProfileController@index');
    RouteLoader::get('/profile/edit', 'App\Controllers\ProfileController@edit');
    RouteLoader::post('/profile/edit', 'App\Controllers\ProfileController@update');
    RouteLoader::post('/profile/password', 'App\Controllers\ProfileController@password');
    RouteLoader::get('/orders', 'App\Controllers\ProfileController@orders');
    RouteLoader::get('/orders/{id}', 'App\Controllers\ProfileController@order');
});
RouteLoader::group(['prefix' => '/admin', 'middleware' => ['admin']], function () {
    RouteLoader::post('/reviews/bulk', 'App\Admin\Controllers\ReviewsController@bulk');
    RouteLoader::get('/reviews', 'App\Admin\Controllers\ReviewsController@index');
    RouteLoader::post('/reviews/{id}/visibility', 'App\Admin\Controllers\ReviewsController@visibility');
    RouteLoader::post('/reviews/{id}/delete', 'App\Admin\Controllers\ReviewsController@destroy');
    RouteLoader::get('', 'App\Admin\Controllers\DashboardController@index');
    RouteLoader::post('/cache/clear', 'App\Admin\Controllers\DashboardController@clearCache');

    RouteLoader::get('/products', 'App\Admin\Controllers\ProductController@index');
    // CSV import: before "/products/{id}", which would read "import" as an id.
    RouteLoader::get('/products/export', 'App\Admin\Controllers\ProductImportController@export');
    RouteLoader::get('/products/import/template', 'App\Admin\Controllers\ProductImportController@template');
    RouteLoader::get('/products/import/state', 'App\Admin\Controllers\ProductImportController@state');
    RouteLoader::post('/products/import', 'App\Admin\Controllers\ProductImportController@upload');
    RouteLoader::post('/products/import/{id}/start', 'App\Admin\Controllers\ProductImportController@start');
    RouteLoader::post('/products/import/{id}/step', 'App\Admin\Controllers\ProductImportController@step');
    RouteLoader::post('/products/import/{id}/discard', 'App\Admin\Controllers\ProductImportController@discard');
    RouteLoader::get('/products/import/{id}/issues', 'App\Admin\Controllers\ProductImportController@issues');
    RouteLoader::get('/products/import/{id}/report', 'App\Admin\Controllers\ProductImportController@issuesDownload');
    RouteLoader::post('/price-bulk/preview', 'App\Admin\Controllers\PriceBulkController@preview');
    RouteLoader::post('/price-bulk/run', 'App\Admin\Controllers\PriceBulkController@run');
    RouteLoader::get('/price-bulk/status', 'App\Admin\Controllers\PriceBulkController@status');
    RouteLoader::get('/price-bulk/history', 'App\Admin\Controllers\PriceBulkController@history');
    RouteLoader::post('/price-bulk/rollback', 'App\Admin\Controllers\PriceBulkController@rollback');
    RouteLoader::get('/products/create', 'App\Admin\Controllers\ProductController@create');
    RouteLoader::post('/products', 'App\Admin\Controllers\ProductController@store');
    RouteLoader::get('/products/{id}/edit', 'App\Admin\Controllers\ProductController@edit');
    RouteLoader::post('/products/{id}', 'App\Admin\Controllers\ProductController@update');
    RouteLoader::post('/products/{id}/delete', 'App\Admin\Controllers\ProductController@destroy');

    RouteLoader::get('/brands', 'App\Admin\Controllers\BrandController@index');
    RouteLoader::post('/brands', 'App\Admin\Controllers\BrandController@store');
    RouteLoader::post('/brands/{id}', 'App\Admin\Controllers\BrandController@update');
    RouteLoader::post('/brands/{id}/delete', 'App\Admin\Controllers\BrandController@destroy');

    RouteLoader::get('/categories', 'App\Admin\Controllers\CategoryController@index');
    RouteLoader::get('/categories/create', 'App\Admin\Controllers\CategoryController@create');
    RouteLoader::post('/categories', 'App\Admin\Controllers\CategoryController@store');
    RouteLoader::get('/categories/{id}/edit', 'App\Admin\Controllers\CategoryController@edit');
    RouteLoader::post('/categories/{id}', 'App\Admin\Controllers\CategoryController@update');
    RouteLoader::post('/categories/{id}/delete', 'App\Admin\Controllers\CategoryController@destroy');

    // Attribute groups first: "/attributes/groups" must not be read as "/attributes/{id}".
    RouteLoader::get('/attributes/groups', 'App\Admin\Controllers\AttributeGroupController@index');
    RouteLoader::post('/attributes/groups', 'App\Admin\Controllers\AttributeGroupController@store');
    RouteLoader::post('/attributes/groups/{id}', 'App\Admin\Controllers\AttributeGroupController@update');
    RouteLoader::post('/attributes/groups/{id}/delete', 'App\Admin\Controllers\AttributeGroupController@destroy');


    RouteLoader::get('/users', 'App\Admin\Controllers\UsersController@index');
    RouteLoader::get('/users/{id}', 'App\Admin\Controllers\UsersController@show');
    RouteLoader::post('/users/{id}', 'App\Admin\Controllers\UsersController@update');
    RouteLoader::post('/users/{id}/status', 'App\Admin\Controllers\UsersController@status');
    RouteLoader::post('/users/{id}/delete', 'App\Admin\Controllers\UsersController@destroy');
    RouteLoader::post('/users/{id}/clear-log', 'App\Admin\Controllers\UsersController@clearLog');
    RouteLoader::post('/users/{id}/email', 'App\Admin\Controllers\UsersController@email');
    RouteLoader::get('/users/{id}/cart', 'App\Admin\Controllers\UsersController@cart');

    // Fixed paths first: "orders/new" and "orders/products" must not be read as "orders/{id}".
    RouteLoader::get('/orders', 'App\Admin\Controllers\OrdersController@index');
    RouteLoader::get('/orders/new', 'App\Admin\Controllers\OrdersController@create');
    RouteLoader::get('/orders/products', 'App\Admin\Controllers\OrdersController@products');
    RouteLoader::post('/orders/sync', 'App\Admin\Controllers\OrdersController@sync');
    RouteLoader::post('/orders', 'App\Admin\Controllers\OrdersController@store');
    RouteLoader::get('/orders/{id}', 'App\Admin\Controllers\OrdersController@show');
    RouteLoader::post('/orders/{id}', 'App\Admin\Controllers\OrdersController@update');
    RouteLoader::post('/orders/{id}/delete', 'App\Admin\Controllers\OrdersController@destroy');
    RouteLoader::post('/orders/{id}/payments/{payment}/refund', 'App\Admin\Controllers\OrdersController@refundPayment');
    RouteLoader::post('/orders/{id}/payments/mark', 'App\Admin\Controllers\OrdersController@markPaid');
    RouteLoader::post('/orders/{id}/payments/{payment}/unmark', 'App\Admin\Controllers\OrdersController@unmarkPaid');
    RouteLoader::post('/orders/{id}/shipments/{shipment}/retry', 'App\Admin\Controllers\OrdersController@retryShipment');
    RouteLoader::post('/orders/{id}/shipments/{shipment}/sync', 'App\Admin\Controllers\OrdersController@syncShipment');
    RouteLoader::get('/orders/{id}/shipments/{shipment}/label', 'App\Admin\Controllers\OrdersController@label');

    // Fixed paths first: "migrations/apply-all" must not be read as "migrations/{key}".
    RouteLoader::get('/migrations', 'App\Admin\Controllers\MigrationController@index');
    RouteLoader::post('/migrations/apply-all', 'App\Admin\Controllers\MigrationController@applyAll');
    RouteLoader::post('/migrations/mark-all', 'App\Admin\Controllers\MigrationController@markAll');
    RouteLoader::get('/migrations/{key}', 'App\Admin\Controllers\MigrationController@show');
    RouteLoader::post('/migrations/{key}/apply', 'App\Admin\Controllers\MigrationController@apply');
    RouteLoader::post('/migrations/{key}/mark', 'App\Admin\Controllers\MigrationController@mark');
    RouteLoader::post('/migrations/{key}/rollback', 'App\Admin\Controllers\MigrationController@rollback');

    RouteLoader::get('/stock', 'App\Admin\Controllers\StockController@index');
    RouteLoader::post('/stock/adjust', 'App\Admin\Controllers\StockController@adjust');
    RouteLoader::get('/stock/movements', 'App\Admin\Controllers\StockController@movements');
    RouteLoader::post('/stock/movements/retention', 'App\Admin\Controllers\StockController@saveRetention');
    RouteLoader::post('/stock/movements/prune', 'App\Admin\Controllers\StockController@prune');
    RouteLoader::post('/stock/transfer', 'App\Admin\Controllers\StockController@transfer');
    RouteLoader::get('/stock/locations', 'App\Admin\Controllers\StockLocationController@index');
    RouteLoader::post('/stock/locations', 'App\Admin\Controllers\StockLocationController@store');
    RouteLoader::post('/stock/locations/{id}', 'App\Admin\Controllers\StockLocationController@update');
    RouteLoader::post('/stock/locations/{id}/default', 'App\Admin\Controllers\StockLocationController@makeDefault');
    RouteLoader::post('/stock/locations/{id}/delete', 'App\Admin\Controllers\StockLocationController@destroy');

    RouteLoader::get('/settings', 'App\Admin\Controllers\SettingsController@index');
    RouteLoader::get('/settings/general', 'App\Admin\Controllers\SettingsController@general');
    RouteLoader::post('/settings/general', 'App\Admin\Controllers\SettingsController@saveGeneral');
    RouteLoader::post('/settings/general/localization', 'App\Admin\Controllers\SettingsController@saveLocalization');
    RouteLoader::post('/settings/general/localization/pack', 'App\Admin\Controllers\SettingsController@uploadLanguagePack');
    RouteLoader::post('/settings/general/localization/pack/{code}/delete', 'App\Admin\Controllers\SettingsController@deleteLanguagePack');
    RouteLoader::post('/settings/general/mail', 'App\Admin\Controllers\SettingsController@saveMail');
    RouteLoader::post('/settings/general/social', 'App\Admin\Controllers\SettingsController@saveSocial');
    RouteLoader::post('/settings/general/seo', 'App\Admin\Controllers\SettingsController@saveSeo');
    RouteLoader::post('/settings/general/contacts', 'App\Admin\Controllers\SettingsController@saveContacts');
    RouteLoader::post('/settings/general/currency', 'App\Admin\Controllers\SettingsController@switchCurrency');
    RouteLoader::post('/settings/general/currency/apply', 'App\Admin\Controllers\SettingsController@applyCurrency');
    RouteLoader::get('/settings/appearance', 'App\Admin\Controllers\AppearanceController@index');
    RouteLoader::post('/settings/appearance/home-top', 'App\Admin\Controllers\AppearanceController@saveHomeTop');
    RouteLoader::post('/settings/appearance/block', 'App\Admin\Controllers\AppearanceController@saveBlock');
    RouteLoader::get('/settings/appearance/banners/create', 'App\Admin\Controllers\HomeBannerController@create');
    RouteLoader::post('/settings/appearance/banners', 'App\Admin\Controllers\HomeBannerController@store');
    RouteLoader::post('/settings/appearance/banner-order', 'App\Admin\Controllers\HomeBannerController@order');
    RouteLoader::get('/settings/appearance/banners/{id}/edit', 'App\Admin\Controllers\HomeBannerController@edit');
    RouteLoader::post('/settings/appearance/banners/{id}/toggle', 'App\Admin\Controllers\HomeBannerController@toggle');
    RouteLoader::post('/settings/appearance/banners/{id}/delete', 'App\Admin\Controllers\HomeBannerController@destroy');
    RouteLoader::post('/settings/appearance/banners/{id}', 'App\Admin\Controllers\HomeBannerController@update');
    RouteLoader::get('/settings/appearance/lists/create', 'App\Admin\Controllers\ProductListController@create');
    RouteLoader::get('/settings/appearance/lists/search', 'App\Admin\Controllers\ProductListController@search');
    RouteLoader::post('/settings/appearance/lists', 'App\Admin\Controllers\ProductListController@store');
    RouteLoader::post('/settings/appearance/list-order', 'App\Admin\Controllers\ProductListController@order');
    RouteLoader::get('/settings/appearance/lists/{id}/edit', 'App\Admin\Controllers\ProductListController@edit');
    RouteLoader::post('/settings/appearance/lists/{id}/toggle', 'App\Admin\Controllers\ProductListController@toggle');
    RouteLoader::post('/settings/appearance/lists/{id}/delete', 'App\Admin\Controllers\ProductListController@destroy');
    RouteLoader::post('/settings/appearance/lists/{id}', 'App\Admin\Controllers\ProductListController@update');
    RouteLoader::get('/settings/integrations', 'App\Admin\Controllers\IntegrationsController@index');
    RouteLoader::get('/settings/updates', 'App\Admin\Controllers\UpdatesController@index');
    RouteLoader::post('/settings/updates/check', 'App\Admin\Controllers\UpdatesController@check');
    RouteLoader::post('/settings/updates/prepare', 'App\Admin\Controllers\UpdatesController@prepare');
    RouteLoader::post('/settings/updates/discard', 'App\Admin\Controllers\UpdatesController@discard');
    RouteLoader::post('/settings/updates/install', 'App\Admin\Controllers\UpdatesController@install');
    RouteLoader::post('/settings/updates/finish', 'App\Admin\Controllers\UpdatesController@finish');
    RouteLoader::post('/settings/updates/rollback', 'App\Admin\Controllers\UpdatesController@rollback');
    RouteLoader::get('/settings/media', 'App\Admin\Controllers\SettingsController@media');
    RouteLoader::post('/settings/media', 'App\Admin\Controllers\SettingsController@saveMedia');

    RouteLoader::get('/settings/delivery', 'App\Admin\Controllers\DeliveryController@index');
    RouteLoader::post('/settings/delivery', 'App\Admin\Controllers\DeliveryController@saveGeneral');
    RouteLoader::post('/settings/delivery/carriers/{code}', 'App\Admin\Controllers\DeliveryController@saveCarrier');
    // "methods/create" first: it must not be read as "methods/{id}".
    RouteLoader::get('/settings/delivery/methods/create', 'App\Admin\Controllers\DeliveryController@createMethod');
    RouteLoader::post('/settings/delivery/methods', 'App\Admin\Controllers\DeliveryController@storeMethod');
    RouteLoader::get('/settings/delivery/methods/{id}/edit', 'App\Admin\Controllers\DeliveryController@editMethod');
    RouteLoader::post('/settings/delivery/methods/{id}', 'App\Admin\Controllers\DeliveryController@updateMethod');
    RouteLoader::post('/settings/delivery/methods/{id}/delete', 'App\Admin\Controllers\DeliveryController@destroyMethod');

    RouteLoader::get('/settings/checkout', 'App\Admin\Controllers\CheckoutRulesController@index');
    RouteLoader::post('/settings/checkout/test', 'App\Admin\Controllers\CheckoutRulesController@test');
    RouteLoader::get('/settings/checkout/rules/create', 'App\Admin\Controllers\CheckoutRulesController@create');
    RouteLoader::post('/settings/checkout/rules', 'App\Admin\Controllers\CheckoutRulesController@store');
    RouteLoader::get('/settings/checkout/rules/{id}/edit', 'App\Admin\Controllers\CheckoutRulesController@edit');
    RouteLoader::post('/settings/checkout/rules/{id}', 'App\Admin\Controllers\CheckoutRulesController@update');
    RouteLoader::post('/settings/checkout/rules/{id}/delete', 'App\Admin\Controllers\CheckoutRulesController@destroy');
    RouteLoader::post('/settings/checkout/tax', 'App\Admin\Controllers\TaxController@saveSettings');
    RouteLoader::get('/settings/checkout/tax/classes/create', 'App\Admin\Controllers\TaxController@classCreate');
    RouteLoader::post('/settings/checkout/tax/classes', 'App\Admin\Controllers\TaxController@classStore');
    RouteLoader::get('/settings/checkout/tax/classes/{id}/edit', 'App\Admin\Controllers\TaxController@classEdit');
    RouteLoader::post('/settings/checkout/tax/classes/{id}', 'App\Admin\Controllers\TaxController@classUpdate');
    RouteLoader::post('/settings/checkout/tax/classes/{id}/delete', 'App\Admin\Controllers\TaxController@classDestroy');
    RouteLoader::get('/settings/checkout/tax/rates/create', 'App\Admin\Controllers\TaxController@rateCreate');
    RouteLoader::post('/settings/checkout/tax/rates', 'App\Admin\Controllers\TaxController@rateStore');
    RouteLoader::get('/settings/checkout/tax/rates/{id}/edit', 'App\Admin\Controllers\TaxController@rateEdit');
    RouteLoader::post('/settings/checkout/tax/rates/{id}', 'App\Admin\Controllers\TaxController@rateUpdate');
    RouteLoader::post('/settings/checkout/tax/rates/{id}/delete', 'App\Admin\Controllers\TaxController@rateDestroy');

    RouteLoader::get('/settings/payment', 'App\Admin\Controllers\PaymentController@index');
    RouteLoader::post('/settings/payment/gateways/{code}', 'App\Admin\Controllers\PaymentController@saveGateway');
    // "methods/create" first: it must not be read as "methods/{id}".
    RouteLoader::get('/settings/payment/methods/create', 'App\Admin\Controllers\PaymentController@create');
    RouteLoader::post('/settings/payment/methods', 'App\Admin\Controllers\PaymentController@store');
    RouteLoader::get('/settings/payment/methods/{id}/edit', 'App\Admin\Controllers\PaymentController@edit');
    RouteLoader::post('/settings/payment/methods/{id}', 'App\Admin\Controllers\PaymentController@update');
    RouteLoader::post('/settings/payment/methods/{id}/delete', 'App\Admin\Controllers\PaymentController@destroy');

    RouteLoader::get('/analytics', 'App\Admin\Controllers\AnalyticsController@index');
    RouteLoader::get('/analytics/export/{section}', 'App\Admin\Controllers\AnalyticsController@export');

    RouteLoader::get('/profit', 'App\Admin\Controllers\ProfitController@index');
    RouteLoader::get('/profit/export/{section}', 'App\Admin\Controllers\ProfitController@export');
    RouteLoader::post('/profit/rate', 'App\Admin\Controllers\ProfitController@rate');
    RouteLoader::get('/profit/expenses', 'App\Admin\Controllers\ExpensesController@index');
    RouteLoader::post('/profit/expenses', 'App\Admin\Controllers\ExpensesController@store');
    RouteLoader::post('/profit/expenses/{id}/delete', 'App\Admin\Controllers\ExpensesController@destroy');

    RouteLoader::get('/system', 'App\Admin\Controllers\SystemController@index');
    RouteLoader::get('/system/logs', 'App\Admin\Controllers\SystemMonitorController@logs');
    RouteLoader::get('/system/login-monitor', 'App\Admin\Controllers\SystemMonitorController@loginMonitor');
    RouteLoader::post('/system/actions/cache', 'App\Admin\Controllers\MaintenanceController@cache');
    RouteLoader::post('/system/actions/logs', 'App\Admin\Controllers\MaintenanceController@logs');
    RouteLoader::post('/system/actions/carts', 'App\Admin\Controllers\MaintenanceController@carts');
    RouteLoader::post('/system/actions/backup', 'App\Admin\Controllers\MaintenanceController@backup');
    RouteLoader::get('/system/backup/download', 'App\Admin\Controllers\MaintenanceController@download');
    RouteLoader::post('/system/actions/optimize', 'App\Admin\Controllers\MaintenanceController@optimize');
    RouteLoader::post('/system/optimize/plan', 'App\Admin\Controllers\MaintenanceController@optimizePlan');
    RouteLoader::post('/system/optimize/step', 'App\Admin\Controllers\MaintenanceController@optimizeStep');
    RouteLoader::post('/system/optimize/finish', 'App\Admin\Controllers\MaintenanceController@optimizeFinish');
    RouteLoader::post('/system/currencies', 'App\Admin\Controllers\SystemController@createCurrency');
    RouteLoader::post('/system/currencies/{code}', 'App\Admin\Controllers\SystemController@updateCurrency');
    RouteLoader::post('/system/currencies/{code}/delete', 'App\Admin\Controllers\SystemController@deleteCurrency');
    RouteLoader::post('/system/mail-test', 'App\Admin\Controllers\SystemController@testMail');
    RouteLoader::post('/system/sitemap/generate', 'App\Admin\Controllers\SystemController@generateSitemap');
    RouteLoader::post('/system/sitemap/check', 'App\Admin\Controllers\SystemController@checkSitemap');
    RouteLoader::post('/system/status', 'App\Admin\Controllers\SystemController@saveStatus');
    RouteLoader::post('/system/security', 'App\Admin\Controllers\SystemController@saveSecurity');
    RouteLoader::post('/system/cron', 'App\Admin\Controllers\SystemController@createCron');
    RouteLoader::get('/system/cron/{code}/runs', 'App\Admin\Controllers\SystemController@cronRuns');
    RouteLoader::post('/system/cron/{code}/delete', 'App\Admin\Controllers\SystemController@deleteCron');
    RouteLoader::post('/system/cron/{code}/toggle', 'App\Admin\Controllers\SystemController@toggleCron');
    RouteLoader::post('/system/cron/{code}/run', 'App\Admin\Controllers\SystemController@runCron');
    RouteLoader::post('/system/cron/{code}', 'App\Admin\Controllers\SystemController@updateCron');
    RouteLoader::get('/plugins', 'App\Admin\Controllers\PluginController@index');
    RouteLoader::post('/plugins/upload', 'App\Admin\Controllers\PluginController@upload');
    RouteLoader::post('/plugins/{slug}/enable', 'App\Admin\Controllers\PluginController@enable');
    RouteLoader::post('/plugins/{slug}/disable', 'App\Admin\Controllers\PluginController@disable');
    RouteLoader::post('/plugins/{slug}/delete', 'App\Admin\Controllers\PluginController@destroy');
    RouteLoader::post('/plugins/{slug}/license', 'App\Admin\Controllers\PluginController@license');

    RouteLoader::get('/themes', 'App\Admin\Controllers\ThemeController@index');
    RouteLoader::post('/themes/upload', 'App\Admin\Controllers\ThemeController@upload');
    RouteLoader::post('/themes/{slug}/activate', 'App\Admin\Controllers\ThemeController@activate');
    RouteLoader::post('/themes/{slug}/preview', 'App\Admin\Controllers\ThemeController@preview');
    RouteLoader::get('/themes/{slug}/edit', 'App\Admin\Controllers\ThemeController@edit');
    RouteLoader::post('/themes/{slug}/details', 'App\Admin\Controllers\ThemeController@update');
    RouteLoader::post('/themes/{slug}/settings', 'App\Admin\Controllers\ThemeController@saveSettings');
    RouteLoader::post('/themes/{slug}/delete', 'App\Admin\Controllers\ThemeController@destroy');

    RouteLoader::get('/content', 'App\Admin\Controllers\ContentController@index');
    RouteLoader::get('/content/create', 'App\Admin\Controllers\ContentController@create');
    RouteLoader::post('/content', 'App\Admin\Controllers\ContentController@store');
    RouteLoader::post('/content/upload-image', 'App\Admin\Controllers\ContentController@uploadImage');
    RouteLoader::post('/content/groups/rename', 'App\Admin\Controllers\ContentController@renameGroup');
    RouteLoader::get('/content/{id}/edit', 'App\Admin\Controllers\ContentController@edit');
    RouteLoader::post('/content/{id}', 'App\Admin\Controllers\ContentController@update');
    RouteLoader::post('/content/{id}/delete', 'App\Admin\Controllers\ContentController@destroy');

    RouteLoader::get('/attributes', 'App\Admin\Controllers\AttributeController@index');
    RouteLoader::get('/attributes/create', 'App\Admin\Controllers\AttributeController@create');
    RouteLoader::post('/attributes', 'App\Admin\Controllers\AttributeController@store');
    RouteLoader::get('/attributes/{id}/edit', 'App\Admin\Controllers\AttributeController@edit');
    RouteLoader::post('/attributes/{id}', 'App\Admin\Controllers\AttributeController@update');
    RouteLoader::post('/attributes/{id}/delete', 'App\Admin\Controllers\AttributeController@destroy');
});
RouteLoader::post('/theme/preview/exit', 'App\Admin\Controllers\ThemeController@stopPreview', ['admin']);
RouteLoader::get('/locale/{locale}', 'App\Controllers\LocaleController@switch');
RouteLoader::get('/geo/regions/{country}', 'App\Controllers\GeoController@regions');
RouteLoader::get('/geo/phone/{country}', 'App\Controllers\GeoController@phone');
RouteLoader::get('/delivery/directory', 'App\Controllers\DeliveryDirectoryController@search');
