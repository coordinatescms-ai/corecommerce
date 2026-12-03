<?php

declare(strict_types=1);

namespace Modules\Mailer\Controllers;

use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use Modules\Mailer\Marketing\MarketingSettings;
use Modules\Mailer\Marketing\Subscribers;
use Modules\Mailer\Marketing\SubscriptionJob;

/** Admin actions of the "Marketing mailings" window: settings, subscribers (delete, send the request again, CSV), reconfirmation of old consents. */
class MarketingController extends BaseController
{
    public function settings()
    {
        $settings = $this->make(MarketingSettings::class);
        $errors = $settings->saveLimits($this->request()->post->all());

        if ($errors !== []) {
            Flash::add('error', (string) reset($errors));   // nothing is saved when a limit is wrong
            $this->backTo('settings');
        }

        $settings->save($this->request()->post->all());
        Flash::add('success', 'newsletter_settings_saved');
        $this->backTo('settings');
    }

    public function delete($id)
    {
        if (ctype_digit((string) $id)) {
            $this->subscribers()->delete((int) $id);
        }

        Flash::add('success', 'newsletter_deleted');
        $this->backTo('subscribers');
    }

    public function resend($id)
    {
        $row = ctype_digit((string) $id) ? $this->subscribers()->find((int) $id) : null;

        if ($row !== null && $row['status'] === 'pending') {
            $this->make(SubscriptionJob::class)->queueConfirmation((int) $id);
            Flash::add('success', 'newsletter_resent');
        } else {
            Flash::add('error', 'newsletter_resend_impossible');
        }

        $this->backTo('subscribers');
    }

    /** Customers who agreed in the old way get a request to confirm (one portion per click; the button shows how many are left). */
    public function reconfirm()
    {
        $job = $this->make(SubscriptionJob::class);
        $added = 0;

        foreach ($this->subscribers()->crmCandidates(Subscribers::BATCH) as $candidate) {
            $id = $this->subscribers()->addForReconfirm($candidate['email'], $candidate['locale']);

            if ($id > 0) {
                $job->queueConfirmation($id);
                $added++;
            }
        }

        Flash::add($added > 0 ? 'success' : 'error', $added > 0 ? 'newsletter_reconfirm_done' : 'newsletter_reconfirm_none');
        $this->backTo('subscribers');
    }

    /** The button "Turn on background sending": adds / switches on the queue task in the scheduler of the admin panel. */
    public function worker()
    {
        $error = $this->make(\Modules\Mailer\Marketing\BackgroundWork::class)->enable();
        Flash::add($error === null ? 'success' : 'error', $error ?? 'newsletter_bg_enabled');
        $this->backTo('settings');
    }

    /** Makes (or replaces) the secret address for the webhooks of the mail services. The old address stops working at once. */
    public function webhookSecret()
    {
        $this->make(MarketingSettings::class)->newWebhookSecret();
        Flash::add('success', 'newsletter_wh_secret_created');
        $this->backTo('settings');
    }

    public function webhookKey()
    {
        $error = $this->make(MarketingSettings::class)->saveSendgridKey(mb_substr($this->request()->post->string('sendgrid_key'), 0, 1000));
        Flash::add($error === null ? 'success' : 'error', $error ?? 'newsletter_wh_key_saved');
        $this->backTo('settings');
    }

    public function turnstile()
    {
        $text = fn (string $k): string => mb_substr($this->request()->post->string($k), 0, 200);
        $error = $this->make(\Modules\Mailer\Marketing\Turnstile::class)->save($this->request()->post->string('ts_on') === '1', $text('ts_site'), $text('ts_secret'));
        Flash::add($error === null ? 'success' : 'error', $error ?? 'newsletter_ts_saved');
        $this->backTo('settings');
    }

    public function export()
    {
        $status = $this->query('ms');
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="subscribers-' . date('Ymd') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['email', 'locale', 'status', 'source', 'consent_ip', 'consent_at', 'confirmed_at', 'confirm_ip', 'unsubscribed_at', 'status_reason', 'status_at'], ',', '"', '\\');

        foreach ($this->subscribers()->export($this->query('mq'), $status) as $row) {
            // A cell that starts with = + - @ would be run as a formula by a spreadsheet program.
            fputcsv($out, array_map(fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v, array_values($row)), ',', '"', '\\');
        }

        fclose($out);
        exit;
    }

    private function query(string $key): string
    {
        $value = $this->request()->query->get($key, $this->request()->post->get($key, ''));

        return is_string($value) ? mb_substr($value, 0, 100) : '';
    }

    private function backTo(string $tab): void
    {
        $status = $this->query('ms');
        $page = ctype_digit($this->query('mp')) ? (int) $this->query('mp') : 1;
        $this->redirect('/admin/mailer?' . http_build_query(array_filter([
            'mk' => $tab, 'mq' => $this->query('mq'), 'ms' => in_array($status, Subscribers::STATUSES, true) ? $status : '', 'mp' => $page > 1 ? $page : null,
        ])) . '#mailer-marketing');
    }

    private function subscribers(): Subscribers
    {
        return $this->make(Subscribers::class);
    }
}
