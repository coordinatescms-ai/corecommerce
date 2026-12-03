<?php

namespace App\View;

/**
 * Places in the templates where a module may put its own piece of the page ({{ slot('footer') }} in a theme template).
 * The core only names the place; without a module the place is empty. A renderer gets the Twig context of the template
 * and returns ready HTML (it must escape everything it prints). A renderer that fails is logged and skipped: the page still opens.
 *
 * Names in use: integrations_blocks (admin: Settings → Integrations, one block per integration plugin), checkout_tax_provider (admin: settings of a tax service under the tax form of Settings → Checkout), cart_summary (cart, in the summary card), checkout_before_form (checkout, above the form), admin_user_after (admin: under the card of a user; the context has 'target'), footer, checkout_consent, register_consent; in the layouts: head, page_top, content_top, content_bottom, footer_top, page_bottom; catalog pages: sidebar_top, sidebar_bottom; product page: product_buy_after (under the add-to-cart button); articles: content_inline (see insert_slot).
 */
final class Slots
{
    /** @var array<string,list<callable(array):string>> */
    private static array $renderers = [];

    public static function add(string $name, callable $renderer): void
    {
        self::$renderers[$name][] = $renderer;
    }

    public static function render(string $name, array $context = []): string
    {
        $html = '';

        foreach (self::$renderers[$name] ?? [] as $renderer) {
            try {
                $html .= (string) $renderer($context);
            } catch (\Throwable $e) {
                error_log("Slot {$name} failed: " . $e->getMessage());
            }
        }

        return $html;
    }

    /**
     * Puts the slot after paragraph 1, 2 ... $max of an HTML text ($html must already be safe: it is only split at "</p>").
     * A paragraph number the text does not reach gets nothing.
     */
    public static function insertAfterParagraphs(string $html, string $name, array $context = [], int $max = 8): string
    {
        if (!isset(self::$renderers[$name]) || stripos($html, '</p>') === false) {
            return $html;
        }

        $pieces = preg_split('#(</p>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $out = '';
        $count = 0;

        foreach ($pieces as $i => $piece) {
            $out .= $piece;

            if ($i % 2 === 1 && ++$count <= $max && isset($pieces[$i + 1]) && trim($pieces[$i + 1]) !== '') {
                $out .= self::render($name, ['paragraph' => $count] + $context);
            }
        }

        return $out;
    }
}
