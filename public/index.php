<?php

require_once __DIR__ . '/../config.php';

\App\Logging\LogBootstrap::register(STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');
\App\Http\ErrorPage::register(dirname(__DIR__) . '/src/lang', (bool) ($config['app']['debug'] ?? false));

use CoreCommerce\Core\Application;
use CoreCommerce\Core\RouteLoader;
use App\Services\UserService;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Security\CsrfProtection;

$app = Application::getInstance();
$app->bootstrap($config);
\CoreCommerce\Core\Database\ColumnValidator::registerWhitelist('content_pages', ['id', 'title', 'slug', 'group_name', 'content', 'meta_title', 'meta_description', 'sort_order', 'is_published', 'created_at', 'updated_at']);
$app->instance(\CoreCommerce\Core\Container::class, $app->getContainer());
$app->getContainer()->singleton(\App\Services\ImageUploader::class, fn() => new \App\Services\ImageUploader(PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
\App\Integration\IntegrationServiceProvider::register($app);
$app->getContainer()->singleton(\App\Services\SettingsService::class, fn() => new \App\Services\SettingsService());
$app->getContainer()->singleton(\App\Themes\ThemeCatalog::class, fn($c) => new \App\Themes\ThemeCatalog(THEMES_PATH, $c->make(\App\Services\SettingsService::class)));
$app->getContainer()->singleton(\App\Themes\ThemeInstaller::class, fn($c) => new \App\Themes\ThemeInstaller($c->make(\App\Themes\ThemeCatalog::class)));
$app->getContainer()->singleton(\App\Services\CurrencyService::class, fn($c) => new \App\Services\CurrencyService($c->make(\App\Services\SettingsService::class)));
$app->getContainer()->singleton(\App\Services\CartPriceService::class, fn($c) => new \App\Services\CartPriceService($c->make(\App\Services\SettingsService::class)));
$app->getContainer()->singleton(\App\Services\ExchangeRateClient::class, fn() => new \App\Services\ExchangeRateClient());
$app->getContainer()->singleton(\App\Tax\TaxProviderRegistry::class, function ($c) {
    $registry = new \App\Tax\TaxProviderRegistry();
    $registry->register(new \App\Tax\ManualTaxProvider($c->make(\App\Services\TaxRateService::class), $c->make(\App\Services\TaxClassService::class)));

    return $registry;
});
$app->getContainer()->singleton(\App\Services\TaxSettingsService::class, fn($c) => new \App\Services\TaxSettingsService($c->make(\App\Services\SettingsService::class), $c->make(\App\Tax\TaxProviderRegistry::class)));
$app->getContainer()->singleton(\App\Services\CheckoutRuleService::class, fn($c) => new \App\Services\CheckoutRuleService($c->make(\App\Services\CurrencyService::class), $c->make(\App\Services\PaymentMethodService::class), $c->make(\App\Services\DeliveryMethodService::class), fn(): string => (string) $app->make('locale')->getLocale(), fn(): array => $c->make(\App\Services\LocalizationSettingsService::class)->formValues()['locales']));
$app->getContainer()->singleton(\App\Services\CurrencySwitchService::class, fn($c) => new \App\Services\CurrencySwitchService($c->make(\App\Services\CurrencyService::class), $c->make(\App\Services\SettingsService::class), $c->make(\App\Services\ExchangeRateClient::class), $c->make(\App\Services\CheckoutRuleService::class)));
$app->getContainer()->singleton(\App\Services\GeneralSettingsService::class, fn($c) => new \App\Services\GeneralSettingsService($c->make(\App\Services\SettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads', (string) $app->getConfig('app.name'), $c->make(\App\Services\CurrencyService::class)));
$app->getContainer()->singleton(\App\Services\LocalizationSettingsService::class, fn($c) => new \App\Services\LocalizationSettingsService($c->make(\App\Services\SettingsService::class), $app->make('locale'), (string) $app->getConfig('app.timezone')));
$app->getContainer()->singleton(\App\Services\ContactsSettingsService::class, fn($c) => new \App\Services\ContactsSettingsService($c->make(\App\Services\SettingsService::class)));
$app->getContainer()->singleton(\App\Social\HttpClient::class, fn() => new \App\Social\CurlHttpClient());
$app->getContainer()->singleton(\App\Support\MeasureUnits::class, fn($c) => new \App\Support\MeasureUnits($c->make(\App\Services\SettingsService::class)));
$app->getContainer()->singleton(\App\Support\LocalePolicy::class, fn($c) => new \App\Support\LocalePolicy($c->make(\App\Services\LocalizationSettingsService::class), $app->make('locale')->getDefaultLocale()));
$app->getContainer()->singleton(\App\Support\StoreInfo::class, fn($c) => new \App\Support\StoreInfo($c->make(\App\Services\SettingsService::class), (string) $app->getConfig('app.name')));
$app->getContainer()->singleton(\App\Services\MediaSettingsService::class, fn($c) => new \App\Services\MediaSettingsService($c->make(\App\Services\SettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
$app->getContainer()->singleton(\App\Services\ProductImageProcessor::class, fn($c) => new \App\Services\ProductImageProcessor($c->make(\App\Services\MediaSettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
\App\Delivery\DeliveryServiceProvider::register($app);
\App\Cron\CronServiceProvider::register($app);
\App\Mail\MailServiceProvider::register($app);
// The CSP object exists before the modules register, so a module can allow its own sources (CspPolicy::allow).
$app->getContainer()->singleton(\App\Security\CspPolicy::class, fn() => new \App\Security\CspPolicy());
\App\Modules\ModuleLoader::register($app, MODULES_PATH);
// The visitor's country from the CDN header (checkout without a country choice); read only when TRUST_PROXY=true.
// The cart: a guest's in the session, a logged-in buyer's saved in the database (App\Cart\CartStore).
$app->getContainer()->singleton(\App\Cart\CartStore::class, fn($c) => new \App\Cart\CartStore(
    $c->make(\App\Cart\CartRepository::class), $c->make(\App\Cart\CartLineFactory::class), $c->make(\App\Services\CartPriceService::class), $c->make(\App\Inventory\InventoryInterface::class)
));
$app->getContainer()->singleton(\App\Wishlist\WishlistStore::class, fn($c) => new \App\Wishlist\WishlistStore($c->make(\App\Wishlist\WishlistRepository::class)));
$app->getContainer()->singleton(\App\Compare\CompareStore::class, fn() => new \App\Compare\CompareStore());
$app->getContainer()->singleton(\App\Support\CdnCountry::class, fn() => new \App\Support\CdnCountry((bool) $app->getConfig('security.trust_proxy')));
\App\Payment\PaymentServiceProvider::register($app);
\App\Search\SearchServiceProvider::register($app);


// HTTPS redirect, HSTS and Content-Security-Policy from System → Security and SSL (config security.disabled = emergency switch).
if (PHP_SAPI !== 'cli' && !$app->getConfig('security.disabled')) {
    try {
        $gate = \App\Security\SecurityGate::decide(
            $app->make(\App\Services\SecuritySettingsService::class)->formValues(),
            new \App\Security\TransportSecurity($_SERVER, (bool) $app->getConfig('security.trust_proxy')),
            $app->make(\App\Support\StoreInfo::class)->getSiteUrl(),
            $app->make(\App\Security\CspPolicy::class)
        );

        if ($gate['redirect'] !== null) {
            http_response_code($gate['redirect'][0]);
            header('Location: ' . $gate['redirect'][1]);
            exit;
        }

        foreach ($gate['headers'] as $line) {
            header($line, true);
        }
    } catch (\Throwable $e) {
        error_log('Security headers not applied: ' . $e->getMessage());
    }
}

\App\Security\ClientIp::configure((bool) $app->getConfig('security.trust_proxy'), (array) $app->getConfig('security.trusted_proxies'));

\CoreCommerce\Core\Http\Session::configure((new \App\Security\TransportSecurity($_SERVER, (bool) $app->getConfig('security.trust_proxy')))->isSecure());

$view = $app->make('view');
$translator = $app->make('translator');
$locale = $app->make('locale');
$auth = $app->make('auth');
$csrf = $app->make('csrf');
$admin = $app->make('admin');
$flash = $app->make('flash');

\App\Delivery\DeliveryServiceProvider::boot($app);
\App\Payment\PaymentServiceProvider::boot($app);
\App\Modules\ModuleLoader::boot($app);
\App\Integration\IntegrationServiceProvider::boot($app);

// QUEUE_DRIVER=sync: background jobs added during this request (a waybill) are run right after the response is sent.
// Any other driver: a worker runs them (php bin/console queue:work, cron every minute).
if ((string) $app->getConfig('queue.driver') === 'sync') {
    register_shutdown_function(function () use ($app) {
        if (!$app->make(\App\Support\Queue\DatabaseQueue::class)->pushedInThisRequest()) {
            return;
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        try {
            $app->make(\App\Support\Queue\Worker::class)->work(5);
        } catch (\Throwable $e) {
            error_log('Queue worker failed: ' . $e->getMessage());
        }
    });
}

// Roles and existence of the logged-in user are re-read from the database once per request,
// so a role change or a deleted account takes effect immediately.
Auth::setUserResolver(fn(int $id) => $app->make(UserService::class)->findSessionUser($id));
Auth::setRememberStore($app->make(\App\Services\RememberTokenService::class));
$themePreview = \App\Themes\ThemeRuntime::apply($view, $app->make(\CoreCommerce\Core\View\TwigEngine::class), $app->make(\App\Themes\ThemeCatalog::class), (string) $app->getConfig('app.key'));

$themeLoader = $app->make(\CoreCommerce\Core\View\TwigEngine::class)->getTwig()->getLoader();

if ($themeLoader instanceof \Twig\Loader\FilesystemLoader) {
    \App\Modules\ModuleLoader::applyViews($themeLoader);
}

// {{ slot('name') }} in a template: the piece of the page a module put there (empty without the module).
$app->make(\CoreCommerce\Core\View\TwigEngine::class)->getTwig()->addFunction(new \Twig\TwigFunction(
    'slot',
    static fn(array $context, string $name): string => \App\View\Slots::render($name, $context),
    ['needs_context' => true, 'is_safe' => ['html']]
));

// {{ html|insert_slot('name') }}: puts slot('name') after the 1st, 2nd ... 8th paragraph of an article (the renderer gets paragraph = N in its context).
$app->make(\CoreCommerce\Core\View\TwigEngine::class)->getTwig()->addFilter(new \Twig\TwigFilter(
    'insert_slot',
    static fn(array $context, string $html, string $name, int $max = 8): string => \App\View\Slots::insertAfterParagraphs($html, $name, $context, $max),
    ['needs_context' => true, 'is_safe' => ['html']]
));

// {{ update_available() }} in the tabs of the settings: the newer framework version found by the last check (or null).
$app->make(\CoreCommerce\Core\View\TwigEngine::class)->getTwig()->addFunction(new \Twig\TwigFunction(
    'update_available',
    static fn(): ?string => $app->make(\App\Update\UpdateNotice::class)->version()
));

// {{ csp_nonce() }}: the nonce of this request for inline <script> and <style> (Content-Security-Policy, System → Security and SSL).
$app->make(\CoreCommerce\Core\View\TwigEngine::class)->getTwig()->addFunction(new \Twig\TwigFunction('csp_nonce', static fn(): string => $app->make(\App\Security\CspPolicy::class)->nonce()));
// {{ asset_url('/assets/css/tailwind.css') }}: the file of public/ with ?v=<time of change>, so a browser loads a rebuilt file at once.
$app->make(\CoreCommerce\Core\View\TwigEngine::class)->getTwig()->addFunction(new \Twig\TwigFunction('asset_url', static function (string $path): string {
    $file = PUBLIC_PATH . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);

    return $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}));
// Time zone chosen in Settings → General → Localization (falls back to the configured one when the database is unavailable).
try {
    date_default_timezone_set($app->make(\App\Services\LocalizationSettingsService::class)->timezone());
} catch (\Throwable $e) {
    error_log($e->getMessage());
}

// Interface language. Priority: the language set by the administrator; then the visitor's own choice (cookie, see
// LocaleController) unless the administrator reserved the choice; the admin panel uses the signed-in person's choice.
$inAdminArea = (bool) preg_match('#^/admin(/|$)#', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
$cookieLocale = $_COOKIE['locale'] ?? null;
$resolvedLocale = $app->make(\App\Support\LocalePolicy::class)->resolve(is_string($cookieLocale) ? $cookieLocale : null, $inAdminArea, $locale->getSupportedLocales());

if ($locale->isSupported($resolvedLocale)) {
    $locale->setLocale($resolvedLocale);
    $translator->setLocale($resolvedLocale);
}

$view->addGlobal('app', $app);
$view->addGlobal('admin_menu', \App\Admin\AdminMenu::items());
$view->addGlobal('current_uri', (string) ($_SERVER['REQUEST_URI'] ?? '/'));
$view->addGlobal('translator', $translator);
$view->addGlobal('locale', $locale);
$view->addGlobal('auth', $auth);
$view->addGlobal('csrf', $csrf);
$view->addGlobal('admin', $admin);
$view->addGlobal('flash', $flash);
$view->addGlobal('i18n', $app->make(\App\Support\LocalePolicy::class));
$view->addGlobal('blocks', $app->make(\App\Services\BlockSettingsService::class));
$view->addGlobal('units', $app->make(\App\Support\MeasureUnits::class));
$view->addGlobal('store', $app->make(\App\Support\StoreInfo::class));
$view->addGlobal('store_notice', null);
$contentGroups = [];

if (!$inAdminArea) {
    try {
        $contentGroups = $app->make(\App\Services\ContentPageService::class)->groups(true);
    } catch (\Throwable $e) {
        error_log('Published content could not be loaded: ' . $e->getMessage());
    }
}

$view->addGlobal('content_groups', $contentGroups);
$view->addGlobal('currency', new \App\Support\CurrencyContext($app->make(\App\Services\CurrencyService::class)));
$view->addGlobal('compare', $app->make(\App\Compare\CompareStore::class));
$view->addGlobal('wishlist', $app->make(\App\Wishlist\WishlistStore::class));
$view->addGlobal('cart_summary', new \App\Support\CartSummary($app->make(\App\Cart\CartStore::class)));

RouteLoader::loadFromControllers(SRC_PATH . DIRECTORY_SEPARATOR . 'Controllers');

if (file_exists(SRC_PATH . DIRECTORY_SEPARATOR . 'routes.php')) {
    require_once SRC_PATH . DIRECTORY_SEPARATOR . 'routes.php';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';

// Store status (System → Store status): in development and maintenance visitors get a 503 page; administrators and the
// login/language routes keep working, and administrators see a notice on the public pages.
$requestPath = (string) parse_url($uri, PHP_URL_PATH);
$storeMode = \App\Support\StoreMode::RELEASE;

try {
    $storeMode = $app->make(\App\Support\StoreInfo::class)->mode();
} catch (\Throwable $e) {
    error_log($e->getMessage());
}

if ($storeMode !== \App\Support\StoreMode::RELEASE) {
    $isAdmin = \CoreCommerce\Core\Security\AdminGuard::check();
    $view->addGlobal('store_notice', $isAdmin ? $storeMode : null);

    if (!$isAdmin && !preg_match('#^/(admin(/|$)|login$|logout$|locale/|uploads/|assets/)#', $requestPath)) {
        http_response_code(503);
        header('Retry-After: 3600');
        echo $view->render('maintenance', ['mode' => $storeMode]);
        exit;
    }
}

$route = RouteLoader::match($method, $uri);

if ($route === null) {
    http_response_code(404);
    echo $view->render('404');
    exit;
}

// A request body larger than post_max_size arrives EMPTY (no $_POST, no $_FILES): say so
// instead of reporting a misleading CSRF error.
$incoming = \CoreCommerce\Core\Http\Request::fromGlobals();

if (
    $method === 'POST'
    && $incoming->post->all() === [] && $incoming->files->all() === []
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
    && preg_match('#^(multipart/form-data|application/x-www-form-urlencoded)#i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))
) {
    http_response_code(413);
    echo htmlspecialchars($translator->trans('error_request_too_large'), ENT_QUOTES, 'UTF-8');
    exit;
}

if (CsrfProtection::shouldVerify($method) && !\App\Http\CsrfExemptions::matches($requestPath) && !CsrfProtection::validateRequest()) {
    http_response_code(403);
    echo 'CSRF token mismatch';
    exit;
}

// Keep the preview notice visible even when an installed theme supplies its own layout template.
if ($themePreview !== null && !preg_match('#^/admin(?:/|$)#', $requestPath) && $method === 'GET') {
    ob_start(static function (string $html) use ($themePreview, $translator, $csrf): string {
        if (!str_contains($html, '<html') || !str_contains($html, '</body>') || str_contains($html, 'data-theme-preview')) {
            return $html;
        }

        foreach (headers_list() as $header) {
            if (stripos($header, 'Content-Type: application/json') === 0) {
                return $html;
            }
        }

        $message = htmlspecialchars($translator->trans('theme_preview_active', ['name' => $themePreview['name']]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $button = htmlspecialchars($translator->trans('theme_preview_exit'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $banner = '<div data-theme-preview class="bg-blue-50 border-b border-blue-200 px-4 py-3 text-blue-900" role="status"><div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3"><p class="text-sm font-medium">' . $message . '</p><form method="POST" action="/theme/preview/exit">' . $csrf->field() . '<button type="submit" class="rounded-md border border-blue-300 bg-white px-3 py-1.5 text-sm font-medium hover:bg-blue-100">' . $button . '</button></form></div></div>';

        return preg_replace_callback('/<body\b[^>]*>/i', static fn(array $match): string => $match[0] . $banner, $html, 1) ?? $html;
    });
}

try {
    RouteLoader::runMiddleware($route['middleware'] ?? [], $route);
} catch (\RuntimeException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    echo 'Server configuration error';
    exit;
}

$handler = $route['handler'];
$params = $route['params'];

if (is_callable($handler)) {
    call_user_func_array($handler, array_values($params));
} elseif (is_string($handler)) {
    [$controllerClass, $method] = explode('@', $handler);

    if (!class_exists($controllerClass)) {
        http_response_code(500);
        echo "Controller not found: {$controllerClass}";
        exit;
    }

    $controller = $app->make($controllerClass);

    if (!method_exists($controller, $method)) {
        http_response_code(500);
        echo "Method not found: {$method}";
        exit;
    }

    call_user_func_array([$controller, $method], array_values($params));
} else {
    http_response_code(500);
    echo 'Invalid route handler';
    exit;
}
