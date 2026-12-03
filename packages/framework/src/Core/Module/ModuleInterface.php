<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Module;

interface ModuleInterface
{
    public function getName(): string;

    public function getVersion(): string;

    public function getDescription(): string;

    public function getDependencies(): array;

    public function register(): void;

    public function boot(): void;
}
