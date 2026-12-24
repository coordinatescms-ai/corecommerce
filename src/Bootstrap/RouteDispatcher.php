<?php

declare(strict_types=1);

namespace App\Bootstrap;

use CoreCommerce\Core\Application;
use CoreCommerce\Core\RouteLoader;

/** Runs the middleware of a matched route and then its handler (a callable or "Class@method"). */
final class RouteDispatcher
{
    /** @param array{handler: callable|string, middleware: array<int, mixed>, params: array<string, string>} $route */
    public static function dispatch(Application $app, array $route): void
    {
        try {
            RouteLoader::runMiddleware($route['middleware'], $route);
        } catch (\RuntimeException $e) {
            error_log($e->getMessage());
            self::fail('Server configuration error');
        }

        $handler = $route['handler'];
        $params = array_values($route['params']);

        if (is_callable($handler)) {
            call_user_func_array($handler, $params);

            return;
        }

        [$class, $method] = array_pad(explode('@', $handler, 2), 2, '');

        if (!class_exists($class)) {
            self::fail('Controller not found: ' . $class);
        }

        $controller = $app->make($class);

        if (!method_exists($controller, $method)) {
            self::fail('Method not found: ' . $method);
        }

        call_user_func_array([$controller, $method], $params);
    }

    private static function fail(string $message): never
    {
        http_response_code(500);
        echo htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        exit;
    }
}
