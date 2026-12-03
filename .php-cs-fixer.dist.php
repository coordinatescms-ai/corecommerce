<?php

declare(strict_types=1);

// Check PSR-12:  php-cs-fixer fix --dry-run --diff
// Fix:           php-cs-fixer fix
// strict_types is deliberately not forced here: scripts/strict_types_audit.php checks it separately.
$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/plugins', __DIR__ . '/modules', __DIR__ . '/packages/framework/src'])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules(['@PSR12' => true])
    ->setRiskyAllowed(false)
    ->setFinder($finder);
