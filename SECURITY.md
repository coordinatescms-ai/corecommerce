# Security Policy

## Supported versions

Security fixes are released for the latest 1.x version. Please update to the latest release before reporting a problem.

## Reporting a vulnerability

Please do **not** open a public issue for a security problem.

Report it privately:

- through the "Report a vulnerability" button on the **Security** tab of the [GitHub repository](https://github.com/coordinatescms-ai/corecommerce/security/advisories/new) (private security advisory), or
- through the contact form at https://corecommerce.website

Include the affected version, what you did, what you expected and what happened, and, if possible, a minimal way to reproduce the problem.

You can expect an answer within 7 days. We will tell you when the problem is confirmed, prepare a fix, release it, and credit you in the release notes if you wish.

## Hardening checklist for a production installation

- Use `APP_ENV=production` and `APP_DEBUG=false`.
- Generate a unique `APP_KEY` with `php bin/console key:generate` and keep it secret. Losing it makes encrypted settings unreadable.
- Point the web server document root to `public/`, never to the project root. The `.env` file, `storage/` and `vendor/` must not be reachable from the web.
- Serve the shop over HTTPS only.
- Keep PHP, the database and the shop itself up to date.
- Never commit `.env`, private keys or API secrets.
