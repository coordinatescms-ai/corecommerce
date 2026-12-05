# Hooks and slots

Two mechanisms let plugins and modules change the shop without editing the core.

- **Hooks** change behaviour (data and events).
- **Slots** add pieces of HTML to places in a theme.

## Hooks

`HookService` is a container service. Get it from the container or inject it.

```php
use CoreCommerce\Core\Hooks\HookService;

$hooks->add('checkout.order_created', function (int $orderId /* ... */) { /* ... */ }, 10);
```

| Method | Purpose |
|---|---|
| `add($name, $callback, $priority = 10)` | Register a listener. Lower priority runs first. |
| `do($name, ...$args)` | Run an **action**: every listener is called, return values are ignored. |
| `apply($name, $value, ...$args)` | Run a **filter**: each listener receives the value and returns the new one. |
| `filter(...)` | Alias of `apply`. |
| `has($name)` | Whether a name has listeners. |
| `remove($name, $callback)` | Remove one listener. |
| `clear($name = null)` | Remove listeners of one name, or all. |

A filter listener must return the value, even if unchanged.

### Hooks used by the core checkout

| Hook | Type | Arguments | Notes |
|---|---|---|---|
| `checkout.pricing` | filter | `Outcome $outcome`, `array $context` | May return a changed `Outcome` (extra discount or fee lines). The context has `subtotal`, `quantity`, `country`, `logged_in`, `items`, and the caller's `channel` (`storefront` or `admin`) and `order_id`. If a listener throws, the error is logged and the unchanged outcome is used. A listener that returns something other than an `Outcome` is ignored. Used by plugins such as promo codes and tax providers. |
| `checkout.order_created` | action | order id, `Outcome`, user id or `null`, e-mail | Runs after the order is saved. Only a thrown `CheckoutRejected` stops the order. Other failures are logged and do not stop checkout. |

Plugins may define their own hook names. Use a prefix with the plugin slug (`myplugin.something`) to avoid clashes.

Rules for listeners:

- Keep them fast. They run in the customer's request.
- Do not assume a hook exists in every installation: check `has()` before relying on a result.
- Never trust the arguments blindly. Validate input from the request.

## Slots

A slot is a named place in a theme template:

```twig
{{ slot('product_buy_after', {product_id: product.id}) }}
```

A module registers a renderer, a function that receives the context array and returns HTML:

```php
use App\View\Slots;

Slots::add('product_buy_after', function (array $context): string {
    return '<p>' . htmlspecialchars((string) $context['product_id'], ENT_QUOTES, 'UTF-8') . '</p>';
});
```

Several renderers may use one slot; their output is joined in registration order. If a renderer throws, the error is logged and that renderer is skipped, so the page still renders.

The renderer is responsible for escaping its output. Take texts from translation files, never hard-code them.

`Slots::insertAfterParagraphs($html, 'content_inline', $context, $max)` puts a slot after paragraph 1, 2, ... of an article text. In templates this is the `insert_slot` filter: `{{ safe_content|insert_slot('content_inline')|raw }}`.

### Slot names in themes

| Area | Slots |
|---|---|
| Layout | `head`, `page_top`, `content_top`, `content_bottom`, `footer_top`, `footer`, `page_bottom` |
| Catalog | `sidebar_top`, `sidebar_bottom` |
| Product page | `product_buy_after` |
| Cart and checkout | `cart_summary`, `checkout_before_form`, `checkout_consent`, `checkout_tax_provider` |
| Registration | `register_consent` |
| Articles | `content_inline` |
| Admin | `admin_user_after`, `integrations_blocks` |

A theme that wants to support plugins must keep these calls in its templates. Slot names are a public contract: do not rename them.
