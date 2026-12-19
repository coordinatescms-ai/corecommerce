# Themes

A theme controls how the storefront and the admin panel look. A theme contains templates (Twig), CSS and a `theme.json`. It never contains PHP.

Bundled themes: `default`, `modern` and `minimal`.

## Folder

```
themes/my-theme/
├── theme.json
└── views/
    ├── layout.twig
    ├── cart.twig
    ├── checkout.twig
    ├── _product_card.twig
    ├── content/
    └── admin/          Admin panel templates
```

Templates are Twig. Names starting with `_` are partials. Look at `themes/default/views` for the full list of templates a theme can override.

## theme.json

```json
{
    "name": "My theme",
    "version": "1.0.0",
    "description": "Short description",
    "author": "Your name",
    "parent": null,
    "settings": [
        {"key": "primary_color", "type": "color", "label": "themes_option_primary_color", "hint": "themes_option_primary_color_hint", "default": "#2563eb"}
    ]
}
```

| Field | Rules |
|---|---|
| `name` | Required, up to 100 characters |
| `version` | Required, `major.minor.patch` (`1.0.0`, an optional suffix like `-beta.1` is allowed) |
| `description` | Up to 500 characters |
| `author` | Up to 100 characters |
| `parent` | Slug of a parent theme or `null`. Pattern `^[a-z0-9][a-z0-9-]{1,48}$` |
| `settings` | List of options the administrator can change (below) |

### Settings

Each option has a `key` (`^[a-z][a-z0-9_]{0,39}$`), a `type`, a `label` and `hint` (**translation keys**, not text), and a `default`.

| Type | Value |
|---|---|
| `text`, `textarea` | Text |
| `color` | `#rrggbb` |
| `number` | Number, with optional `min` and `max` |
| `url` | URL |
| `checkbox` | `true` or `false` |
| `select` | `options` map of value to translation key, 1 to 30 entries |

The values are available in every template as `theme_settings`:

```twig
{% if theme_settings.show_footer %}...{% endif %}
<style>:root { --primary: {{ theme_settings.primary_color }}; }</style>
```

Labels are translated, so add the label and hint keys to the core translation files `src/lang/<code>/messages.php` (see [Internationalization](i18n.md)). A theme cannot ship its own translation files yet (a theme archive may not contain PHP), so the settings of a theme installed from an archive show their keys until the keys exist in the core files. The bundled themes keep their keys there.

Limits of the settings screen: at most 30 settings per theme; the keys of `select` options must be strings that are not numbers (`col4`, not `4`); there is no image type, so an image is set as a `url` (the content security policy only loads images from your own site).

## Child themes

Set `"parent": "default"` and ship only the templates you change. A template is searched in this order:

1. The child theme.
2. Its (validated) parent themes.
3. The built-in fallback.

Updating the parent theme therefore keeps your changes.

## Global variables in templates

`admin`, `admin_menu`, `app`, `auth`, `blocks`, `cart_summary`, `compare`, `content_groups`, `csrf`, `currency`, `current_uri`, `flash`, `locale`, `store`, `store_notice`, `theme_preview`, `theme_settings`, `translator`, `units`, `wishlist`, `i18n`.

Use `{{ translator.trans('key') }}` for text and `{{ csrf.field()|raw }}` in forms that POST (see [Security](security.md)). Keep the slot calls of the default theme so plugins can add content (see [Hooks and slots](hooks-and-slots.md)).

## Styling with Tailwind CSS

The project uses Tailwind CSS 3.4 compiled in advance. Browsers load a built file, so no CDN and no inline script is needed, and the Content Security Policy stays strict.

```bash
npm install
npm run build:css
```

`tailwind.config.js` scans themes, modules, plugins, `src` and `public/assets/js`. After you use a new Tailwind class in a template, rebuild the CSS.

## Managing themes

In the admin panel, **Themes** lets the administrator upload a theme archive, preview it (only the administrator sees the preview), activate it, change its settings and delete it.

## Uploaded theme archives

An archive is a ZIP with one top-level folder named like the theme slug, containing `theme.json` and `views/layout.twig` (the layout is required). The installer accepts presentation files only:

- Allowed extensions: `json`, `twig`, `css`, `js`, `png`, `jpg`, `jpeg`, `gif`, `webp`, `ico`, `md`, `txt`, `woff`, `woff2`, `ttf` (plus `LICENSE`, `README`, `CHANGELOG`, `NOTICE`).
- PHP files, server configuration files, hidden files and path-traversal entries are never extracted.
- Limits: 20 MB archive, 50 MB unpacked, 3000 entries, directory depth 12.

Even so, install themes only from sources you trust: a template can still output script to your visitors.

## The Minimal theme

`minimal` is a light, modern storefront theme (a child of `default`). Everything below is changed in the admin panel, Themes, Minimal, with no code editing; the theme settings always win over the generic Appearance switches while the theme is active.

- Colours: primary colour, page background, text, header background and text, footer background.
- Look: font (Inter, Manrope, Plus Jakarta Sans, system, serif), content width, corner radius.
- Product grid: columns on a computer (2 to 5) and on a phone (1 or 2). The catalog never shows more than 4 columns next to the category list and 3 on a tablet.
- Header: optional background image with darkening, fixed header, top information bar, menu row, search field. The language menu is always in the main header.
- Product cards: description, wishlist and compare buttons and the discount badge can be switched off one by one.
- Home page: nine positions, each set to one block (banners, category carousel, sales, featured, new, bestsellers, popular categories, product lists, top block) or Hidden. This sets both the order and the visibility.
- The theme loads its CSS inline with the CSP nonce and does not need a Tailwind rebuild.

