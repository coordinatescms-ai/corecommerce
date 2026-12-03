<?php

namespace App\Social;

/**
 * Facebook Login. Facebook has no PKCE for this flow, so the "state" is the protection.
 * Facebook returns an email only when the person has one confirmed and allowed sharing it; the address it returns is treated as verified.
 */
final class FacebookProvider implements SocialProvider
{
    private const VERSION = 'v21.0';

    public function code(): string
    {
        return 'facebook';
    }
    public function usesPkce(): bool
    {
        return false;
    }

    public function authorizeUrl(string $clientId, string $redirectUri, string $state, ?string $codeChallenge): string
    {
        return 'https://www.facebook.com/' . self::VERSION . '/dialog/oauth?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'email,public_profile',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function fetchProfile(HttpClient $http, string $clientId, string $clientSecret, string $redirectUri, string $code, ?string $codeVerifier): SocialProfile
    {
        $token = $http->post('https://graph.facebook.com/' . self::VERSION . '/oauth/access_token', [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]);
        $access = is_string($token['json']['access_token'] ?? null) ? $token['json']['access_token'] : '';

        if ($token['status'] !== 200 || $access === '') {
            throw new \RuntimeException('social_error_failed');
        }

        $info = $http->get('https://graph.facebook.com/' . self::VERSION . '/me?' . http_build_query(['fields' => 'id,name,email'], '', '&', PHP_QUERY_RFC3986), ['Authorization' => 'Bearer ' . $access]);
        $data = $info['json'] ?? [];
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        $email = is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';

        if ($info['status'] !== 200 || $id === '') {
            throw new \RuntimeException('social_error_failed');
        }

        if ($email === '') {
            throw new \RuntimeException('social_error_no_email');
        }

        return new SocialProfile('facebook', $id, $email, true, is_string($data['name'] ?? null) ? trim($data['name']) : '');
    }
}
