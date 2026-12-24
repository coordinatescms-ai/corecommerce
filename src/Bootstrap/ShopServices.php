<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Cart\CartLineFactory;
use App\Cart\CartRepository;
use App\Cart\CartStore;
use App\Compare\CompareStore;
use App\Cron\CronServiceProvider;
use App\Delivery\DeliveryServiceProvider;
use App\Integration\IntegrationServiceProvider;
use App\Inventory\InventoryInterface;
use App\Mail\MailServiceProvider;
use App\Modules\ModuleLoader;
use App\Payment\PaymentServiceProvider;
use App\Search\SearchServiceProvider;
use App\Security\CspPolicy;
use App\Services\CartPriceService;
use App\Services\CheckoutRuleService;
use App\Services\ContactsSettingsService;
use App\Services\CurrencyService;
use App\Services\CurrencySwitchService;
use App\Services\DeliveryMethodService;
use App\Services\ExchangeRateClient;
use App\Services\GeneralSettingsService;
use App\Services\ImageUploader;
use App\Services\LocalizationSettingsService;
use App\Services\MediaSettingsService;
use App\Services\PaymentMethodService;
use App\Services\ProductImageProcessor;
use App\Services\SettingsService;
use App\Services\TaxClassService;
use App\Services\TaxRateService;
use App\Services\TaxSettingsService;
use App\Social\CurlHttpClient;
use App\Social\HttpClient;
use App\Support\CdnCountry;
use App\Support\LocalePolicy;
use App\Support\MeasureUnits;
use App\Support\StoreInfo;
use App\Tax\ManualTaxProvider;
use App\Tax\TaxProviderRegistry;
use App\Themes\ThemeCatalog;
use App\Themes\ThemeInstaller;
use App\Translation\TranslationServiceProvider;
use App\Wishlist\WishlistRepository;
use App\Wishlist\WishlistStore;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Container;
use CoreCommerce\Core\Database\ColumnValidator;

/**
 * Puts the services of the shop into the container before a web request is handled. Nothing here reads the database:
 * a service is created when something asks for it.
 *
 * The order matters: the CSP object exists before the modules register (a module can allow its own sources,
 * CspPolicy::allow), and the translations are registered after the services they use.
 */
final class ShopServices
{
    private const CONTENT_PAGE_COLUMNS = [
        'id', 'title', 'slug', 'group_name', 'content', 'meta_title', 'meta_description', 'sort_order', 'is_published',
        'created_at', 'updated_at',
    ];

    public static function register(Application $app): void
    {
        ColumnValidator::registerWhitelist('content_pages', self::CONTENT_PAGE_COLUMNS);

        $container = $app->getContainer();
        $app->instance(Container::class, $container);

        $container->singleton(ImageUploader::class, static fn () => new ImageUploader(self::uploads()));
        IntegrationServiceProvider::register($app);

        self::registerSettings($app, $container);
        self::registerShop($app, $container);

        DeliveryServiceProvider::register($app);
        CronServiceProvider::register($app);
        MailServiceProvider::register($app);
        $container->singleton(CspPolicy::class, static fn () => new CspPolicy());
        ModuleLoader::register($app, MODULES_PATH);

        self::registerVisitor($app, $container);

        PaymentServiceProvider::register($app);
        SearchServiceProvider::register($app);
        TranslationServiceProvider::register($app);
    }

