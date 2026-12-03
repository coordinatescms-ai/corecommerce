<?php

declare(strict_types=1);

namespace CoreCommerce\Core\View;

class TemplateEngine
{
    private TwigEngine $engine;

    public function __construct(TwigEngine $engine)
    {
        $this->engine = $engine;
    }

    public function render(string $template, array $data = []): string
    {
        return $this->engine->render($template, $data);
    }

    public function addGlobal(string $name, mixed $value): void
    {
        $this->engine->addGlobal($name, $value);
    }

    public function addFunction(string $name, callable $callback): void
    {
        $this->engine->addFunction($name, $callback);
    }

    public function addFilter(string $name, callable $callback): void
    {
        $this->engine->addFilter($name, $callback);
    }

    public function setTheme(string $theme): void
    {
        $this->engine->setTheme($theme);
    }

    public function getTheme(): string
    {
        return $this->engine->getTheme();
    }
}
