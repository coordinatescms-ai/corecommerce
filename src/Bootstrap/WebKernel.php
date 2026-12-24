<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Http\CsrfExemptions;
use App\Support\StoreInfo;
use App\Support\StoreMode;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Http\Request;
use CoreCommerce\Core\RouteLoader;
use CoreCommerce\Core\Security\AdminGuard;
use CoreCommerce\Core\Security\CsrfProtection;

/**
 * Handles one web request: services, security, extensions, language, route, then the page.
 * The route is found before the templates are prepared, so a missing file is answered without loading the theme.
 */
final class WebKernel
{
    public static function handle(Application $app): void
    {
        ShopServices::register($app);
        RequestSecurity::apply($app);
        ExtensionBoot::boot($app);
        LocaleBootstrap::apply($app);

        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);

        self::loadRoutes();
        $route = RouteLoader::match($method, $uri);

        // A missing picture, script or a robot probing for /something.php: a short answer, no theme and no page queries.
        if ($route === null && self::looksLikeFile($path)) {
            self::stop(404, $app->make('translator')->trans('page_not_found'));
        }

        $themePreview = ViewBootstrap::apply($app);
        self::enforceStoreMode($app, $path);

        if ($route === null) {
            http_response_code(404);
            echo $app->make('view')->render('404');
            exit;
        }

        self::rejectOversizedRequest($app, $method);

        if (CsrfProtection::shouldVerify($method) && !CsrfExemptions::matches($path) && !CsrfProtection::validateRequest()) {
            self::stop(403, 'CSRF token mismatch');
        }

        // Keep the preview notice visible even when an installed theme supplies its own layout template.
        if ($themePreview !== null && $method === 'GET' && !preg_match('#^/admin(?:/|$)#', $path)) {
            ThemePreviewBanner::start($app, (string) $themePreview['name']);
        }

        RouteDispatcher::dispatch($app, $route);
    }

    /** True for an address that ends with a file extension. */
    public static function looksLikeFile(string $path): bool
    {
        return preg_match('#\.[A-Za-z0-9]{1,8}$#', $path) === 1;
    }

    /** The routes of the modules are already registered; then the ones of the controllers and of src/routes.php. */
    private static function loadRoutes(): void
    {
        RouteLoader::loadFromControllers(SRC_PATH . DIRECTORY_SEPARATOR . 'Controllers');

        $file = SRC_PATH . DIRECTORY_SEPARATOR . 'routes.php';

        if (is_file($file)) {
            require_once $file;
        }
    }

    /**
     * Store status (System → Store status): in development and maintenance visitors get a 503 page; administrators and the
     * login/language routes keep working, and administrators see a notice on the public pages.
     */
    private static function enforceStoreMode(Application $app, string $path): void
    {
        $mode = StoreMode::RELEASE;

        try {
            $mode = $app->make(StoreInfo::class)->mode();
        } catch (\Throwable $e) {
            error_log($e->getMessage());
        }

        if ($mode === StoreMode::RELEASE) {
            return;
        }

        $view = $app->make('view');
        $isAdmin = AdminGuard::check();
        $view->addGlobal('store_notice', $isAdmin ? $mode : null);

        if (!$isAdmin && !preg_match('#^/(admin(/|$)|login$|logout$|locale/|uploads/|assets/)#', $path)) {
            http_response_code(503);
            header('Retry-After: 3600');
            echo $view->render('maintenance', ['mode' => $mode]);
            exit;
        }
    }

    /** A request body larger than post_max_size arrives EMPTY: say so instead of reporting a misleading CSRF error. */
    private static function rejectOversizedRequest(Application $app, string $method): void
    {
        $incoming = Request::fromGlobals();

        if (
            $method === 'POST'
            && $incoming->post->all() === [] && $incoming->files->all() === []
            && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
            && preg_match('#^(multipart/form-data|application/x-www-form-urlencoded)#i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))
        ) {
            self::stop(413, $app->make('translator')->trans('error_request_too_large'));
        }
    }

    private static function stop(int $status, string $message): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        exit;
    }
}
