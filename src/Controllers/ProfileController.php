<?php

namespace App\Controllers;

use App\Services\UserAdminService;
use App\Services\UserProfileService;
use App\Services\UserService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/**
 * The account of a logged-in buyer (the routes are behind the "auth" middleware): overview, contacts, password, own orders.
 * The id of the user always comes from the session, never from the request.
 */
class ProfileController extends BaseController
{
    public function index()
    {
        $id = (int) Auth::id();
        $profile = $this->profile();

        $this->view('profile', [
            'user' => Auth::user(),
            'account' => $this->account($id),
            'stats' => $profile->stats($id),
            'orders' => $profile->recent($id),
        ]);
    }

    public function edit()
    {
        $account = $this->account((int) Auth::id());

        $this->form(['name' => $account['name'], 'email' => $account['email'], 'phone' => $account['phone'], 'address' => $account['address'], 'marketing' => $account['marketing'] ? '1' : ''], [], []);
    }

    public function update()
    {
        $result = $this->profile()->update((int) Auth::id(), $this->request()->post->all(), $this->ip());

        if (!$result['ok']) {
            http_response_code($result['status']);
            $values = $result['values'];
            unset($values['current_password']);
            $this->form($values, $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_profile_saved');
        $this->redirect('/profile');
    }

    public function password()
    {
        $result = $this->profile()->changePassword((int) Auth::id(), $this->request()->post->all(), $this->ip());

        if (!$result['ok']) {
            http_response_code($result['status']);
            $account = $this->account((int) Auth::id());
            $this->form(['name' => $account['name'], 'email' => $account['email'], 'phone' => $account['phone'], 'address' => $account['address'], 'marketing' => $account['marketing'] ? '1' : ''], [], [], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_password_changed');
        $this->redirect('/profile');
    }

    public function orders()
    {
        $page = $this->request()->query->get('page', '1');

        $this->view('orders', [
            'user' => Auth::user(),
            'data' => $this->profile()->orders((int) Auth::id(), is_string($page) && ctype_digit($page) && strlen($page) <= 6 ? max(1, (int) $page) : 1),
        ]);
    }

    public function order($id)
    {
        $id = (string) $id;
        $order = ctype_digit($id) && strlen($id) <= 18 ? $this->profile()->order((int) Auth::id(), (int) $id) : null;

        if ($order === null) {
            $this->notFound();
        }

        $payments = $this->make(\App\Payment\PaymentService::class);
        $forPayment = $payments->order($order['id']);

        $this->view('order', ['user' => Auth::user(), 'order' => $order, 'can_pay' => $forPayment !== null && $payments->canPay($forPayment)]);
    }

    // ---------------------------------------------------------------- inside

    /** @param array<string,string> $values @param array<string,string> $errors @param array<string,array<string,scalar>> $params */
    private function form(array $values, array $errors, array $params, array $passwordErrors = [], array $passwordParams = []): void
    {
        $this->view('profile_edit', [
            'user' => Auth::user(),
            'v' => $values,
            'errors' => $errors,
            'params' => $params,
            'password_errors' => $passwordErrors,
            'password_params' => $passwordParams,
            'phone_placeholder' => (string) $this->make(\App\Support\StoreInfo::class)->getPhoneMask(),
            'limits' => [
                'name_min' => UserService::NAME_MIN, 'name_max' => UserService::NAME_MAX, 'email' => UserService::EMAIL_MAX,
                'phone' => UserAdminService::PHONE_MAX, 'address' => UserAdminService::ADDRESS_MAX, 'password_min' => UserService::PASSWORD_MIN,
            ],
        ]);
    }

    /** @return array<string,mixed> */
    private function account(int $id): array
    {
        $account = $this->profile()->find($id);

        if ($account === null) {
            $this->notFound();
        }

        return $account;
    }

    private function profile(): UserProfileService
    {
        return $this->make(UserProfileService::class);
    }

    private function ip(): string
    {
        return \App\Security\ClientIp::current();
    }
}
