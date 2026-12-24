# Routing

Routes are declared with the static `RouteLoader` class. Application routes are in `src/routes.php`. A request is matched in `src/Bootstrap/WebKernel.php`: it finds the route, `RouteDispatcher` runs the middleware and then calls the controller. A missing address that ends with a file extension (`/favicon.ico`, `/wp-login.php`) gets a short plain 404; other missing addresses get the `404` page of the theme.

## Declaring routes

```php
use CoreCommerce\Core\RouteLoader;

RouteLoader::get('/products/{slug}', 'App\Controllers\ProductController@show');
RouteLoader::post('/cart/add/{id}', 'App\Controllers\CartController@add');
RouteLoader::any('/webhook', 'App\Controllers\HookController@handle');

RouteLoader::get('/ping', fn () => print 'pong');   // a closure also works
```

Methods: `get`, `post`, `put`, `patch`, `delete`, `any`. The handler is `'Class@method'` or any callable. A third argument is an array of middleware.

Controllers are created through the container, so constructor dependencies are injected automatically.

## Parameters

- `{name}` matches one path segment.
- `{name*}` matches one or more segments (`/categories/{path*}` matches `/categories/men/shirts`).

Values are URL-decoded. A value that is not valid UTF-8 does not match. Parameters are passed to the handler **in the order they appear in the path** as positional arguments:

```php
RouteLoader::get('/orders/{id}', 'App\Controllers\ProfileController@order');

public function order(string $id): void { /* ... */ }
```

Cast the value yourself (`(int) $id`) and validate it.

## Groups, prefixes and middleware

```php
RouteLoader::group(['prefix' => '/admin', 'middleware' => ['admin']], function () {
    RouteLoader::get('/orders', 'App\Admin\Controllers\OrdersController@index');
});
```

Groups can be nested: prefixes are concatenated and middleware lists are merged.

Middleware are registered by name in the bootstrap with `RouteLoader::registerMiddleware($name, $callable)`. The core registers `auth` (signed-in user), `guest` (not signed in) and `admin` (administrator, see [Security](security.md)). A middleware receives the matched route array. If it returns `false`, the response is `403 Forbidden` and the request ends. A middleware may also redirect and `exit`.

Referring to a middleware name that is not registered gives a `500 Server configuration error` and is logged.

## Loading route files

Nobody has to `require` route files by hand:

- `RouteLoader::loadFromDirectory($dir)` scans a folder recursively and loads every file named `routes.php`. Modules and plugins are loaded this way.
- `RouteLoader::loadFromControllers($dir)` loads every PHP file under a controllers folder, so controllers can declare their own routes.

Both use `require_once`, so a file is loaded once. Paths are built from the project root, not relative to the current file.

## Other behaviour

- Route order matters: the first match wins. Put specific routes before generic ones.
- A method of `*` (`any`) matches every HTTP method.
- Unknown URLs render the theme's `404` template with status 404.
- POST requests are checked for a CSRF token before the controller runs (see [Security](security.md)).
- A POST body larger than `post_max_size` is answered with `413`.
- Maintenance mode answers `503` to visitors; administrators still see the site.
