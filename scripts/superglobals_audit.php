<?php

declare(strict_types=1);

// Fails (exit 1) if $_GET / $_POST / $_FILES are read directly outside the allowed places.
// Input must come from CoreCommerce\Core\Http\Request (controllers: $this->request()).
// Usage: php scripts/superglobals_audit.php
$root = dirname(__DIR__);
$allowed = [
    'packages/framework/src/Core/Http/Request.php',
    'vendor/corecommerce/framework/src/Core/Http/Request.php',
    'packages/framework/src/Core/Security/CsrfProtection.php',
    'vendor/corecommerce/framework/src/Core/Security/CsrfProtection.php',
];
$files = 0;
$bad = [];

foreach (['src', 'plugins', 'modules', 'packages/framework/src', 'public'] as $dir) {
    if (!is_dir($root . '/' . $dir)) {
        continue;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!str_ends_with((string) $file, '.php')) {
            continue;
        }

        $rel = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));

        if (in_array($rel, $allowed, true)) {
            continue;
        }

        $files++;

        foreach (PhpToken::tokenize((string) file_get_contents((string) $file)) as $token) {
            if ($token->is(T_VARIABLE) && in_array($token->text, ['$_GET', '$_POST', '$_FILES'], true)) {
                $bad[] = $rel . ':' . $token->line . ' ' . $token->text;
            }
        }
    }
}

foreach ($bad as $line) {
    echo $line, "\n";
}

echo $bad === [] ? "OK: no direct \$_GET/\$_POST/\$_FILES in $files files\n" : count($bad) . " direct uses found\n";
exit($bad === [] ? 0 : 1);
