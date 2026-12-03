<?php

namespace App\Social;

/** One identity provider (OAuth 2.0 authorization code flow). Adding a provider = one class + one line in SocialProviders. */
interface SocialProvider
{
    /** Lower-case code used in URLs, settings and the database: "google". */
    public function code(): string;

    /** Whether the provider supports PKCE (a code challenge). */
    public function usesPkce(): bool;

    public function authorizeUrl(string $clientId, string $redirectUri, string $state, ?string $codeChallenge): string;

    /** @throws \RuntimeException with a translation key (social_error_*) */
    public function fetchProfile(HttpClient $http, string $clientId, string $clientSecret, string $redirectUri, string $code, ?string $codeVerifier): SocialProfile;
}
