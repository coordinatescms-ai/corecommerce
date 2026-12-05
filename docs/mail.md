# Mail

The core sends mail through a **transport**. The core has one built-in transport, and a module can add more.

## Built-in transport

It uses PHPMailer with two modes:

| Mode | Behaviour |
|---|---|
| `smtp` | Sends through the SMTP server you configure. Encryption `none`, `tls` (port 587) or `ssl` (port 465). |
| `log` | Sends nothing. Every letter is written to `storage/logs/mail.log`. Use it in development. |

The first start uses `.env` values until mail is set up in the admin panel (the settings saved there win):

```env
MAIL_MAILER=log
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=user
MAIL_PASSWORD=secret
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=noreply@example.com
MAIL_FROM_NAME="My Shop"
# MAIL_CAFILE=/path/to/extra-ca-bundle.pem
```

Passwords saved in the admin panel are encrypted (see [Security](security.md)).

A transport never throws for a delivery problem. It returns a `MailResult` with the outcome, so a mail failure cannot break checkout. Recipient addresses are validated first.

## The Mailer module

`modules/Mailer` adds the transport `mailer` (see [Modules](modules.md)). When it is selected in the admin panel it provides:

- **Drivers:** `smtp`, `log`, and two HTTP API drivers, `brevo` and `sendgrid`. An API key is stored encrypted. Using an API avoids a blocked SMTP port on many hosts.
- **Optional queue:** the page does not wait for the mail server. The letter is stored and sent by a background job (see [Cron and queue](cron-and-queue.md)). With `QUEUE_DRIVER=sync` the job runs right after the response. The test letter is always sent at once.
- **Order letters:** letters about order status, each kind switched on separately (all are off until you enable them), with editable subjects and bodies per language.
- **Marketing mailings:** subscribers with double opt-in and unsubscribe links, a record of consent, campaigns sent in the background, and optional Cloudflare Turnstile protection of the subscription form.

Failed jobs are retried with a growing delay (see [Cron and queue](cron-and-queue.md)).

## Adding another transport

A module registers a class that implements `App\Mail\Contracts\MailTransportInterface`:

```php
use App\Mail\MailMessage;
use App\Mail\MailResult;
use App\Mail\MailTransportRegistry;
use App\Mail\Contracts\MailTransportInterface;

final class MyTransport implements MailTransportInterface
{
    public function send(MailMessage $message): MailResult
    {
        // call your provider; never throw for a delivery problem
    }
}

$app->make(MailTransportRegistry::class)->register('my_transport', fn () => new MyTransport());
```

The factory runs on first use. The active transport is chosen in the admin panel. For an HTTP API driver inside the Mailer module, implement `Modules\Mailer\Api\ApiDriverInterface` instead (see `BrevoDriver` and `SendGridDriver`).

## Texts

Letters use translation files and templates, not hard-coded text. When you add a letter, add its text for every language (see [Internationalization](i18n.md)).
