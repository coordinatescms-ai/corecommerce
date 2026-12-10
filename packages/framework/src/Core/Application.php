<?php

declare(strict_types=1);

namespace CoreCommerce\Core;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Database\ColumnValidator;
use CoreCommerce\Core\View\TwigEngine;
use CoreCommerce\Core\View\TemplateEngine;
use CoreCommerce\Core\I18n\Translator;
use CoreCommerce\Core\I18n\LocaleManager;
use CoreCommerce\Core\I18n\LocalePacks;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Security\CsrfProtection;
use CoreCommerce\Core\Security\AdminGuard;
use CoreCommerce\Core\Security\Middleware;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Hooks\HookRegistry;
use CoreCommerce\Core\Hooks\HookService;
use CoreCommerce\Core\Rules\RuleEvaluator;
use CoreCommerce\Core\Rules\RulesEngine;
use CoreCommerce\Core\UI\UILibrary;

class Application
{
    private static ?Application $instance = null;
    private Container $container;
    private array $config = [];

    private function __construct()
    {
        $this->container = new Container();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function bootstrap(array $config): self
    {
        $this->config = $config;

        $this->registerCoreBindings();
        $this->configureDatabase();
        $this->registerColumnWhitelists();
        $this->registerCoreMiddleware();

        return $this;
    }

    private function registerCoreMiddleware(): void
    {
        RouteLoader::registerMiddleware('auth', [Middleware::class, 'auth']);
        RouteLoader::registerMiddleware('guest', [Middleware::class, 'guest']);
        RouteLoader::registerMiddleware('admin', [Middleware::class, 'admin']);
    }

    private function registerCoreBindings(): void
    {
        $this->container->instance('app', $this);
        $this->container->instance('config', $this->config);
        $this->container->instance('container', $this->container);

        $this->container->singleton(TwigEngine::class, function () {
            return new TwigEngine(
                $this->config['views']['path'],
                $this->config['theme']['default'],
                $this->config['views']['cache'],
                $this->config['views']['compiled'],
                $this->config['app']['debug']
            );
        });

        $this->container->singleton(TemplateEngine::class, function ($container) {
            return new TemplateEngine($container->make(TwigEngine::class));
        });

        $this->container->alias(TemplateEngine::class, 'view');

        $this->container->singleton(LocaleManager::class, function () {
            $localeConfig = $this->config['i18n']['locales'] ?? [];
            // languages installed as folders (src/lang/<code>/) need no entry in config.php; config.php wins
            $localeConfig = LocalePacks::merge($localeConfig, SRC_PATH . DIRECTORY_SEPARATOR . 'lang');
            $manager = new LocaleManager(
                $this->config['app']['locale'],
                array_keys($localeConfig)
            );

            foreach ($localeConfig as $code => $settings) {
                $manager->setLocaleConfig((string) $code, (array) $settings);
            }

            return $manager;
        });

        $this->container->singleton(Translator::class, function ($container) {
            $localeManager = $container->make(LocaleManager::class);
            return new Translator(
                $localeManager->getLocale(),
                SRC_PATH . DIRECTORY_SEPARATOR . 'lang'
            );
        });

        $this->container->alias(Translator::class, 'translator');
        $this->container->alias(LocaleManager::class, 'locale');

        $this->container->singleton(Auth::class, function () {
            Auth::setUserKey('user');
            return new Auth();
        });

        $this->container->singleton(CsrfProtection::class, function () {
            return new CsrfProtection();
        });

        $this->container->singleton(AdminGuard::class, function () {
            AdminGuard::setAdminRole('admin');
            AdminGuard::setLoginRoute('/admin/login');
            AdminGuard::setDashboardRoute('/admin');
            return new AdminGuard();
        });

        $this->container->alias(Auth::class, 'auth');
        $this->container->alias(CsrfProtection::class, 'csrf');
        $this->container->alias(AdminGuard::class, 'admin');

        $this->container->singleton(HookRegistry::class, function () {
            return new HookRegistry();
        });

        $this->container->singleton(HookService::class, function ($container) {
            return new HookService($container->make(HookRegistry::class));
        });

        $this->container->alias(HookService::class, 'hooks');

        $this->container->singleton(RuleEvaluator::class, function () {
            return new RuleEvaluator();
        });

        $this->container->singleton(RulesEngine::class, function ($container) {
            return new RulesEngine($container->make(RuleEvaluator::class));
        });

        $this->container->alias(RulesEngine::class, 'rules');

        $this->container->singleton(UILibrary::class, function () {
            return new UILibrary();
        });

        $this->container->alias(UILibrary::class, 'ui');

        $this->container->singleton(Flash::class, function () {
            return new Flash();
        });

        $this->container->alias(Flash::class, 'flash');
    }

    private function configureDatabase(): void
    {
        Connection::configure($this->config['database']);
    }

    private function registerColumnWhitelists(): void
    {
        ColumnValidator::registerWhitelists([
            'users' => ['id', 'name', 'email', 'password', 'created_at', 'updated_at'],
            'user_roles' => ['id', 'user_id', 'role', 'created_at', 'updated_at'],
            'products' => ['id', 'name', 'slug', 'description', 'meta_title', 'meta_description', 'price', 'old_price', 'base_price', 'base_old_price', 'stock', 'has_options', 'category_id', 'brand_id', 'tax_class_id', 'weight_kg', 'length_cm', 'width_cm', 'height_cm', 'hs_code', 'origin_country', 'customs_description', 'is_hit', 'is_sale', 'is_new', 'is_recommended', 'promo_at', 'created_at', 'updated_at'],
            'categories' => ['id', 'name', 'slug', 'parent_id', 'description', 'image', 'meta_title', 'meta_description', 'carousel_icon', 'show_in_carousel', 'carousel_popularity', 'created_at', 'updated_at'],
            'orders' => ['id', 'user_id', 'status', 'total', 'currency', 'created_at', 'updated_at'],
            'delivery_methods' => ['id', 'name', 'description', 'carrier', 'pickup_address', 'price', 'sort_order', 'is_enabled', 'created_at', 'updated_at'],
            'order_shipments' => ['id', 'order_id', 'method_id', 'carrier', 'method_name', 'country', 'destination', 'recipient_name', 'recipient_phone', 'weight_grams', 'declared_value', 'cost', 'charged', 'currency', 'status', 'tracking_number', 'label_url', 'attempts', 'last_error', 'created_at', 'updated_at'],
            'tax_classes' => ['id', 'name', 'is_default', 'sort_order', 'created_at', 'updated_at'],
            'tax_rates' => ['id', 'name', 'country', 'region', 'tax_class_id', 'rate_bp', 'is_enabled', 'created_at', 'updated_at'],
            'checkout_rules' => ['id', 'name', 'is_enabled', 'priority', 'match_mode', 'stop_after', 'conditions', 'actions', 'created_at', 'updated_at'],
            'payment_methods' => ['id', 'name', 'description', 'gateway', 'sort_order', 'is_enabled', 'created_at', 'updated_at'],
            'plugins' => ['slug', 'is_enabled', 'created_at', 'updated_at'],
            'jobs' => ['id', 'queue', 'type', 'payload', 'attempts', 'max_attempts', 'available_at', 'reserved_at', 'failed_at', 'last_error', 'created_at'],
            'order_items' => ['id', 'order_id', 'product_id', 'variant_id', 'sku', 'options_json', 'quantity', 'price', 'created_at', 'updated_at'],
            'cart_items' => ['id', 'user_id', 'product_id', 'variant_id', 'quantity', 'created_at', 'updated_at'],
            'attribute_groups' => ['id', 'name', 'sort_order', 'created_at', 'updated_at'],
            'attributes' => ['id', 'code', 'name', 'type', 'unit', 'number_scale', 'group_id', 'is_filterable', 'sort_order', 'created_at', 'updated_at'],
            'attribute_values' => ['id', 'attribute_id', 'code', 'label', 'swatch', 'sort_order', 'created_at', 'updated_at'],
            'category_attributes' => ['category_id', 'attribute_id', 'sort_order'],
            'product_attributes' => ['product_id', 'attribute_id', 'role', 'sort_order'],
            'product_attribute_choices' => ['product_id', 'attribute_id', 'value_id'],
            'product_attribute_numbers' => ['product_id', 'attribute_id', 'value'],
            'product_attribute_flags' => ['product_id', 'attribute_id', 'value'],
            'product_variants' => ['id', 'product_id', 'sku', 'options_hash', 'price', 'old_price', 'stock', 'is_active', 'sort_order', 'created_at', 'updated_at'],
            'variant_option_values' => ['variant_id', 'product_id', 'attribute_id', 'value_id'],
            'product_facets' => ['product_id', 'attribute_id', 'value_id', 'value_number'],
            'product_option_values' => ['product_id', 'attribute_id', 'value_id', 'price_delta', 'sort_order'],
            'stock_items' => ['variant_id', 'on_hand', 'reserved', 'updated_at'],
            'stock_movements' => ['id', 'variant_id', 'sku', 'type', 'location_id', 'quantity', 'on_hand_after', 'reserved_after', 'comment', 'reference', 'user_id', 'created_at'],
            'stock_locations' => ['id', 'code', 'name', 'address', 'is_default', 'is_active', 'priority', 'external_id', 'created_at', 'updated_at'],
            'stock_location_items' => ['location_id', 'variant_id', 'on_hand', 'updated_at'],
            'brands' => ['id', 'name', 'slug', 'created_at', 'updated_at'],
            'product_lists' => ['id', 'title', 'product_ids', 'is_enabled', 'sort_order', 'created_at', 'updated_at'],
            'home_banners' => ['id', 'desktop_image', 'mobile_image', 'link_url', 'alt_text', 'starts_at', 'ends_at', 'is_enabled', 'sort_order', 'created_at', 'updated_at'],
            'currencies' => ['code', 'name', 'symbol', 'symbol_position', 'symbol_space', 'decimal_separator', 'thousands_separator', 'decimals', 'is_active', 'sort_order', 'created_at', 'updated_at'],
            'currency_switches' => ['id', 'from_code', 'to_code', 'mode', 'rate', 'source_url', 'products_updated', 'variants_updated', 'options_updated', 'user_id', 'created_at'],
            'settings' => ['setting_key', 'setting_value', 'updated_at'],
            'product_images' => ['id', 'product_id', 'filename', 'sort_order', 'is_main', 'created_at'],
            'cron_tasks' => ['id', 'code', 'title_key', 'title', 'script', 'params', 'schedule', 'is_enabled', 'timeout_seconds', 'next_run', 'last_run', 'last_finished_at', 'last_status', 'last_exit_code', 'last_duration_ms', 'last_output', 'running_since', 'run_requested', 'created_at', 'updated_at'],
            'cron_runs' => ['id', 'task_code', 'started_at', 'finished_at', 'duration_ms', 'status', 'exit_code', 'trigger_type', 'output'],
        ]);
    }

    public function getContainer(): Container
    {
        return $this->container;
    }

    public function getConfig(string $key = null): mixed
    {
        if ($key === null) {
            return $this->config;
        }

        $keys = explode('.', $key);
        $value = $this->config;

        foreach ($keys as $k) {
            if (!isset($value[$k])) {
                return null;
            }
            $value = $value[$k];
        }

        return $value;
    }

    public function make(string $abstract, array $parameters = []): mixed
    {
        return $this->container->make($abstract, $parameters);
    }

    public function bind(string $abstract, mixed $concrete = null, bool $shared = false): void
    {
        $this->container->bind($abstract, $concrete, $shared);
    }

    public function singleton(string $abstract, mixed $concrete = null): void
    {
        $this->container->singleton($abstract, $concrete);
    }

    public function instance(string $abstract, mixed $instance): void
    {
        $this->container->instance($abstract, $instance);
    }
}
