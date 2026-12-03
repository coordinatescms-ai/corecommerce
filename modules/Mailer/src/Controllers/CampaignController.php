<?php

declare(strict_types=1);

namespace Modules\Mailer\Controllers;

use App\Services\UserService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use Modules\Mailer\Marketing\CampaignJob;
use Modules\Mailer\Marketing\Campaigns;
use CoreCommerce\Core\Http\Session;

/** Admin actions for marketing campaigns: save a draft, send a test, start, cancel, resume, delete. */
class CampaignController extends BaseController
{
    public const SESSION_KEY = 'mailer_campaign_form';

    public function save($id = null)
    {
        if ($id !== null && !ctype_digit((string) $id)) {
            $this->notFound();
        }

        $id = $id !== null ? (int) $id : null;
        $existing = $id !== null ? $this->campaigns()->find($id) : null;

        if ($id !== null && ($existing === null || $existing['status'] !== 'draft')) {
            Flash::add('error', 'newsletter_c_locked');
            $this->done();
        }

        $locales = $this->make(\Modules\Mailer\MailLocales::class)->shop();
        $check = $this->campaigns()->validate($this->request()->post->all(), $locales);
        $action = $this->request()->post->string('do', 'save');
        $testTo = strtolower(trim($this->request()->post->string('test_to')));
        $errors = $check['errors'];

        if ($action === 'test' && ($error = UserService::emailError($testTo)) !== null) {
            $errors['test_to'] = $error;
        }

        if ($errors !== []) {
            $this->stash(['id' => $id ?? 0, 'values' => $check['values'] + ['test_to' => $testTo], 'errors' => $errors]);
            $this->done();
        }

        $saved = $this->campaigns()->save($id, $check['values']);

        if ($action === 'test') {
            $result = $this->make(CampaignJob::class)->sendTest($check['values'], $testTo, (string) $this->make('translator')->getLocale());
            Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'newsletter_c_test_sent' : 'newsletter_c_test_failed');
        } elseif ($action === 'start') {
            $this->start($saved, (string) $check['values']['locale']);
        } else {
            Flash::add('success', 'newsletter_c_saved');
        }

        $this->done();
    }

    /** "Preview": the letter as a subscriber would see it, in a new tab. Shown under a strict policy: nothing in it can run a script. */
    public function preview()
    {
        $locales = $this->make(\Modules\Mailer\MailLocales::class)->shop();
        $check = $this->campaigns()->validate($this->request()->post->all(), $locales);
        $translator = $this->make('translator');
        header('Content-Type: text/html; charset=UTF-8');
        header("Content-Security-Policy: default-src 'none'; img-src http: https:; style-src 'unsafe-inline'; frame-ancestors 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        if ($check['errors'] !== []) {
            http_response_code(422);
            echo '<!doctype html><meta charset="utf-8"><body style="font-family:sans-serif;padding:24px"><ul>';

            foreach ($check['errors'] as $key) {
                echo '<li>' . htmlspecialchars($translator->trans($key), ENT_QUOTES, 'UTF-8') . '</li>';
            }

            echo '</ul></body>';
            exit;
        }

        $locale = $check['values']['locale'] !== '' ? $check['values']['locale'] : (string) $translator->getLocale();
        $letter = $this->make(CampaignJob::class)->render($check['values'], $locale, rtrim((string) $this->make('app')->getConfig('app.url'), '/') . '/newsletter/unsubscribe/' . str_repeat('x', 43));
        echo $letter['html'];
        exit;
    }

    public function cancel($id)
    {
        $ok = ctype_digit((string) $id) && $this->campaigns()->setStatus((int) $id, 'cancelled', ['scheduled', 'sending', 'paused']);
        Flash::add($ok ? 'success' : 'error', $ok ? 'newsletter_c_cancelled' : 'newsletter_c_locked');
        $this->done();
    }

    public function resume($id)
    {
        $ok = ctype_digit((string) $id) && $this->campaigns()->setStatus((int) $id, 'sending', ['paused']);

        if ($ok) {
            $this->make(CampaignJob::class)->schedule((int) $id);
        }

        Flash::add($ok ? 'success' : 'error', $ok ? 'newsletter_c_resumed' : 'newsletter_c_locked');
        $this->done();
    }

    public function delete($id)
    {
        if (ctype_digit((string) $id)) {
            $this->campaigns()->delete((int) $id);
        }

        Flash::add('success', 'newsletter_c_deleted');
        $this->done();
    }

    private function start(int $id, string $locale): void
    {
        $audience = $this->campaigns()->audience($locale);

        if ($audience < 1) {
            Flash::add('error', 'newsletter_c_no_audience');

            return;
        }

        $status = $this->campaigns()->start($id, $audience);

        if ($status === null) {
            Flash::add('error', 'newsletter_c_locked');

            return;
        }

        $row = $this->campaigns()->find($id);
        $this->make(CampaignJob::class)->schedule($id, $status === 'scheduled' ? (string) $row['scheduled_at'] : null);
        Flash::add('success', $status === 'scheduled' ? 'newsletter_c_scheduled' : 'newsletter_c_started');
    }

    private function stash(array $form): void
    {
        Session::start();

        $_SESSION[self::SESSION_KEY] = $form;
    }

    private function done(): never
    {
        $this->redirect('/admin/mailer?mk=campaigns#mailer-marketing');
        exit;
    }

    private function campaigns(): Campaigns
    {
        return $this->make(Campaigns::class);
    }
}
