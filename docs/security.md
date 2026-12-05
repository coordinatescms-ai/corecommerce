# Security

This page describes what the shop does to protect itself and what you must do when you extend it. To report a vulnerability, see `SECURITY.md` in the repository root.

## Sign-in

- Passwords are stored with `password_hash()` (`PASSWORD_DEFAULT`) and checked with `password_verify()`. Plain passwords are never stored or logged.
- A successful sign-in regenerates the session id.
- "Remember me" uses a separate cookie (`remember_me`, 30 days). The server stores only a token that can be revoked, and sign-out revokes it.
- Password guessing is limited by `LoginThrottle`: 5 attempts per e-mail and address, and 30 failed attempts per address, in a 15 minute window. The attempt is recorded before the password is checked, so parallel requests cannot exceed the limit. Only SHA-256 hashes of the e-mail and address are stored.
- Every sign-in result (`success`, `failed`, `blocked`, `throttled`) is recorded, and the login monitoring block of the System page in the admin panel summarizes the recent period as `ok`, `notice`, `warning` or `danger`.

## Sessions

Session cookies are `HttpOnly`, `SameSite=Lax`, and `Secure` when the connection is HTTPS. Strict mode is on, so the server never accepts a session id it did not create. A session starts only when it is needed, so ordinary catalog pages send no cookie and stay cacheable.

## Admin access

The `admin` middleware (see [Routing](routing.md)) lets only signed-in users with the `admin` role pass. Everyone else is redirected to sign in, or gets `403`. Put **every** admin route in a group with this middleware:

```php
RouteLoader::group(['prefix' => '/admin/my-plugin', 'middleware' => ['admin']], function () { /* ... */ });
```

`AdminGuard` is the framework class behind it: `check()`, `allow()`, `deny()`, `hasPermission()`.

## CSRF

Every request that is not `GET`, `HEAD`, `OPTIONS` or `TRACE` must carry the session token, in the form field `csrf_token` or the header `X-CSRF-Token`. This is checked before the controller runs. The token is compared with `hash_equals()`.

In a Twig form:

```twig
<form method="post">
    {{ csrf.field()|raw }}
    ...
</form>
```

For JavaScript requests use `{{ csrf.meta()|raw }}` in the page head and send the value in `X-CSRF-Token`.

A path can be exempted with `App\Http\CsrfExemptions::add($pattern)`. Do this only for webhooks, which must instead verify a signature, and for one-click links that contain a signed token.

## Output and input

- Twig escapes output by default. Do not use `|raw` on data from users.
- SQL uses bound parameters and column whitelists (see [ORM and transactions](orm.md)).
- Theme archives accept only presentation files, and plugin archives refuse unsafe paths and symbolic links (see [Themes](themes.md) and [Plugin development](plugins.md)).
- Validate and escape everything that comes from a visitor, including URLs you show as links.

## Content Security Policy and headers

Three headers are always sent: `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin` and `X-Frame-Options: SAMEORIGIN`. Over HTTPS the administrator can also switch on HTTPS redirect and HSTS (never sent for local hosts), and set the Content Security Policy to off, report-only or enforce.

The default policy is strict:

- scripts and styles come from the shop itself and from inline blocks that carry a per-request **nonce**; there is no `'unsafe-inline'` for scripts, so an injected script does not run;
- fonts may come from Google Fonts;
- forms can be sent only to the shop itself, frames cannot embed the shop on other sites, and `<object>` is blocked.

Inline script or style in your own template needs the nonce:

```twig
<script nonce="{{ csp_nonce() }}">...</script>
```

To allow an external origin (a payment page, an analytics script), call `CspPolicy::allow('script-src', 'https://example.com')` only while the feature is on. Payment gateways list their origins in `formOrigins()`.

## Secrets

- Settings that hold secrets (SMTP password, API keys of payments and carriers) are encrypted in the database with `SecretBox` (AES-256-GCM, key derived from `APP_KEY`).
- Generate the key once with `php bin/console key:generate`. **Back it up.** If you change it, saved secrets become unreadable and must be entered again.
- Keep `.env` outside the web root's reach: the web root is `public/`, so the file is never served.
- Log files mask passwords, tokens and keys (see [Configuration](configuration.md)).

## Behind a proxy or CDN

The visitor's address and the scheme are trusted from proxy headers only if you set `TRUST_PROXY` and `TRUSTED_PROXIES` (see [Configuration](configuration.md)). Otherwise a visitor could fake his address and avoid the sign-in limit.

## Checklist for production

1. `APP_DEBUG=false`, `APP_ENV=production`.
2. HTTPS on, then HTTPS redirect and HSTS in the admin security settings.
3. The CSP mode is `enforce` (try report-only first).
4. A unique, backed-up `APP_KEY`.
5. Document root is `public/`.
6. Strong database password, and a database user that has no rights outside its own database.
7. File permissions: the web server user can write only where the shop needs to (`storage/`, `public/uploads/`, and the `themes/` and `plugins/` folders if you install from the admin panel). Everything else is read-only if you can arrange it.
8. Cron is running (see [Cron and queue](cron-and-queue.md)).
9. Only plugins and themes from trusted sources.
10. Updates are installed (see [Updates](updates.md)).
