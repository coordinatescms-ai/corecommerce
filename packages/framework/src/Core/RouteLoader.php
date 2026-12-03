<?php

declare(strict_types=1);

namespace CoreCommerce\Core;

class RouteLoader
{
    private static array $routes = [];
    private static array $middleware = [];
    private static array $groups = [];
    private static ?string $currentGroupPrefix = null;
    private static ?array $currentGroupMiddleware = null;

    public static function get(string $path, callable|string $handler, array $middleware = []): void
    {
        self::addRoute('GET', $path, $handler, $middleware);
    }

    public static function post(string $path, callable|string $handler, array $middleware = []): void
    {
        self::addRoute('POST', $path, $handler, $middleware);
    }

    public static function put(string $path, callable|string $handler, array $middleware = []): void
    {
        self::addRoute('PUT', $path, $handler, $middleware);
    }

    public static function patch(string $path, callable|string $handler, array $middleware = []): void
    {
        self::addRoute('PATCH', $path, $handler, $middleware);
    }

    public static function delete(string $path, callable|string $handler, array $middleware = []): void
    {
        self::addRoute('DELETE', $path, $handler, $middleware);
    }

    public static function any(string $path, callable|string $handler, array $middleware = []): void
    {
        self::addRoute('*', $path, $handler, $middleware);
    }

    public static function group(array $attributes, callable $callback): void
    {
        $previousPrefix = self::$currentGroupPrefix;
        $previousMiddleware = self::$currentGroupMiddleware;

        self::$currentGroupPrefix = ($previousPrefix ?? '') . ($attributes['prefix'] ?? '');
        self::$currentGroupMiddleware = array_merge(
            $previousMiddleware ?? [],
            $attributes['middleware'] ?? []
        );

        $callback();

        self::$currentGroupPrefix = $previousPrefix;
        self::$currentGroupMiddleware = $previousMiddleware;
    }

    public static function middleware(array $middleware): void
    {
        self::$currentGroupMiddleware = array_merge(
            self::$currentGroupMiddleware ?? [],
            $middleware
        );
    }

    public static function prefix(string $prefix): void
    {
        self::$currentGroupPrefix = (self::$currentGroupPrefix ?? '') . $prefix;
    }

    private static function addRoute(string $method, string $path, callable|string $handler, array $middleware): void
    {
        $fullPath = (self::$currentGroupPrefix ?? '') . $path;
        $fullMiddleware = array_merge(
            self::$currentGroupMiddleware ?? [],
            $middleware
        );

        self::$routes[] = [
            'method' => $method,
            'path' => $fullPath,
            'handler' => $handler,
            'middleware' => $fullMiddleware,
        ];
    }

    public static function loadFromControllers(string $controllersPath): void
    {
        if (!is_dir($controllersPath)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($controllersPath, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                require_once $file->getPathname();
            }
        }
    }

    public static function loadFromDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $filePath = $file->getPathname();
                $basename = $file->getBasename('.php');

                if ($basename === 'routes') {
                    require_once $filePath;
                }
            }
        }
    }

    public static function getRoutes(): array
    {
        return self::$routes;
    }

    public static function registerMiddleware(string $name, callable $middleware): void
    {
        self::$middleware[$name] = $middleware;
    }

    public static function getMiddleware(string $name): ?callable
    {
        return self::$middleware[$name] ?? null;
    }

    public static function runMiddleware(array $middleware, array $route = []): void
    {
        foreach ($middleware as $item) {
            if (is_string($item)) {
                $callable = self::$middleware[$item] ?? null;

                if ($callable === null) {
                    throw new \RuntimeException("Middleware '{$item}' is not registered");
                }
            } elseif (is_callable($item)) {
                $callable = $item;
            } else {
                throw new \RuntimeException('Invalid middleware definition');
            }

            if ($callable($route) === false) {
                http_response_code(403);
                echo 'Forbidden';
                exit;
            }
        }
    }

    public static function clear(): void
    {
        self::$routes = [];
        self::$middleware = [];
        self::$groups = [];
        self::$currentGroupPrefix = null;
        self::$currentGroupMiddleware = null;
    }

    public static function match(string $method, string $uri): ?array
    {
        $uri = (string) (parse_url($uri, PHP_URL_PATH) ?? $uri);

        foreach (self::$routes as $route) {
            if ($route['method'] !== '*' && $route['method'] !== $method) {
                continue;
            }

            $pattern = self::convertPathToRegex($route['path']);

            if (preg_match($pattern, $uri, $matches)) {
                $params = array_map(
                    'rawurldecode',
                    array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY)
                );

                foreach ($params as $value) {
                    if (!mb_check_encoding($value, 'UTF-8')) {
                        continue 2;
                    }
                }

                return [
                    'handler' => $route['handler'],
                    'middleware' => $route['middleware'],
                    'params' => $params,
                ];
            }
        }

        return null;
    }

    private static function convertPathToRegex(string $path): string
    {
        // {name*} matches one or more path segments ("a/b/c", an optional trailing slash is allowed).
        $pattern = preg_replace('/\{([a-zA-Z0-9_]+)\*\}/', '(?P<$1>[^/]+(?:/[^/]+)*/?)', $path);
        $pattern = (string) preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $pattern);
        $pattern = str_replace('/', '\/', $pattern);
        return '/^' . $pattern . '$/';
    }
}
