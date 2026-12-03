<?php

namespace App\Social;

/** What a provider told us about the person. $emailVerified = the provider vouches that the address belongs to the person. */
final class SocialProfile
{
    public function __construct(
        public readonly string $provider,
        public readonly string $id,
        public readonly string $email,
        public readonly bool $emailVerified,
        public readonly string $name,
    ) {
    }
}
