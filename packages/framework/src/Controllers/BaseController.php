<?php

declare(strict_types=1);

namespace CoreCommerce\Controllers;

use CoreCommerce\Core\Container;

abstract class BaseController
{
    protected Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    protected function request(): \CoreCommerce\Core\Http\Request
    {
        return \CoreCommerce\Core\Http\Request::fromGlobals();
    }

    protected function make(string $abstract, array $parameters = []): mixed
    {
        return $this->container->make($abstract, $parameters);
    }

    protected function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    protected function redirect(string $url, int $status = 302): void
    {
        http_response_code($status);
        header("Location: {$url}");
        exit;
    }

    protected function back(): void
    {
        // Back to the page the visitor came from, but only ever to this site (see LocalUrl).
        $this->redirect(\CoreCommerce\Core\Http\LocalUrl::fromReferer($_SERVER['HTTP_REFERER'] ?? null));
    }

    protected function notFound(): void
    {
        http_response_code(404);
        $this->view('404');
        exit;
    }

    protected function view(string $template, array $data = []): void
    {
        $view = $this->make('view');
        echo $view->render($template, $data);
    }
}
