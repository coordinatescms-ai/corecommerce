# Command line

`bin/console` is the console of the shop. It runs only from the command line (not from the web). Run it from the project root:

```
php bin/console <command> [options]
```

| Command | Purpose |
|---|---|
| `key:generate [--force] [--file=path]` | Writes a new random `APP_KEY` into `.env`. Needs no database. Without `--force` it refuses to replace an existing key, because a new key makes saved secrets unreadable. |
| `migrate` | Runs the database migrations that are not done yet |
| `migrate:status` | Lists migrations and whether each is done |
| `queue:work [--limit=50]` | Runs due background jobs |
| `delivery:sync` | Refreshes cached carrier directories |
| `delivery:track [--limit=100]` | Asks carriers about waybills that are not final |
| `cart:prune [--days=90]` | Deletes saved carts nobody touched for that many days |
| `orders:cancel-unpaid [--hours=48] [--limit=100]` | Cancels orders that wait for an online payment too long |
| `update:status`, `update:check`, `update:prepare`, `update:install`, `update:finish`, `update:rollback` | The framework update from the command line (see [Updates](updates.md)) |

The task commands run the same classes as the cron scheduler, so the console and the scheduler never disagree. An unknown command prints the list of available commands and exits with code 1. A failed task prints the error to the error output and exits with code 1.

Release tooling for maintainers is separate: `bin/release keygen` and `bin/release build` (see [Updates](updates.md)).
