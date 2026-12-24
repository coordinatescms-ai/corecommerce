<?php

declare(strict_types=1);

/**
 * The entry point of every web request. What happens with a request is in src/Bootstrap (start with WebKernel).
 */

require_once __DIR__ . '/../config.php';

\App\Logging\LogBootstrap::register(STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');
\App\Http\ErrorPage::register(dirname(__DIR__) . '/src/lang', (bool) ($config['app']['debug'] ?? false));

$app = \CoreCommerce\Core\Application::getInstance();
$app->bootstrap($config);

\App\Bootstrap\WebKernel::handle($app);
