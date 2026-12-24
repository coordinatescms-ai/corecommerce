<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Security\CspPolicy;
use App\Update\UpdateNotice;
use App\View\Slots;
use CoreCommerce\Core\Application;
use Twig\Environment;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** The functions and filters the shop adds to the templates. */
final class TemplateFunctions
{
    public static function register(Application $app, Environment $twig): void
    {
        // {{ slot('name') }}: the piece of the page a module put there (empty without the module).
        $twig->addFunction(new TwigFunction(
            'slot',
            static fn (array $context, string $name): string => Slots::render($name, $context),
            ['needs_context' => true, 'is_safe' => ['html']]
        ));

        // {{ html|insert_slot('name') }}: puts slot('name') after the 1st, 2nd ... 8th paragraph of an article
        // (the renderer gets paragraph = N in its context).
        $twig->addFilter(new TwigFilter(
            'insert_slot',
            static fn (array $context, string $html, string $name, int $max = 8): string
                => Slots::insertAfterParagraphs($html, $name, $context, $max),
            ['needs_context' => true, 'is_safe' => ['html']]
        ));

        // {{ update_available() }} in the tabs of the settings: the newer version found by the last check (or null).
        $twig->addFunction(new TwigFunction(
            'update_available',
            static fn (): ?string => $app->make(UpdateNotice::class)->version()
        ));

        // {{ csp_nonce() }}: the nonce of this request for inline <script> and <style> (System → Security and SSL).
        $twig->addFunction(new TwigFunction('csp_nonce', static fn (): string => $app->make(CspPolicy::class)->nonce()));

        // {{ asset_url('/assets/css/tailwind.css') }}: the file of public/ with ?v=<time of change>,
        // so a browser loads a rebuilt file at once.
        $twig->addFunction(new TwigFunction('asset_url', static function (string $path): string {
            $file = PUBLIC_PATH . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);

            return $path . (is_file($file) ? '?v=' . filemtime($file) : '');
        }));
    }
}
