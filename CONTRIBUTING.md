# Contributing

Thank you for your interest in CoreCommerce. This is a small project maintained by one person, so please read this page before you open an issue or a pull request.

## What to expect

Contributions are welcome, but they are reviewed on a best-effort basis. Changes are accepted selectively and there is no guarantee of a reply or of a time frame. A pull request can be declined even when it is good, for example when it does not fit the direction of the project (see `ROADMAP.md`) or adds more maintenance than value. This is nothing personal.

If you want to be sure that your work is useful, open an issue first and describe the idea. It costs a few minutes and can save you days.

## Reporting a bug or asking for a feature

Open an issue on GitHub. A good bug report says what you did, what you expected, what happened instead, and your PHP and MySQL versions. Do not include passwords, API keys or customer data.

**Security problems must not be posted in public issues.** Follow `SECURITY.md` and report them privately.

## Before you send a pull request

1. Keep it small: one idea per pull request. A big change is much easier to review when it is split.
2. Run the tests and make sure they pass:

   ```bash
   php tests/run_all.php
   ```

   Tests of plugins that are not installed are skipped, this is normal. If you fix a bug or add a feature, add a test for it in `tests/`.
3. Follow the rules of the code base:
   - PHP 8.1 or newer, PSR-12, and `declare(strict_types=1);` in every new file.
   - No literal text in PHP or Twig. Every text lives in the translation files `src/lang/<code>/messages.php`, and a new key must be added to all bundled languages.
   - No assumptions about a country: no fixed currency, address layout, phone format or tax name.
   - No heavy SQL in controllers: put it in a service or a repository.
   - Escape output and validate every form field on the server.
4. Change the core only when you must. Extra features belong in a plugin, a module or a theme, which updates never overwrite (see `docs/plugins.md`, `docs/modules.md` and `docs/themes.md`).
5. Add a line to `CHANGELOG.md` for changes that people will notice.

## Adding a language

A language is a folder, see `docs/i18n.md`. Send the files `src/lang/<code>/messages.php`, `src/lang/<code>/locale.php` and `src/Tax/data/regions.<code>.php`. Texts should be translated by a person who knows the language, not left as raw machine output.

## License

CoreCommerce is released under the MIT license (see `LICENSE`). By sending a contribution you agree that it is released under the same license.
