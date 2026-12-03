<?php

declare(strict_types=1);

namespace CoreCommerce\Core\View;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Extension\DebugExtension;

class TwigEngine
{
    private Environment $twig;
    private string $theme;
    private string $themesPath;
    private array $globalData = [];

    public function __construct(string $themesPath, string $theme, bool $cache = false, string $cachePath = null, bool $debug = false)
    {
        $this->themesPath = $themesPath;
        $this->theme = $theme;

        $loader = new FilesystemLoader($this->getThemePaths());
        $this->twig = new Environment($loader, [
            'cache' => $cache ? $cachePath : false,
            'debug' => $debug,
            'strict_variables' => $debug,
            'autoescape' => 'html',
        ]);

        if ($debug) {
            $this->twig->addExtension(new DebugExtension());
        }
    }

    private function getThemePaths(): array
    {
        $paths = [];

        $currentThemePath = $this->themesPath . DIRECTORY_SEPARATOR . $this->theme;
        if (is_dir($currentThemePath . DIRECTORY_SEPARATOR . 'views')) {
            $paths[] = $currentThemePath . DIRECTORY_SEPARATOR . 'views';
        }
        if (is_dir($currentThemePath)) {
            $paths[] = $currentThemePath;
        }

        $defaultViewsPath = $this->themesPath . DIRECTORY_SEPARATOR . 'default' . DIRECTORY_SEPARATOR . 'views';
        if (is_dir($defaultViewsPath)) {
            $paths[] = $defaultViewsPath;
        }
        $paths[] = $this->themesPath . DIRECTORY_SEPARATOR . 'default';

        return $paths;
    }

    public function render(string $template, array $data = []): string
    {
        if (pathinfo($template, PATHINFO_EXTENSION) === '') {
            $template .= '.twig';
        }
        $data = array_merge($this->globalData, $data);
        return $this->twig->render($template, $data);
    }

    public function addGlobal(string $name, mixed $value): void
    {
        $this->globalData[$name] = $value;
        $this->twig->addGlobal($name, $value);
    }

    public function addFunction(string $name, callable $callback): void
    {
        $function = new \Twig\TwigFunction($name, $callback);
        $this->twig->addFunction($function);
    }

    public function addFilter(string $name, callable $callback): void
    {
        $filter = new \Twig\TwigFilter($name, $callback);
        $this->twig->addFilter($filter);
    }

    public function setTheme(string $theme): void
    {
        $this->theme = $theme;
        $loader = new FilesystemLoader($this->getThemePaths());
        $this->twig->setLoader($loader);
    }

    public function getTheme(): string
    {
        return $this->theme;
    }

    public function getTwig(): Environment
    {
        return $this->twig;
    }
}
