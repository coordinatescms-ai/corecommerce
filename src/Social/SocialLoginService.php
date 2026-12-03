<?php

namespace App\Social;

use App\Services\UserService;
use CoreCommerce\Core\Http\Session;

/**
 * The social login in two steps, both with the session as memory:
 *   begin()    - remembers a random "state" (and a PKCE verifier) and gives the address of the provider;
 *   complete() - checks the "state", exchanges the code for the profile and decides who the person is.
 *
 * Who the person is:
 *   1. this provider account is already linked          -> that shop account;
 *   2. the shop has an account with the same email       -> the provider account is linked to it (only when the provider
 *      confirms the email, otherwise anybody could take over an account with a made-up address);
 *   3. nothing found                                     -> a new customer account is created and linked.
 * Errors are RuntimeExceptions whose message is a translation key (social_error_*).
 */
class SocialLoginService
{
    public const SESSION_KEY = 'social_oauth';
    public const TTL = 600;

    public function __construct(
        private SocialSettingsService $settings,
        private SocialAccountRepository $accounts,
        private UserService $users,
        private HttpClient $http,
    ) {
    }

    /** @return string address of the provider to send the visitor to */
    public function begin(string $code): string
    {
        $provider = SocialProviders::get($code);
        $credentials = $this->settings->credentials($code);

        if ($provider === null || $credentials === null) {
            throw new \RuntimeException('social_error_disabled');
        }

        $this->startSession();
        $state = bin2hex(random_bytes(24));
        $verifier = $provider->usesPkce() ? rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=') : null;
        $challenge = $verifier !== null ? rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=') : null;
        $_SESSION[self::SESSION_KEY] = ['provider' => $code, 'state' => $state, 'verifier' => $verifier, 'at' => time()];

        return $provider->authorizeUrl($credentials['id'], $this->settings->redirectUri($code), $state, $challenge);
    }

    /**
     * @param array<string,mixed> $query the query string of the callback
     * @return array{user: array, created: bool, provider: string}
     */
    public function complete(string $code, array $query): array
    {
        $this->startSession();
        $saved = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]); // a state works once

        $provider = SocialProviders::get($code);
        $credentials = $this->settings->credentials($code);

        if ($provider === null || $credentials === null) {
            throw new \RuntimeException('social_error_disabled');
        }

        $state = is_string($query['state'] ?? null) ? $query['state'] : '';

        if (!is_array($saved) || ($saved['provider'] ?? '') !== $code || $state === '' || !hash_equals((string) ($saved['state'] ?? ''), $state) || time() - (int) ($saved['at'] ?? 0) > self::TTL) {
            throw new \RuntimeException('social_error_state');
        }

        if (isset($query['error'])) {
            throw new \RuntimeException('social_error_denied');
        }

        $authCode = is_string($query['code'] ?? null) ? $query['code'] : '';

        if ($authCode === '' || strlen($authCode) > 2048) {
            throw new \RuntimeException('social_error_failed');
        }

        $profile = $provider->fetchProfile($this->http, $credentials['id'], $credentials['secret'], $this->settings->redirectUri($code), $authCode, $saved['verifier'] ?? null);

        return $this->resolve($profile);
    }

    /** @return array{user: array, created: bool, provider: string} */
    public function resolve(SocialProfile $profile): array
    {
        $created = false;
        $userId = $this->accounts->userIdFor($profile->provider, $profile->id);

        if ($userId === null) {
            $found = $this->users->findByEmail($profile->email);

            if ($found !== null) {
                if (!$profile->emailVerified) {
                    throw new \RuntimeException('social_error_unverified');
                }

                if ($found['blocked']) {
                    throw new \RuntimeException('social_error_blocked');
                }

                // this shop account already has another account of the same provider
                if ($this->accounts->userHasProvider($found['id'], $profile->provider)) {
                    throw new \RuntimeException('social_error_conflict');
                }

                $userId = $found['id'];
            } else {
                $user = $this->users->registerExternal($profile->name, $profile->email);

                if ($user === null) {
                    // a parallel request created the account a moment ago
                    $found = $this->users->findByEmail($profile->email);

                    if ($found === null) {
                        throw new \RuntimeException('social_error_failed');
                    }

                    $userId = $found['id'];
                } else {
                    $userId = (int) $user['id'];
                    $created = true;
                }
            }

            $this->accounts->link($userId, $profile->provider, $profile->id, $profile->email);
            // under a race the other request may have linked another person's account first
            if ($this->accounts->userIdFor($profile->provider, $profile->id) !== $userId) {
                throw new \RuntimeException('social_error_conflict');
            }
        }

        if ($this->users->isBlocked($userId)) {
            throw new \RuntimeException('social_error_blocked');
        }

        $user = $this->users->findSessionUser($userId);

        if ($user === null) {
            throw new \RuntimeException('social_error_failed');
        }

        return ['user' => $user, 'created' => $created, 'provider' => $profile->provider];
    }

    private function startSession(): void
    {
        Session::start();
    }
}