    /** Settings of the administration panel and what reads them. */
    private static function registerSettings(Application $app, Container $container): void
    {
        $container->singleton(SettingsService::class, static fn () => new SettingsService());
        $container->singleton(
            ThemeCatalog::class,
            static fn (Container $c) => new ThemeCatalog(THEMES_PATH, $c->make(SettingsService::class))
        );
        $container->singleton(
            ThemeInstaller::class,
            static fn (Container $c) => new ThemeInstaller($c->make(ThemeCatalog::class))
        );
        $container->singleton(
            GeneralSettingsService::class,
            static fn (Container $c) => new GeneralSettingsService(
                $c->make(SettingsService::class),
                self::uploads(),
                (string) $app->getConfig('app.name'),
                $c->make(CurrencyService::class)
            )
        );
        $container->singleton(
            LocalizationSettingsService::class,
            static fn (Container $c) => new LocalizationSettingsService(
                $c->make(SettingsService::class),
                $app->make('locale'),
                (string) $app->getConfig('app.timezone')
            )
        );
        $container->singleton(
            ContactsSettingsService::class,
            static fn (Container $c) => new ContactsSettingsService($c->make(SettingsService::class))
        );
        $container->singleton(
            LocalePolicy::class,
            static fn (Container $c) => new LocalePolicy(
                $c->make(LocalizationSettingsService::class),
                $app->make('locale')->getDefaultLocale()
            )
        );
        $container->singleton(
            StoreInfo::class,
            static fn (Container $c) => new StoreInfo($c->make(SettingsService::class), (string) $app->getConfig('app.name'))
        );
        $container->singleton(
            MeasureUnits::class,
            static fn (Container $c) => new MeasureUnits($c->make(SettingsService::class))
        );
        $container->singleton(
            MediaSettingsService::class,
            static fn (Container $c) => new MediaSettingsService($c->make(SettingsService::class), self::uploads())
        );
        $container->singleton(
            ProductImageProcessor::class,
            static fn (Container $c) => new ProductImageProcessor($c->make(MediaSettingsService::class), self::uploads())
        );
    }

    /** Prices, currencies, taxes and checkout rules. */
    private static function registerShop(Application $app, Container $container): void
    {
        $container->singleton(
            CurrencyService::class,
            static fn (Container $c) => new CurrencyService($c->make(SettingsService::class))
        );
        $container->singleton(
            CartPriceService::class,
            static fn (Container $c) => new CartPriceService($c->make(SettingsService::class))
        );
        $container->singleton(ExchangeRateClient::class, static fn () => new ExchangeRateClient());
        $container->singleton(TaxProviderRegistry::class, static function (Container $c) {
            $registry = new TaxProviderRegistry();
            $registry->register(new ManualTaxProvider($c->make(TaxRateService::class), $c->make(TaxClassService::class)));

            return $registry;
        });
        $container->singleton(
            TaxSettingsService::class,
            static fn (Container $c) => new TaxSettingsService(
                $c->make(SettingsService::class),
                $c->make(TaxProviderRegistry::class)
            )
        );
        $container->singleton(
            CheckoutRuleService::class,
            static fn (Container $c) => new CheckoutRuleService(
                $c->make(CurrencyService::class),
                $c->make(PaymentMethodService::class),
                $c->make(DeliveryMethodService::class),
                static fn (): string => (string) $app->make('locale')->getLocale(),
                static fn (): array => $c->make(LocalizationSettingsService::class)->formValues()['locales']
            )
        );
        $container->singleton(
            CurrencySwitchService::class,
            static fn (Container $c) => new CurrencySwitchService(
                $c->make(CurrencyService::class),
                $c->make(SettingsService::class),
                $c->make(ExchangeRateClient::class),
                $c->make(CheckoutRuleService::class)
            )
        );
        $container->singleton(HttpClient::class, static fn () => new CurlHttpClient());
    }

    /** What belongs to one visitor: the cart, the wishlist, the comparison and the country. */
    private static function registerVisitor(Application $app, Container $container): void
    {
        // The cart: a guest's in the session, a logged-in buyer's saved in the database (App\Cart\CartStore).
        $container->singleton(CartStore::class, static fn (Container $c) => new CartStore(
            $c->make(CartRepository::class),
            $c->make(CartLineFactory::class),
            $c->make(CartPriceService::class),
            $c->make(InventoryInterface::class)
        ));
        $container->singleton(
            WishlistStore::class,
            static fn (Container $c) => new WishlistStore($c->make(WishlistRepository::class))
        );
        $container->singleton(CompareStore::class, static fn () => new CompareStore());
        // The visitor's country from the CDN header (checkout without a country choice); read only when TRUST_PROXY=true.
        $container->singleton(
            CdnCountry::class,
            static fn () => new CdnCountry((bool) $app->getConfig('security.trust_proxy'))
        );
    }

    private static function uploads(): string
    {
        return PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads';
    }
}
