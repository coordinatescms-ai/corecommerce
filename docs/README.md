# CoreCommerce documentation

- [Installation](installation.md): requirements, database, web server, first start, troubleshooting
- [Configuration](configuration.md): every `.env` setting
- [Architecture](architecture.md): framework and application, one request step by step, layers, extension points
- [Updates](updates.md): how signed updates work and how to publish one
- [Product import and export (CSV)](product-import.md): columns, photos, attributes, options, updating prices and stock
- [Profit report](profit.md): purchase cost, what is counted, expenses, currency

### Development

- [ORM and transactions](orm.md): models, query builder, column whitelist, nested transactions
- [Routing](routing.md): routes, parameters, groups, middleware, route loading
- [Hooks and slots](hooks-and-slots.md): changing behaviour and adding HTML without editing the core
- [Internationalization](i18n.md): translation files, languages, plurals, adding a language
- [Themes](themes.md): theme.json, settings, child themes, Tailwind, theme archives
- [Rules engine](rules-engine.md): checkout rules and the generic rules library

### Extending

- [Plugin development](plugins.md): manifest, capabilities, migrations, payment and delivery plugins
- [Modules](modules.md): building blocks that know the core

### Operations

- [Security](security.md): sign-in, CSRF, Content Security Policy, secrets, production checklist
- [Mail](mail.md): transports, the Mailer module, adding a transport
- [Cron and queue](cron-and-queue.md): scheduled tasks and background jobs
- [Command line](cli.md): `bin/console` commands
- [Testing](testing.md): running tests, writing tests, CI

The project overview and quick start are in the [main README](../README.md).
