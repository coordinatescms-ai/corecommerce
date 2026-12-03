<?php

namespace App\Social;

/** Google Sign-In: OpenID Connect, code flow with PKCE; the profile is read from the userinfo endpoint over TLS. */
final class GoogleProvider implements SocialProvider
{
    public function code(): string
    {
        return 'google';
    }
    public function usesPkce(): bool
    {
        return true;
    }

    public function authorizeUrl(string $clientId, string $redirectUri, string $state, ?string $codeChallenge): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function fetchProfile(HttpClient $http, string $clientId, string $clientSecret, string $redirectUri, string $code, ?string $codeVerifier): SocialProfile
    {
        $token = $http->post('https://oauth2.googleapis.com/token', [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'code_verifier' => (string) $codeVerifier,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirectUri,
        ]);
        $access = is_string($token['json']['access_token'] ?? null) ? $token['json']['access_token'] : '';

        if ($token['status'] !== 200 || $access === '') {
            throw new \RuntimeException('social_error_failed');
        }

        $info = $http->get('https://openidconnect.googleapis.com/v1/userinfo', ['Authorization' => 'Bearer ' . $access]);
        $data = $info['json'] ?? [];
        $id = is_string($data['sub'] ?? null) ? $data['sub'] : '';
        $email = is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';

        if ($info['status'] !== 200 || $id === '') {
            throw new \RuntimeException('social_error_failed');
        }

        if ($email === '') {
            throw new \RuntimeException('social_error_no_email');
        }

        $verified = ($data['email_verified'] ?? false) === true || ($data['email_verified'] ?? '') === 'true';

        return new SocialProfile('google', $id, $email, $verified, is_string($data['name'] ?? null) ? trim($data['name']) : '');
    }
}
