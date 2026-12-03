<?php

namespace App\Social;

final class SocialProviders
{
    /** @return array<string,SocialProvider> code => provider */
    public static function all(): array
    {
        $list = [new GoogleProvider(), new FacebookProvider()];
        $byCode = [];

        foreach ($list as $provider) {
            $byCode[$provider->code()] = $provider;
        }

        return $byCode;
    }

    public static function get(string $code): ?SocialProvider
    {
        return self::all()[$code] ?? null;
    }
}
