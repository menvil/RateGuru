<?php

namespace App\Queries;

use App\Enums\SocialProvider;
use App\Models\SocialAccount;

final class SocialProvidersInUseQuery
{
    /**
     * The given providers that at least one account signs in with.
     *
     * @param  list<SocialProvider>  $providers
     * @return list<SocialProvider>
     */
    public function among(array $providers): array
    {
        if ($providers === []) {
            return [];
        }

        // One EXISTS a provider: the (provider, provider_user_id) index finds the first
        // account and stops there, where a DISTINCT over every account signing
        // in with them read them all — on each sign-in panel drawn.
        return array_values(array_filter(
            $providers,
            static fn (SocialProvider $provider): bool => SocialAccount::query()->where('provider', $provider->value)->exists(),
        ));
    }

    /**
     * How many accounts sign in with each provider, keyed by provider value.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [];

        foreach (SocialProvider::cases() as $provider) {
            $counts[$provider->value] = SocialAccount::query()->where('provider', $provider->value)->count();
        }

        return $counts;
    }
}
