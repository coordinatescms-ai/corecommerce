<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Plugin;

interface PluginInterface
{
    public function getName(): string;

    public function getVersion(): string;

    public function getDescription(): string;

    public function getAuthor(): string;

    public function activate(): void;

    public function deactivate(): void;

    public function boot(): void;
}
