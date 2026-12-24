<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Admin\AdminMenu;
use App\Cart\CartStore;
use App\Compare\CompareStore;
use App\Modules\ModuleLoader;
use App\Services\BlockSettingsService;
use App\Services\ContentPageService;
use App\Services\CurrencyService;
use App\Support\CartSummary;
use App\Support\CurrencyContext;
use App\Support\LocalePolicy;
use App\Support\MeasureUnits;
use App\Support\StoreInfo;
use App\Themes\ThemeCatalog;
use App\Themes\ThemeRuntime;
use App\View\LazyList;
use App\Wishlist\WishlistStore;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\View\TwigEngine;
use Twig\Loader\FilesystemLoader;

/**
 * Prepares the templates of a request: the theme, the functions and the variables every page can use.
 * The variables are objects that read the database only when a template uses them, so a redirect or a JSON answer
 * costs no queries for the page header and footer.
 */
final class ViewBootstrap
{
    /** @return array<string, mixed>|null the theme an administrator is previewing */
    public static function apply(Application $app): ?array
    {
        $view = $app->make('view');
        $engine = $app->make(TwigEngine::class);
        $themePreview = ThemeRuntime::apply($view, $engine, $app->make(ThemeCatalog::class), (string) $app->getConfig('app.key'));
        $loader = $engine->getTwig()->getLoader();

        if ($loader instanceof FilesystemLoader) {
            ModuleLoader::applyViews($loader);
        }

        TemplateFunctions::register($app, $engine->getTwig());

        foreach (self::globals($app) as $name => $value) {
            $view->addGlobal($name, $value);
        }

        return $themePreview;
    }

    /** @return array<string, mixed> */
    private static function globals(Application $app): array
    {
        $adminArea = LocaleBootstrap::isAdminArea();

        return [
            'app' => $app,
            'admin_menu' => AdminMenu::items(),
            'current_uri' => (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            'translator' => $app->make('translator'),
            'locale' => $app->make('locale'),
            'auth' => $app->make('auth'),
            'csrf' => $app->make('csrf'),
            'admin' => $app->make('admin'),
            'flash' => $app->make('flash'),
            'i18n' => $app->make(LocalePolicy::class),
            'blocks' => $app->make(BlockSettingsService::class),
            'units' => $app->make(MeasureUnits::class),
            'store' => $app->make(StoreInfo::class),
            'store_notice' => null,
            // the published pages of the header and footer: only the storefront shows them
            'content_groups' => new LazyList(
                static fn (): array => $adminArea ? [] : $app->make(ContentPageService::class)->groups(true),
                'Published content could not be loaded'
            ),
            'currency' => new CurrencyContext($app->make(CurrencyService::class)),
            'compare' => $app->make(CompareStore::class),
            'wishlist' => $app->make(WishlistStore::class),
            'cart_summary' => new CartSummary($app->make(CartStore::class)),
        ];
    }
}
