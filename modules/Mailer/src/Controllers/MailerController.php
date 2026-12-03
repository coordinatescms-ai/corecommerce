<?php

declare(strict_types=1);

namespace Modules\Mailer\Controllers;

use Modules\Mailer\MailLocales;
use App\Mail\MailConfig;
use App\Mail\MailTemplateCatalog;
use App\Services\MailSettingsService;
use App\Services\Mailer;
use App\Services\UserService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;
use Modules\Mailer\MailQueue;
use Modules\Mailer\MailTemplates;
use Modules\Mailer\MailerSettings;
use Modules\Mailer\Marketing\MarketingSettings;
use Modules\Mailer\Controllers\CampaignController;
use Modules\Mailer\Marketing\Subscribers;
use CoreCommerce\Core\Http\Session;

/** Admin page of the Mailer module: driver, SMTP fields, test letter. */
class MailerController extends BaseController
{
    public function index()
    {
        $this->page($this->mail()->formValues() + ['driver' => $this->settings()->driver(), 'queue' => $this->settings()->queueEnabled()]);
    }

    public function save()
    {
        $result = $this->settings()->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'mailer_saved');
        $this->redirect('/admin/mailer');
    }

    public function test()
    {
        $to = strtolower(trim($this->request()->post->string('test_to')));
        $error = UserService::emailError($to);

        if ($error !== null) {
            http_response_code(422);
            $this->page($this->mail()->formValues() + ['driver' => $this->settings()->driver(), 'queue' => $this->settings()->queueEnabled(), 'test_to' => $to], ['test_to' => $error]);

            return;
        }

        Session::start();

        $now = time();

        if ($now - (int) ($_SESSION['mailer_test_at'] ?? 0) < 5) {
            $_SESSION['mailer_test_result'] = ['ok' => false, 'message' => 'error_mail_test_wait', 'params' => []];
            $this->redirect('/admin/mailer#mailer-test');
        }

        $_SESSION['mailer_test_at'] = $now;
        $this->mail()->saveTest($to, false);
        $translator = $this->make('translator');
        $result = $this->make(Mailer::class)->send(
            $to,
            $translator->trans('mail_test_subject'),
            $translator->trans('mail_test_body', ['store' => (string) $this->make(\App\Support\StoreInfo::class)->getName(), 'time' => date('Y-m-d H:i:s')]),
            null,
            null,
            true,
            MailTemplateCatalog::TEST,
            ['store' => (string) $this->make(\App\Support\StoreInfo::class)->getName(), 'time' => date('Y-m-d H:i:s')]
        );
        $source = $translator->trans('mail_source_' . ($result['source'] ?? 'env'));
        $known = !$result['ok'] && (str_starts_with((string) $result['error'], 'error_mail_') || str_starts_with((string) $result['error'], 'mailer_error_'));
        $_SESSION['mailer_test_result'] = $result['ok']
            ? ['ok' => true, 'message' => 'mail_test_ok', 'params' => ['email' => $to, 'source' => $source, 'via' => (string) $result['via']]]
            : ['ok' => false, 'message' => $known ? (string) $result['error'] : 'mail_test_failed', 'params' => ['error' => $known ? '' : (string) $result['error'], 'source' => $source, 'via' => (string) $result['via']]];

        $this->redirect('/admin/mailer#mailer-test');
    }

    public function retry($id)
    {
        $ok = ctype_digit((string) $id) && $this->queue()->retry((int) $id);
        Flash::add($ok ? 'success' : 'error', $ok ? 'mailer_retry_done' : 'mailer_retry_impossible');
        $this->redirect($this->listUrl());
    }

    public function delete($id)
    {
        if (ctype_digit((string) $id)) {
            $this->queue()->delete((int) $id);
        }

        Flash::add('success', 'mailer_deleted');
        $this->redirect($this->listUrl());
    }

    public function saveTemplate($code)
    {
        $code = (string) $code;

        if (!isset(MailTemplateCatalog::all()[$code])) {
            $this->notFound();
        }

        $locales = $this->locales();
        $subjects = $this->request()->post->array('subject');
        $bodies = $this->request()->post->array('body');
        $result = $this->templates()->save($code, $subjects, $bodies, $this->defaults($code, $locales), $locales);

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($this->mail()->formValues() + ['driver' => $this->settings()->driver(), 'queue' => $this->settings()->queueEnabled()], [], [], ['open' => $code, 'errors' => $result['errors'], 'subjects' => $subjects, 'bodies' => $bodies, 'enabled' => $this->request()->post->string('enabled') === '1']);

            return;
        }

        if (MailTemplateCatalog::all()[$code]['toggle']) {
            $this->settings()->setSendEnabled($code, $this->request()->post->string('enabled') === '1');
        }

        Flash::add('success', 'mailer_tpl_saved');
        $this->redirect('/admin/mailer?open=' . rawurlencode($code) . '#mailer-templates');
    }

    public function resetTemplate($code)
    {
        if (isset(MailTemplateCatalog::all()[(string) $code])) {
            $this->templates()->reset((string) $code);
            Flash::add('success', 'mailer_tpl_reset_done');
        }

        $this->redirect('/admin/mailer?open=' . rawurlencode((string) $code) . '#mailer-templates');
    }

    /** @return list<string> */
    private function locales(): array
    {
        return $this->make(MailLocales::class)->shop();
    }

    /** @return array<string,string> language => the language a marketing letter goes out in instead (only for languages without the standard marketing texts) */
    private function localeNotes(): array
    {
        $mail = $this->make(MailLocales::class);
        $notes = [];

        foreach ($mail->shop() as $locale) {
            if (!$mail->hasTexts($locale, MailLocales::NEWSLETTER_KEYS) || !$mail->moduleHas($locale)) {
                $notes[$locale] = $mail->pick(null, MailLocales::NEWSLETTER_KEYS);
            }
        }

        return $notes;
    }

    /** @return array<string,array{subject:string,body:string}> the default text of the core in each language (with the :values in it) */
    private function defaults(string $code, array $locales): array
    {
        $translator = $this->make('translator');
        $keys = MailTemplateCatalog::all()[$code];
        $mail = $this->make(MailLocales::class);
        $defaults = [];

        foreach ($locales as $locale) {
            // a language without the standard text shows the text of the language the letter would go out in (never a raw key)
            $from = $mail->hasTexts($locale, $mail->keysFor($code)) ? $locale : $mail->pick(null, $mail->keysFor($code));
            $defaults[$locale] = ['subject' => $translator->trans($keys['subject'], [], $from), 'body' => $translator->trans($keys['body'], [], $from)];
        }

        return $defaults;
    }

    /** What the "Letter texts" block shows. $form = the rejected input of one kind (to show it again with its errors). */
    private function templateBlocks(array $form): array
    {
        $locales = $this->locales();
        $mail = $this->make(MailLocales::class);
        $blocks = [];

        foreach (MailTemplateCatalog::all() as $code => $meta) {
            $saved = $this->templates()->saved($code);
            $defaults = $this->defaults($code, $locales);
            $rows = [];

            foreach ($locales as $locale) {
                $isForm = ($form['open'] ?? '') === $code;
                $rows[] = [
                    'locale' => $locale,
                    'custom' => isset($saved[$locale]),
                    // no standard text of this kind in this language and no own text saved: the letter goes out in $fallback
                    'fallback' => !isset($saved[$locale]) && !$mail->hasTexts($locale, $mail->keysFor($code)) ? $mail->pick(null, $mail->keysFor($code)) : null,
                    'subject' => $isForm && is_string($form['subjects'][$locale] ?? null) ? $form['subjects'][$locale] : ($saved[$locale]['subject'] ?? $defaults[$locale]['subject']),
                    'body' => $isForm && is_string($form['bodies'][$locale] ?? null) ? $form['bodies'][$locale] : ($saved[$locale]['body'] ?? $defaults[$locale]['body']),
                    'subject_error' => $isForm ? ($form['errors']['subject.' . $locale] ?? null) : null,
                    'body_error' => $isForm ? ($form['errors']['body.' . $locale] ?? null) : null,
                ];
            }

            $blocks[] = ['code' => $code, 'vars' => $meta['vars'], 'required' => $meta['required'], 'rows' => $rows, 'toggle' => $meta['toggle'], 'enabled' => $meta['toggle'] && (($form['open'] ?? '') === $code ? (bool) ($form['enabled'] ?? false) : $this->settings()->sendEnabled($code)), 'any_custom' => $saved !== [], 'open' => ($form['open'] ?? ($this->request()->query->get('open', ''))) === $code];
        }

        return $blocks;
    }

    private function templates(): MailTemplates
    {
        return $this->make(MailTemplates::class);
    }

    /** Back to the journal with the same filter and page (only digits and known statuses are taken from the form). */
    private function listUrl(): string
    {
        $status = $this->request()->post->oneOf('status', MailQueue::STATUSES, '');
        $page = max(1, $this->request()->post->digits('page', 1, PHP_INT_MAX));

        return '/admin/mailer?' . http_build_query(array_filter(['status' => $status, 'page' => $page > 1 ? $page : null])) . '#mailer-queue';
    }

    private function page(array $values, array $errors = [], array $params = [], array $templateForm = []): void
    {
        Session::start();

        $result = $_SESSION['mailer_test_result'] ?? null;
        unset($_SESSION['mailer_test_result']);
        $translator = $this->make('translator');
        $form = $this->mail()->formValues();

        $this->view('@mailer/index.twig', [
            'user' => Auth::user(),
            'template_blocks' => $this->templateBlocks($templateForm),
            'subject_max' => MailTemplates::SUBJECT_MAX,
            'body_max' => MailTemplates::BODY_MAX,
            'counts' => $this->queue()->counts(),
            'journal' => $this->queue()->page($this->request()->query->nullableString('status'), $this->request()->query->digits('page', 1, PHP_INT_MAX)),
            'status_filter' => $this->request()->query->oneOf('status', MailQueue::STATUSES, ''),
            'statuses' => MailQueue::STATUSES,
            'v' => $values + ['test_to' => $form['test_to']],
            'errors' => $errors,
            'params' => $params,
            'result' => is_array($result) ? $result : null,
            'drivers' => array_map(fn (string $d): array => ['value' => $d, 'label' => $translator->trans('mailer_driver_' . $d)], MailerSettings::DRIVERS),
            'encryptions' => array_map(fn (string $k): array => ['value' => $k, 'label' => $translator->trans('mail_encryption_' . $k)], MailConfig::ENCRYPTIONS),
            'max' => ['host' => MailSettingsService::HOST_MAX, 'username' => MailSettingsService::USERNAME_MAX, 'password' => MailSettingsService::PASSWORD_MAX, 'email' => MailSettingsService::EMAIL_MAX, 'name' => MailSettingsService::NAME_MAX],
            'password_unreadable' => $this->mail()->passwordUnreadable(),
            'has_api_key' => $this->settings()->hasApiKey(),
            'api_drivers' => MailerSettings::API_DRIVERS,
            'in_use' => $this->settings()->active(),
            'mk' => $this->marketing(),
        ]);
    }

    /** What the "Marketing mailings" window shows (only the part for the tab that is open is read in full). */
    private function marketing(): array
    {
        $subscribers = $this->make(Subscribers::class);
        $marketing = $this->make(MarketingSettings::class);
        $tab = $this->request()->query->oneOf('mk', ['subscribers', 'campaigns', 'settings'], '');
        $status = $this->request()->query->oneOf('ms', Subscribers::STATUSES, '');
        $search = mb_substr(trim($this->request()->query->string('mq')), 0, 100);

        return [
            'tab' => $tab, 'status' => $status, 'search' => $search, 'statuses' => Subscribers::STATUSES,
            'counts' => $subscribers->counts(), 'crm_left' => $subscribers->crmCandidateCount(), 'batch' => Subscribers::BATCH,
            'list' => $subscribers->page($search, $status, $this->request()->query->digits('mp', 1, PHP_INT_MAX)),
            'campaigns' => $this->campaignRows($tab === 'campaigns'), 'form' => $tab === 'campaigns' ? $this->campaignForm() : null,
            'locales' => $this->locales(), 'locale_notes' => $this->localeNotes(), 'per_minute' => $marketing->perMinute(), 'per_day' => $marketing->perDay(),
            'wh' => $this->webhookInfo($marketing),
            'ts' => $this->turnstileInfo(),
            'bg' => $this->make(\Modules\Mailer\Marketing\BackgroundWork::class)->status(),
            'optin' => $marketing->doubleOptIn(), 'forms' => array_combine(MarketingSettings::FORMS, array_map(fn (string $f): bool => $marketing->formEnabled($f), MarketingSettings::FORMS)),
        ];
    }

    /** @return array{base:string,secret:string,has_key:bool} */
    /** @return array{on: bool, site: string, has_secret: bool, active: bool} */
    private function turnstileInfo(): array
    {
        $t = $this->make(\Modules\Mailer\Marketing\Turnstile::class);

        return ['on' => $t->switchedOn(), 'site' => $t->siteKey(), 'has_secret' => $t->hasSecret(), 'active' => $t->enabled()];
    }

    private function webhookInfo(MarketingSettings $marketing): array
    {
        return ['base' => rtrim((string) $this->make('app')->getConfig('app.url'), '/') . '/newsletter/webhook/', 'secret' => $marketing->webhookSecret(), 'has_key' => $marketing->sendgridKey() !== ''];
    }

    /** @return list<array<string,mixed>> */
    private function campaignRows(bool $needed): array
    {
        if (!$needed) {
            return [];
        }

        $campaigns = $this->make(\Modules\Mailer\Marketing\Campaigns::class);

        return array_map(function (array $c) use ($campaigns): array {
            $c['scheduled_local'] = \Modules\Mailer\Marketing\Campaigns::toLocal($c['scheduled_at']);
            $c['audience'] = $c['status'] === 'draft' ? $campaigns->audience((string) $c['locale']) : (int) $c['total'];

            return $c;
        }, $campaigns->all());
    }

    /** The rejected input of a campaign form (kept in the session by CampaignController) shown again with its errors. */
    private function campaignForm(): ?array
    {
        $form = $_SESSION[CampaignController::SESSION_KEY] ?? null;
        unset($_SESSION[CampaignController::SESSION_KEY]);

        return is_array($form) ? $form : null;
    }

    private function queue(): MailQueue
    {
        return $this->make(MailQueue::class);
    }

    private function mail(): MailSettingsService
    {
        return $this->make(MailSettingsService::class);
    }

    private function settings(): MailerSettings
    {
        return $this->make(MailerSettings::class);
    }
}
