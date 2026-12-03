<?php

namespace App\Admin\Controllers;

use App\Orders\OrderStatus;
use App\Services\UserAdminService;
use App\Services\UserService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/**
 * Users of the admin panel: the list and the "CRM of a user" page. Everything that changes data is a POST (CSRF-checked by the framework)
 * and the whole section is behind the "admin" middleware.
 */
class UsersController extends BaseController
{
    public const MAIL_SUBJECT_MAX = 150;
    public const MAIL_BODY_MAX = 5000;

    public function index()
    {
        $page = $this->request()->query->get('page', '1');

        $this->view('admin/users/index', [
            'user' => Auth::user(),
            'data' => $this->users()->list(
                ['q' => $this->request()->query->string('q'), 'role' => $this->request()->query->string('role')],
                is_string($page) && ctype_digit($page) && strlen($page) <= 6 ? max(1, (int) $page) : 1
            ),
            'roles' => UserAdminService::ROLES,
            'self' => Auth::id(),
        ]);
    }

    public function show($id)
    {
        $target = $this->findOrFail($id);

        $this->render($target, $this->valuesOf($target));
    }

    public function update($id)
    {
        $target = $this->findOrFail($id);
        $result = $this->users()->update((int) $target['id'], $this->request()->post->all(), (int) Auth::id());

        if (!$result['ok']) {
            http_response_code(422);
            $values = $result['values'];
            unset($values['password']);
            $this->render($target, $values + $this->valuesOf($target), $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_user_saved');
        $this->redirect('/admin/users/' . (int) $target['id']);
    }

    public function status($id)
    {
        $target = $this->findOrFail($id);
        $result = $this->users()->setStatus((int) $target['id'], $this->request()->post->string('blocked') === '1', $this->request()->post->string('marketing') === '1', (int) Auth::id());

        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_user_status_saved' : (string) $result['error']);
        $this->redirect('/admin/users/' . (int) $target['id']);
    }

    public function destroy($id)
    {
        $target = $this->findOrFail($id);
        $result = $this->users()->delete((int) $target['id'], (int) Auth::id());

        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_user_deleted' : (string) $result['error']);
        $this->redirect($result['ok'] ? '/admin/users' : '/admin/users/' . (int) $target['id']);
    }

    public function clearLog($id)
    {
        $target = $this->findOrFail($id);
        $this->users()->clearActivity((int) $target['id'], (int) Auth::id());

        Flash::add('success', 'flash_user_log_cleared');
        $this->redirect('/admin/users/' . (int) $target['id']);
    }

    /** The cart as it is now: the page asks for it every few seconds. */
    public function cart($id)
    {
        $target = $this->findOrFail($id);
        $cart = $this->users()->cart((int) $target['id']);
        $currency = $this->make(\App\Services\CurrencyService::class)->current();

        header('Cache-Control: no-store');
        $this->json([
            'version' => $cart['version'],
            'count' => $cart['count'],
            'total' => $currency->format($cart['total']),
            'lines' => array_map(fn (array $l): array => [
                'name' => $l['name'], 'sku' => $l['sku'], 'options' => $l['options'], 'quantity' => $l['quantity'], 'total' => $currency->format($l['total']),
            ], $cart['lines']),
        ]);
    }

    /** One personal e-mail to the user from the CRM card; the answer is shown inside the card (the flash messages carry no parameters). */
    public function email($id)
    {
        $target = $this->findOrFail($id);
        $subject = $this->oneLine($this->request()->post->get('subject', ''));
        $body = $this->text($this->request()->post->get('body', ''));
        $back = '/admin/users/' . (int) $target['id'] . '#u-email';
        $keep = ['subject' => $subject, 'body' => $body];

        $error = match (true) {
            $subject === '' => 'error_user_mail_subject',
            mb_strlen($subject) > self::MAIL_SUBJECT_MAX => 'error_user_mail_subject_long',
            $body === '' => 'error_user_mail_body',
            mb_strlen($body) > self::MAIL_BODY_MAX => 'error_user_mail_body_long',
            default => null,
        };

        $now = time();
        $last = (int) ($_SESSION['user_mail_at'] ?? 0);

        if ($error === null && $now - $last < 5) {
            $error = 'error_mail_test_wait';
        }

        if ($error !== null) {
            $_SESSION['user_mail'] = ['ok' => false, 'message' => $error, 'params' => ['error' => ''] , 'keep' => $keep];
            $this->redirect($back);
        }

        $_SESSION['user_mail_at'] = $now;
        $result = $this->make(\App\Services\Mailer::class)->send((string) $target['email'], $subject, $body);

        if ($result['ok']) {
            $this->users()->log((int) $target['id'], 'activity_email_sent', ['subject' => $subject], (int) Auth::id());
            $_SESSION['user_mail'] = ['ok' => true, 'message' => 'users_mail_sent', 'params' => ['email' => (string) $target['email']], 'keep' => []];
        } else {
            $known = str_starts_with((string) $result['error'], 'error_mail_');
            $_SESSION['user_mail'] = [
                'ok' => false,
                'message' => $known ? (string) $result['error'] : 'users_mail_failed',
                'params' => ['error' => $known ? '' : (string) $result['error']],
                'keep' => $keep,
            ];
        }

        $this->redirect($back);
    }

    /** The result of the last "send email" action, shown once. @return array<string,mixed>|null */
    private function takeMailResult(): ?array
    {
        $result = $_SESSION['user_mail'] ?? null;
        unset($_SESSION['user_mail']);

        return is_array($result) ? $result : null;
    }

    private function oneLine(mixed $value): string
    {
        return is_string($value) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '') : '';
    }

    private function text(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace("\r\n", "\n", $value)) ?? '');
    }

    // ---------------------------------------------------------------- inside

    /** @param array<string,mixed> $target @param array<string,string> $values @param array<string,string> $errors @param array<string,array<string,scalar>> $params */
    private function render(array $target, array $values, array $errors = [], array $params = []): void
    {
        $service = $this->users();
        $id = (int) $target['id'];
        $this->view('admin/users/show', [
            'user' => Auth::user(),
            'mail' => $this->takeMailResult(),
            'target' => $target,
            'v' => $values,
            'errors' => $errors,
            'params' => $params,
            'stats' => $service->stats($id),
            'orders' => $service->orders($id),
            'cart' => $service->cart($id),
            'wishlist' => $service->wishlist($id),
            'activity' => $service->activity($id),
            'badges' => $this->badges(),
            'is_self' => $id === Auth::id(),
            'roles' => UserAdminService::ROLES,
            'phone_placeholder' => (string) $this->make(\App\Support\StoreInfo::class)->getPhoneMask(),
            'limits' => [
                'name_min' => UserService::NAME_MIN, 'name_max' => UserService::NAME_MAX, 'email' => UserService::EMAIL_MAX,
                'phone' => UserAdminService::PHONE_MAX, 'address' => UserAdminService::ADDRESS_MAX, 'reason' => UserAdminService::REASON_MAX,
                'reason_min' => UserAdminService::REASON_MIN, 'password_min' => UserService::PASSWORD_MIN,
            ],
        ]);
    }

    /** @param array<string,mixed> $target @return array<string,string> */
    private function valuesOf(array $target): array
    {
        return ['name' => $target['name'], 'email' => $target['email'], 'phone' => $target['phone'], 'address' => $target['address'], 'role' => $target['role'], 'reason' => ''];
    }

    /** @return array<string,string> status => CSS classes */
    private function badges(): array
    {
        return array_combine(OrderStatus::ALL, array_map(fn (string $s): string => OrderStatus::badge($s), OrderStatus::ALL));
    }

    private function findOrFail(mixed $id): array
    {
        $id = (string) $id;
        $user = ctype_digit($id) && strlen($id) <= 18 ? $this->users()->find((int) $id) : null;

        if ($user === null) {
            $this->notFound();
        }

        return $user;
    }

    private function users(): UserAdminService
    {
        return $this->make(UserAdminService::class);
    }
}
