# Cron and queue

Background work is done in two ways: **scheduled tasks** (cron) and **jobs** (queue). The operating system needs only one cron entry.

## One cron entry

The operating system runs a single file every minute:

```
* * * * * php /path/to/project/cron_manager.php
```

On Windows use Task Scheduler (repeat every minute): `php.exe "C:\path\to\project\cron_manager.php"`.

`cron_manager.php` reads the `cron_tasks` table and runs the tasks that are due. Schedules are managed in the admin panel, so you never edit the crontab again.

- Only one manager runs at a time (a database lock).
- Missed runs are not made up. A due task runs once and the next run is counted from now.
- Dates in the `cron_*` tables are in UTC. Schedules are read in the shop time zone.
- Each task has a timeout. A task that fails is logged and does not stop the others.

Without cron the shop works, but background jobs, unpaid-order cancellation, update checks and cleanups do not run.

## Built-in tasks

| Task | Does |
|---|---|
| `queue_work` | Runs due background jobs, then one slice of the long `background` queue (the photos of a CSV import) |
| `delivery_sync` | Refreshes carrier directories (once a day) |
| `delivery_track` | Asks carriers about waybills that are not final yet |
| `cart_prune` | Deletes saved carts nobody touched for a long time |
| `orders_cancel_unpaid` | Cancels orders that wait for an online payment too long |
| `stock_journal_prune` | Deletes stock journal records older than the period chosen on the journal page (off by default) |

You can also run them by hand with the console (see [Command line](cli.md)).

## Your own scheduled task

1. **A script:** put a `.php` file in `scripts/cron` (see `scripts/cron/example_params.php`) and add a task for it in the admin panel, with an optional JSON of parameters. Scripts read them with `\App\Cron\ScriptRunner::params()`. Only files from `scripts/cron` can be run.
2. **A class (plugin or module):** implement `App\Cron\CronTaskInterface` and register it in `boot()`:

```php
$app->make(\App\Cron\CronRegistry::class)->register(new MyTask());
```

The interface needs `code()`, `titleKey()`, `descriptionKey()` (translation keys), `defaultSchedule()` (a cron expression), `defaultTimeout()`, `script()` and `run(array $options): string`. The returned string is shown as the result of the run.

## Queue

A job is a small piece of work stored in the database: sending a letter, creating a waybill, a marketing mailing. The queue keeps slow work out of the customer's request.

Set the driver in `.env`:

| `QUEUE_DRIVER` | Behaviour |
|---|---|
| `sync` (default) | Jobs added during a request run right after the response is sent. No worker is needed. |
| `database` | Jobs wait until the `queue_work` task (cron) or `php bin/console queue:work` runs them. |

Add a job from code:

```php
use App\Support\Queue\DatabaseQueue;

$queue->push('myplugin.send_report', ['order_id' => 42], delaySeconds: 0);
```

and register a handler that implements `App\Support\Queue\JobHandlerInterface`:

```php
$app->make(\App\Support\Queue\JobRegistry::class)->register('myplugin.send_report', fn () => new SendReportJob());

final class SendReportJob implements JobHandlerInterface
{
    public function handle(array $payload): void { /* throw to retry */ }
}
```

Rules for handlers:

- **Be idempotent.** A job can run more than once (after a crash or a retry). Running it twice must not send two letters or create two waybills.
- Throw an exception to retry. The delay grows: 30 s, 2 min, 10 min, 30 min, 1 h, 3 h, 6 h, 12 h. After 8 attempts (the default) the job is marked failed.
- Implement `App\Support\Queue\UnrecoverableJobInterface` on the exception to fail at once, with no retries.
- Implement `FailureAwareInterface::failed($payload, $error)` on the handler to react when the job fails for good.
- Keep the payload small and put ids in it, not whole objects. Never put secrets in it.

Failures are written to the log with the job id and type.

### Long work: the `background` queue

Work that takes minutes, such as the photos of a CSV import, goes into the separate queue `background`. Only the `queue_work` task (or `php bin/console queue:work`) takes it, one slice per run, after the ordinary jobs. It never runs inside a web request, not even with `QUEUE_DRIVER=sync`. Without a working cron the import page loads the photos itself (see [Product import](product-import.md#photos-in-the-background)).
